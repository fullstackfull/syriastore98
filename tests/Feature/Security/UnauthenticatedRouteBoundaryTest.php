<?php

namespace Tests\Feature\Security;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * SEC-F2 / NEW-public-mutating-routes -- the route-table test.
 *
 * This test is worth more than any individual authorization test, because it
 * makes the whole class of regression IMPOSSIBLE rather than merely caught:
 * it iterates the real route table and asserts that every route handled by an
 * administrative controller carries `auth`, measured against an EXPLICIT
 * allowlist. A future route added outside the group therefore fails by
 * default.
 *
 * SEC-F2 exists because a `});` moved. This is the regression check for the
 * brace itself.
 */
class UnauthenticatedRouteBoundaryTest extends TestCase
{
    // RefreshDatabase is needed by exactly one test in this file -- the
    // status.cancel dispatch below has to resolve a real store from a real slug.
    // Without it that request answered 500 on the empty schema, and a 500 is not a
    // refusal: asserting "not 200" around it would have been the weak assertion this
    // suite criticises elsewhere.
    use RefreshDatabase;

    /**
     * Controllers whose every route must sit behind `auth`.
     */
    private const ADMINISTRATIVE_CONTROLLERS = [
        \App\Http\Controllers\OrderController::class,
        \App\Http\Controllers\OrderRefundController::class,
        \App\Http\Controllers\AppSettingController::class,
        \App\Http\Controllers\NewsletterController::class,
        \App\Http\Controllers\OrderNoteController::class,
        \App\Http\Controllers\StoreFinanceController::class,
        \App\Http\Controllers\CurrencyRateController::class,
        \App\Http\Controllers\AddonController::class,
        \App\Http\Controllers\ModuleController::class,
        \App\Http\Controllers\RoleController::class,
        \App\Http\Controllers\UserController::class,
        // Added with NEW-ANON-SETTINGS-ROUTES-01. Both were missing from this list,
        // which is why their five routes sat outside every group unnoticed: this
        // sweep only looks at the classes named here, so a settings controller
        // nobody thought to add is invisible to it. Listing them makes any FUTURE
        // route on either one fail by default.
        \App\Http\Controllers\OtpIntegrationController::class,
        \App\Http\Controllers\newsyria\AbandonedCartController::class,
        /*
         * `J57` -- THE COD COLLECTION-RECORDING DOOR. Added because it was MISSING, which is the
         * same omission this list's comment above already describes once.
         *
         * `POST /cod-collection` is authenticated today: it is declared inside routes/web.php's
         * `['auth','xss','setlocate','verified']` group beside `order-payment-status`, and its
         * effective stack is [web, auth, xss, setlocate, verified, themelanguage] plus CSRF. What
         * was absent was the GUARD -- the sweep below `continue`s on any controller not named here,
         * so the one route on the workflow that `J57` built was invisible to it and a future second
         * route on the same controller could be declared anywhere at all.
         *
         * It is a money-adjacent write: the event it records is the only thing that lets a COD
         * order's wallet credit through `CodSettlementRule`. Its own route comment says a new route
         * of that kind "belongs inside [the auth] group and nowhere else"; this is what makes that
         * sentence enforceable instead of advisory.
         */
        \App\Http\Controllers\CodCollectionController::class,
    ];

    /**
     * THE EXPLICIT ALLOWLIST. Route NAMES that are intentionally reachable
     * without authentication. Anything else handled by the controllers above
     * fails this test.
     *
     * The five `order.*` reads are here under GATE C, pending the owner's
     * answer on whether guest order tracking is a real customer flow. If it is,
     * they must be re-homed into routes/customer.php behind Laravel's `signed`
     * middleware -- NOT left outside `auth` -- and removed from this list. They
     * are listed explicitly, with this reason, so the exception is visible in
     * review rather than implicit in a brace position.
     */
    private const PUBLIC_ROUTE_ALLOWLIST = [
        // --- Genuinely public (admin side).
        'contacts.store',
        // The storefront footer subscribe form, anonymous by design. This entry
        // CORRECTS this allowlist rather than widening it: the first version of
        // this test omitted newsletter.store while routes/web.php had swept that
        // POST inside the `auth` group, so the suite passed while newsletter
        // signup was broken on every storefront. Evidence it must be public:
        // all three shipped themes post to it with no session --
        // stylique/.../footer.blade.php:52, greentic/.../subscribe.blade.php:10,
        // techzonix/.../subscribe.blade.php:2.
        'newsletter.store',
        'change.languagestore',
        'payu.pay',
        'format.price',

        // --- GATE C IS CLOSED. order.return, order.view, order.order_view,
        // --- order.receipt and order.return.request were here, and all five
        // --- have been REMOVED from this allowlist rather than re-justified:
        // --- they now sit inside the administrative `auth` group in
        // --- routes/web.php, so the sweep below checks them instead of
        // --- skipping them. The evidence is recorded at the routes and pinned
        // --- by test_the_gate_c_order_routes_are_behind_auth() below.
        // ---
        // --- The decisive facts were (a) not one of the three shipped themes
        // --- references any of the five, (b) every caller is an admin view or
        // --- DataTable, and (c) the customer order flow is a separate set of
        // --- routes in routes/customer.php served by AccountProfileController.
        // --- Two of the five were anonymous arbitrary WRITES that incremented
        // --- any store's product stock, not reads.

        // --- STOREFRONT CHECKOUT. OrderController serves both the admin
        // --- screens and the public storefront, so a controller-level sweep
        // --- necessarily catches these. They are the customer checkout flow on
        // --- the {storeSlug?} prefix in routes/customer.php and MUST stay
        // --- public, or no one can buy anything. Listed explicitly so that the
        // --- exemption is reviewed rather than inferred.
        // ---
        // --- EACH ONE RE-EXAMINED, with the storefront caller that proves it
        // --- must stay anonymous:
        // ---   place.order     routes/customer.php:122, guest checkout submit.
        // ---   applycoupon     resources/views/front_end/jQueryRoute.blade.php
        // ---   paymentlist     resources/views/front_end/jQueryRoute.blade.php
        // ---   additionalnote  resources/views/front_end/jQueryRoute.blade.php
        // ---                   -- renders a partial only, no writes
        // ---                   (OrderController::additionalnote:696-706).
        // ---   order.details   front_end/pages/account.blade.php,
        // ---                   front_end/pages/order_list_filter.blade.php
        // ---   order.complete  the post-payment landing page.
        // --- Asserted positively by
        // --- test_the_storefront_public_endpoints_are_reachable_without_a_session.
        // --- `place.order` WAS HERE AND IS GONE: `GAP-267` deleted the route, because
        // --- `OrderController` never had a `place_order` method (every POST was a 500, not a
        // --- checkout) and the shipped checkout posts to `payment.process`. Deleted from this
        // --- allowlist rather than kept, because `test_every_allowlisted_route_name_still_exists`
        // --- asserts the list in both directions and a name nothing declares is fiction.
        'applycoupon',
        'paymentlist',
        'additionalnote',
        'order.details',
        'order.complete',

        // --- status.cancel STAYS PUBLIC AT THE ROUTE, AND THE FINDING IS NOW
        // --- CLOSED IN THE CONTROLLER. This entry used to end "NOT FIXED HERE"
        // --- and describe a live anonymous defect; that is no longer true and
        // --- the comment is corrected rather than left to rot, because a stale
        // --- allowlist reason is how an exemption outlives its justification.
        // ---
        // --- It is a genuine storefront route: three shipped customer views
        // --- post to it -- front_end/sections/order_detail.blade.php,
        // --- front_end/pages/order-detail.blade.php and
        // --- front_end/pages/auction_order_detail.blade.php -- so sweeping it
        // --- behind route-level `auth:customers` would answer 401/redirect to
        // --- the MERCHANT login from a storefront page.
        // ---
        // --- THE CONTROL MOVED INTO THE HANDLER, which is where it belongs for
        // --- a storefront-group route: OrderController::status_cancel:926-940
        // --- resolves the store from the slug and 404s, requires
        // --- auth('customers')->user() and 403s without one, and then matches
        // --- the order on BOTH store_id and customer_id. The stock-restore loop
        // --- was also moved behind the success branch, so a replay can no
        // --- longer inflate inventory.
        // ---
        // --- VERIFIED BY EXECUTION, not by reading that diff:
        // --- tests/Feature/Security/OrderCancelAuthorizationTest covers the
        // --- anonymous caller, another customer's order, another store's order,
        // --- the owning customer's successful cancellation WITH the stock
        // --- return, and the replay guard -- 6 tests, green here.
        // --- DISCLOSED BEHAVIOUR CHANGE, recorded so it is not discovered in
        // --- production: orders.customer_id defaults to 0, so a GUEST order can
        // --- no longer be self-cancelled through this endpoint and has to go
        // --- through the merchant.
        // ---
        // --- It stays in this allowlist because the ROUTE is still public, and
        // --- test_status_cancel_is_public_at_the_route_but_gated_in_the_handler
        // --- below asserts the handler half POSITIVELY -- the sweep skips
        // --- allowlisted names, so allowlisting proves nothing on its own.
        'status.cancel',

        // --- NEW-addon-session-routes-dead: these two sit outside `auth` in
        // --- the "module page before login" block of routes/web.php, and they
        // --- reference ModuleController methods that DO NOT EXIST
        // --- (grep -rn AddOnSession app/ returns nothing), so no handler can
        // --- run and they can only produce a 500. Not exploitable, but dead
        // --- unauthenticated scaffolding. Reported as a NEW finding for the
        // --- owner to decide between deleting and implementing; deliberately
        // --- NOT deleted here, because deciding that is not this agent's call.
        // --- `add-on.session.create` and `add-on.session.save` WERE HERE AND ARE GONE. The
        // --- decision this entry was waiting on -- "for the owner to decide between deleting and
        // --- implementing" -- was taken by `GAP-268`: both routes are deleted, because neither
        // --- `ModuleController@AddOnSessioncreate` nor `@AddOnSessionSave` exists, there is no
        // --- view to render, and the two names were referenced nowhere outside their own
        // --- declarations. The tripwire that guarded the undecided state is retired below.
    ];

    public function test_no_administrative_route_is_reachable_without_auth(): void
    {
        $offenders = [];

        foreach (Route::getRoutes() as $route) {
            $action = $route->getAction('controller');

            if (!is_string($action) || !str_contains($action, '@')) {
                continue;
            }

            [$controller] = explode('@', $action, 2);

            if (!in_array($controller, self::ADMINISTRATIVE_CONTROLLERS, true)) {
                continue;
            }

            $name = $route->getName();

            if ($name !== null && in_array($name, self::PUBLIC_ROUTE_ALLOWLIST, true)) {
                continue;
            }

            $middleware = $route->gatherMiddleware();

            // `custom.auth` is the API's authentication gate (routes/api.php)
            // and, since the CustomAuth repair, a real one: it verifies the
            // token secret with hash_equals and rejects header-less requests.
            // So either gate satisfies this assertion.
            $authenticated = in_array('auth', $middleware, true)
                || in_array('custom.auth', $middleware, true);

            if (!$authenticated) {
                $offenders[] = sprintf(
                    '%s %s (name=%s, controller=%s, middleware=[%s])',
                    implode('|', $route->methods()),
                    $route->uri(),
                    $name ?? '(unnamed)',
                    $action,
                    implode(', ', array_map('strval', $middleware))
                );
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "These administrative routes are reachable without authentication:\n  "
            . implode("\n  ", $offenders)
        );
    }

    /**
     * `J57` — AND THE COD RECORDING DOOR IS DRIVEN ANONYMOUSLY, which no test did.
     *
     * THE SWEEP ABOVE READS THE ROUTE TABLE AND NOTHING ELSE, which is the gap this file already
     * criticises itself for in
     * `test_the_storefront_public_endpoints_are_reachable_without_a_session`: "middleware contains
     * `auth`" is a statement about a declaration, not about what an anonymous caller gets. So the
     * request is actually made.
     *
     * ASSERTED AS A REDIRECT TO THE LOGIN SCREEN rather than as "not 200", because a 302 is also
     * what the `xss` updater gate answers and what a missing route's own handler could produce —
     * and keyed on the LANDED PATH, because CLAUDE.md records a status-code assertion photographing
     * the dashboard as a pass. 401 is asserted ABSENT: the shipped Flutter app turns any 401 into a
     * forced logout, so a new one on a path a client reaches is a user-visible regression.
     *
     * AND THE EVENT TABLE IS NOT NEEDED FOR THIS. The refusal under test happens in middleware,
     * before the handler asks whether `cod_collection_events` exists, so the assertion cannot be
     * satisfied by the GATE F message.
     */
    public function test_the_cod_collection_door_refuses_an_anonymous_caller(): void
    {
        $route = Route::getRoutes()->getByName('cod.collection.store');

        $this->assertNotNull($route, 'cod.collection.store is missing, so the J57 recording '
            . 'workflow has no entry point and this case measures nothing.');

        $this->assertSame(
            \App\Http\Controllers\CodCollectionController::class . '@store',
            $route->getAction('controller'),
            'the route no longer dispatches the controller this case is about.'
        );

        $response = $this->post('/cod-collection', [
            'order_id' => 1,
            'collector_type' => 'courier',
            'collector_id' => 1,
            'amount' => 10,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => 'anonymous probe',
        ]);

        $this->assertNotSame(200, $response->getStatusCode(),
            'an anonymous caller reached CodCollectionController::store(). It writes the cash-'
            . 'collection event that is the ONLY thing permitting a COD order\'s wallet credit.');

        $this->assertNotSame(401, $response->getStatusCode(),
            'repo-B lib/network/network.dart turns any 401 into a forced logout.');

        $this->assertSame(302, $response->getStatusCode(),
            'expected the `auth` middleware\'s redirect; got ' . $response->getStatusCode());

        $this->assertSame(route('login'), $response->headers->get('Location'),
            'the anonymous caller was redirected somewhere other than the login screen, so the '
            . 'refusal under test may be a different 302 entirely -- the updater gate, or a '
            . 'handler\'s own early return. Landed at: '
            . (string) $response->headers->get('Location'));
    }

    /**
     * The allowlist must not rot into a dumping ground: every name in it has to
     * still exist as a real route.
     */
    public function test_every_allowlisted_route_name_still_exists(): void
    {
        $missing = [];

        foreach (self::PUBLIC_ROUTE_ALLOWLIST as $name) {
            if (!Route::has($name)) {
                $missing[] = $name;
            }
        }

        $this->assertSame([], $missing, 'Stale entries in PUBLIC_ROUTE_ALLOWLIST: ' . implode(', ', $missing));
    }

    /**
     * The duplicate `order-view/{id}` registration was deleted. Two identical
     * declarations of one URI is how the boundary defect hid in review.
     *
     * THIS TEST WAS ASSERTING THE SYMPTOM AWAY, and the count was never the
     * point. `order-view/{id}` was declared TWICE -- once inside the
     * administrative `auth` group (routes/web.php:941) and once in the public
     * block -- but Laravel's RouteCollection::addToCollections keys allRoutes
     * by method+domain+uri, so the second declaration REPLACED the first and
     * only one route was ever in the table. The count has always been 1. The
     * copy that survived was the UNAUTHENTICATED one.
     *
     * Measured on bd6900bc by dumping the real route table: exactly one
     * `GET|HEAD order-view/{id}`, middleware [web, themelanguage] -- no auth.
     *
     * So the count assertion is KEPT, because two declarations of one URI is
     * still the defect worth forbidding, and the middleware assertion is ADDED,
     * because that is the property the old test was believed to be proving.
     */
    public function test_order_view_is_registered_exactly_once_and_is_the_authenticated_copy(): void
    {
        $found = [];

        foreach (Route::getRoutes() as $route) {
            if ($route->uri() === 'order-view/{id}') {
                $found[] = $route;
            }
        }

        $this->assertCount(1, $found, 'order-view/{id} must be registered exactly once.');

        $middleware = $found[0]->gatherMiddleware();

        $this->assertContains(
            'auth',
            $middleware,
            'The surviving order-view/{id} route must be the authenticated copy. '
            . 'A duplicate declaration in a public block REPLACES the one inside the '
            . '`auth` group, so a second declaration silently removes the gate: '
            . 'middleware was [' . implode(', ', array_map('strval', $middleware)) . '].'
        );
    }

    /**
     * GATE C, pinned. The five routes that were allowlisted "PENDING GATE C"
     * must each carry `auth`.
     *
     * Two of them were anonymous arbitrary WRITES, not reads:
     * OrderController::order_return_request:451 did `Order::find($request->id)`
     * with no auth, permission or tenant predicate and then incremented
     * Product::product_stock on any store's products; order.return reached
     * Order::product_return (app/Models/Order.php:637) and did the same.
     *
     * Kept as its own test, separate from the controller sweep above, so that
     * re-adding any of these names to PUBLIC_ROUTE_ALLOWLIST cannot make the
     * check pass again -- the sweep skips allowlisted names, this does not.
     */
    public function test_the_gate_c_order_routes_are_behind_auth(): void
    {
        foreach ([
            'order.view',
            'order.order_view',
            'order.receipt',
            'order.return',
            'order.return.request',
        ] as $name) {
            $this->assertTrue(Route::has($name), "Route {$name} is missing.");

            $middleware = Route::getRoutes()->getByName($name)->gatherMiddleware();

            $this->assertContains(
                'auth',
                $middleware,
                "Route {$name} must require auth: it is an administrative order "
                . 'screen or a merchant return-approval action, referenced by no '
                . 'storefront theme. Middleware was ['
                . implode(', ', array_map('strval', $middleware)) . '].'
            );
        }
    }

    /**
     * And the converse, so closing Gate C cannot be mistaken for closing the
     * customer order flow: the customer-facing order routes in
     * routes/customer.php are a DIFFERENT set and are untouched.
     */
    public function test_the_customer_order_flow_routes_still_exist(): void
    {
        foreach ([
            'order.track',
            'track.order',
            'customer.order',
            'order.return.list',
            'order.refund',
            'order.refund.request',
        ] as $name) {
            $this->assertTrue(
                Route::has($name),
                "Route {$name} is missing. The customer-facing order flow lives in "
                . 'routes/customer.php and must survive the Gate C closure.'
            );
        }
    }

    /**
     * NEW-zid-debug-endpoint: the unauthenticated debug route that decrypted a
     * hardcoded merchant's third-party credentials must be gone from the route
     * table entirely, not merely guarded.
     */
    public function test_zid_statuses_test_route_no_longer_exists(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertStringNotContainsString(
                'zid-statuses-test',
                $route->uri(),
                'The zid-statuses-test debug route must be deleted.'
            );
        }
    }

    /**
     * SEC-F5: installation routes must carry the platform-operator Gate.
     */
    public function test_addon_and_module_install_routes_require_the_platform_gate(): void
    {
        foreach (['addon.theme', 'theme.enable', 'module.install'] as $name) {
            $this->assertTrue(Route::has($name), "Route {$name} is missing.");

            $middleware = Route::getRoutes()->getByName($name)->gatherMiddleware();

            $this->assertContains('auth', $middleware, "{$name} must require auth.");
            $this->assertContains(
                'can:manage-platform-addons',
                $middleware,
                "{$name} must carry the manage-platform-addons Gate."
            );
        }
    }

    /**
     * NEW-finance-authorization: every finance mutator must carry auth AND a
     * permission check. The READ was the only thing gated before.
     */
    public function test_every_finance_route_requires_auth_and_a_permission(): void
    {
        $financeRoutes = [
            'finance.index',
            'finance.add.balance',
            'finance.deduct.balance',
            'finance.withdrawal.request',
            'finance.withdrawals',
            'finance.withdrawals.approve',
            'finance.withdrawals.reject',
            'finance.withdrawals.pay',
            'finance.order-financial.status',
        ];

        foreach ($financeRoutes as $name) {
            $this->assertTrue(Route::has($name), "Route {$name} is missing.");

            $middleware = Route::getRoutes()->getByName($name)->gatherMiddleware();

            $this->assertContains('auth', $middleware, "{$name} must require auth.");

            // These used to assert Laratrust's `permission:` prefix. They now
            // assert `finance.permission:`, and the change is the fix, not an
            // accommodation of it: `permission:` resolves purely through the
            // role/permission pivot tables with no super-admin bypass, and none
            // of the six finance permission names is created by
            // Utility::addNewData(), so every one of these routes was 403 for
            // every user including the platform operator. See
            // FinancePermissionTest and App\Http\Middleware\FinancePermission.
            $hasPermission = false;
            foreach ($middleware as $m) {
                if (is_string($m) && str_starts_with($m, 'finance.permission:')) {
                    $hasPermission = true;
                    break;
                }
            }

            $this->assertTrue(
                $hasPermission,
                "{$name} must carry a finance.permission: middleware."
            );

            // And must NOT have regressed to the Laratrust alias.
            foreach ($middleware as $m) {
                if (is_string($m)) {
                    $this->assertFalse(
                        str_starts_with($m, 'permission:'),
                        "{$name} uses Laratrust's permission:, which 403s a super "
                        . 'admin while the row is unseeded.'
                    );
                }
            }
        }
    }

    /**
     * THE CONVERSE OF THIS SUITE'S MAIN ASSERTION, and the reason it is needed.
     *
     * The sweep above SKIPS every allowlisted name, so adding a name to the
     * allowlist proves nothing about whether that route is actually reachable
     * without a session. That gap is exactly how the storefront newsletter form
     * broke: routes/web.php had swept the `newsletter.store` POST inside the
     * ['auth','xss','setlocate','verified'] group, the allowlist did not mention
     * it, and the suite stayed green while footer signup 404'd into a login
     * redirect on every store.
     *
     * So the storefront endpoints that MUST be anonymous are asserted positively,
     * against the real router.
     */
    public function test_the_storefront_public_endpoints_are_reachable_without_a_session(): void
    {
        $routes = app('router')->getRoutes();

        foreach ([
            'newsletter.store',
            'contacts.store',
            // The checkout flow. Closing Gate C moved five ADMIN order routes
            // behind `auth`; these are the customer-facing ones and must not
            // follow them, or nobody can buy anything.
            //
            // `place.order` IS NOT IN THIS LIST ANY MORE, and its absence is not a narrowing of
            // the checkout. The route was deleted by `GAP-267`: `OrderController::place_order`
            // never existed, so the "reachable without a session" this case asserted of it was
            // reachability of an HTTP 500. The checkout that works posts to `payment.process`,
            // which is the next entry but one and is still asserted here.
            'applycoupon',
            'paymentlist',
            'additionalnote',
            'order.details',
            'order.complete',
            'status.cancel',
            // The storefront language switcher, linked from all three themes --
            // techzonix/.../announcement.blade.php,
            // greentic/.../announcement.blade.php,
            // stylique/.../header.blade.php.
            'change.languagestore',
            'format.price',
        ] as $name) {
            $route = $routes->getByName($name);

            $this->assertNotNull($route, "Route {$name} does not exist at all.");

            $middleware = $route->gatherMiddleware();

            $this->assertNotContains('auth', $middleware,
                "Route {$name} carries the `auth` middleware. It is a storefront endpoint "
                . 'anonymous shoppers reach, so authenticating it breaks the storefront. '
                . 'If it genuinely must move inside `auth`, the theme views that reach it '
                . 'have to change in the same commit.');
        }
    }

    /*
     * `test_the_dead_addon_session_handlers_have_not_been_implemented_while_unauthenticated` WAS
     * HERE AND IS RETIRED, BECAUSE THE DECISION IT WAS WAITING FOR HAS BEEN TAKEN.
     *
     * NEW-addon-session-routes-dead kept it as a TRIPWIRE rather than a claim: `add-on.session
     * .create` and `add-on.session.save` sat OUTSIDE `auth`, pointed at
     * `ModuleController::AddOnSessioncreate` / `AddOnSessionSave`, which did not exist, and could
     * therefore only produce a 500. Dead unauthenticated scaffolding. The test asserted that
     * neither method had been implemented, so that whoever implemented one had to answer the
     * authentication question in the same change instead of shipping a live unauthenticated module
     * endpoint -- and its docblock said plainly that it was "reported for the owner to decide
     * between deleting and implementing".
     *
     * `GAP-268` took that decision: BOTH ROUTES ARE DELETED. Neither method exists, there is no
     * view to render, no "addon session" concept exists anywhere else in the application, and the
     * two names were referenced nowhere outside their own declarations. So there is no longer an
     * undecided state to guard, and no endpoint that implementation alone could make reachable.
     *
     * RETIRED RATHER THAN INVERTED, deliberately. Editing it to assert the opposite -- that the
     * routes are absent -- would keep a case whose stated purpose no longer exists, in the file
     * whose subject is which routes are PUBLIC. The absence is asserted where it belongs, by
     * `Tests\Unit\Routing\DeadControllerRoutesWithdrawnTest::
     * test_no_withdrawn_route_still_dispatches_a_missing_method`, which drives both URIs and
     * requires a 404 from the router rather than a method that happens not to exist.
     *
     * Their two `PUBLIC_ROUTE_ALLOWLIST` entries are gone for the same reason, noted at the list.
     */

    /**
     * The converse of the `status.cancel` allowlist entry: being allowlisted here
     * means only that the ROUTE is public. The sweep above skips allowlisted names,
     * so without this test "status.cancel is in the allowlist" would be the entire
     * evidence that an anonymous order cancellation is handled -- which is exactly
     * the gap PUBLIC_ROUTE_ALLOWLIST is criticised for in
     * test_the_storefront_public_endpoints_are_reachable_without_a_session.
     *
     * So both halves are asserted: the route really is reachable without a session
     * (no middleware redirect), and the handler really does refuse an anonymous
     * caller with 403 -- never 401, which repo B turns into a forced logout.
     */
    public function test_status_cancel_is_public_at_the_route_but_gated_in_the_handler(): void
    {
        $route = Route::getRoutes()->getByName('status.cancel');

        $this->assertNotNull($route, 'status.cancel is missing.');

        $middleware = array_map('strval', array_filter($route->gatherMiddleware(), 'is_string'));

        $this->assertNotContains(
            'auth',
            $middleware,
            'status.cancel is posted to by three shipped storefront views; the merchant '
            . '`auth` guard is the wrong gate for it.'
        );
        $this->assertNotContains('auth:customers', $middleware);

        // And the handler refuses. A REAL store is created first, so that the slug
        // resolves and the refusal under test is the missing CUSTOMER rather than a
        // 404 for an unknown store -- the distinction the 500 on an empty schema hid.
        $owner = User::factory()->create([
            'type' => 'admin',
            'created_by' => 1,
            'is_active' => 1,
            'email_verified_at' => now(),
        ]);

        Store::create([
            'name' => 'Boundary Store',
            'email' => 'boundary' . uniqid() . '@example.test',
            'theme_id' => 'stylique',
            'slug' => 'boundary-store',
            'created_by' => $owner->id,
            'is_active' => 1,
        ]);

        $response = $this->post('/boundary-store/status-cancel', ['order_id' => 1]);

        $this->assertNotSame(
            200,
            $response->getStatusCode(),
            'An anonymous caller reached OrderController::status_cancel, which calls '
            . 'Order::order_status_change() and restores stock.'
        );
        $this->assertNotSame(
            401,
            $response->getStatusCode(),
            'repo-B lib/network/network.dart turns any 401 into a forced logout.'
        );
        $this->assertSame(
            403,
            $response->getStatusCode(),
            'Expected 403: the store slug resolves, so the refusal under test is the '
            . 'absent authenticated customer (OrderController::status_cancel:932-936).'
        );
    }
}
