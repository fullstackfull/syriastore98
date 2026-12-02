<?php

namespace Tests\Feature\Platform;

use App\Http\Controllers\PlatformAnalyticsController;
use App\Http\Middleware\PlatformOperatorOnly;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-166` / `P05-18` BOUNDARY (b)(2), MEASURED RATHER THAN READ.
 *
 * The register row records, as a BOUNDARY and not as a defect, that
 * `PlatformAnalyticsController` has **no handler-level check** where its siblings have two, so
 * "the route's middleware is the whole control there". That sentence was written from reading the
 * file. This file establishes it by EXECUTION, and it has to, for the reason `GAP-307` recorded:
 * `PlanController::planDisable` admitted a `Customer` typed `super admin` behind a gate whose HTTP
 * tests were green, because an `abort()`ing middleware answers the request before the handler is
 * ever entered. **Every door test in `PlatformAnalyticsScreenTest` goes over HTTP**, so all seven
 * of them are satisfied by `PlatformOperatorOnly` alone and none of them can see what the handler
 * would do if it were reached. The only way to ask the handler is to call it.
 *
 * WHAT THIS FILE IS NOT. It is not a finding that the surface is exploitable, and it must not be
 * read as one: no route reaches these handlers without the gate (asserted below, in both the
 * middleware limb and the declared-once limb), and `AnalyticsRouteAuthorizationCensusTest` fails
 * on a new analytics route until it is gated and declared. It measures DEPTH, which is a different
 * question from reachability: how many independent controls stand between a non-operator and every
 * tenant's money on this one surface, and what each of them is.
 *
 * THE ANSWER, AND IT IS TWO DIFFERENT SINGLE POINTS RATHER THAN ONE.
 *
 *   signed-in non-operator ... `PlatformOperatorOnly` alone. The handler adds nothing.
 *   anonymous caller ........ `auth` alone. `PlatformOperatorOnly` returns `$next($request)` for a
 *                             null user ON PURPOSE -- answering 403 there would replace the
 *                             sign-in redirect -- so it is not default-deny for that case, and the
 *                             handler, measured below, serves the platform's figures to nobody at
 *                             all. The two gates do not back each other up; they partition the
 *                             principals, and each case has exactly one control.
 *
 * SO DO NOT "FIX" THIS BY ADDING A HANDLER CHECK, AND THAT IS NOT A STYLE PREFERENCE -- IT WOULD
 * BLIND A SECURITY MEASUREMENT THAT 62 ROUTES DEPEND ON. `GAP-166` filed (b)(2) as a *"genuine
 * engineering option (defence in depth) ... deliberately not taken"*, which understated it: the
 * single defence here is LOAD-BEARING FOR THE SUITE.
 * `PlatformOperatorOnlyPrincipalTest::test_a_customer_carrying_the_operators_type_is_refused_on_every_group`
 * uses `/platform/analytics` as its representative for the whole `platform/*` group precisely
 * because this controller relies on the middleware alone, and its docblock records the trap it had
 * to measure its way out of: `/platform/revenue` was the obvious pick and answered **403 under the
 * mutation anyway**, because `SuperAdminRevenueController` carries its own `instanceof` guard --
 * *"a representative that is defended twice cannot detect a regression in either defence."*
 *
 * MEASURED, NOT REASONED, BY `tests/Support/bin/measure-p0518-handler-check-masks-the-probe.py`:
 * with the middleware's `instanceof` clause removed the probe leg FAILS (it is live); with a
 * handler check added to `index()` as well, the SAME removal makes it PASS. A `Customer` typed
 * `super admin` would then be refused by the new check while the middleware that 62 routes share
 * had silently stopped class-checking anybody. That is the `GAP-307` shape arriving from the other
 * direction -- a handler check hiding a middleware regression rather than the reverse.
 *
 * SO THE THREE CASES THAT PIN THE ABSENCE PROTECT THE PROBE. If one goes red, somebody has added a
 * handler-level check: revert it, or first move
 * `PlatformOperatorOnlyPrincipalTest`'s `platform/*` representative to another single-defence route
 * and say in `GAP-166` which. Do not delete these cases, and do not invert them without doing that
 * -- nothing else in the suite notices a probe that has stopped probing.
 */
final class PlatformAnalyticsHandlerDepthTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const SCREEN = 'platform/analytics';

    private const EXPORT = 'platform/analytics/export';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /**
     * Keyed on `getActionName()` and not on the uri, which is the third of the four census failure
     * modes this project has measured. Without this, every assertion below could pass vacuously
     * after a rename.
     */
    private function routeFor(string $action): \Illuminate\Routing\Route
    {
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if ($route->getActionName() === PlatformAnalyticsController::class.'@'.$action) {
                return $route;
            }
        }

        $this->fail('No route resolves to PlatformAnalyticsController@'.$action);
    }

    /** A paid order with an explicit currency: what the cross-tenant money figure reads. */
    private function paidOrder($store, string $currency, float $amount): void
    {
        $order = $this->makeOrder($store, ['order_date' => CarbonImmutable::now()->subDay()]);

        // UPDATE and not INSERT: OrderObserver::created() already wrote the ledger row.
        DB::table('store_order_financials')->where('order_id', $order->id)->update([
            'payment_status' => 'paid',
            'currency_code' => $currency,
            'paid_amount' => $amount,
            'remaining_amount' => 0.00,
            'paid_at' => CarbonImmutable::now()->subDay(),
        ]);
    }

    /** Two tenants, each with money in its own currency, so a cross-tenant read is visible. */
    private function twoTenantsWithMoney(): array
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $this->paidOrder($storeA, 'USD', 100.00);
        $this->paidOrder($storeB, 'SYP', 250.00);

        return [$merchantA, $storeA, $storeB];
    }

    /**
     * Production's default guard is `web` with nobody in it. A direct-call test that leaves
     * `shouldUse('customers')` set runs under a TIGHTER scope than production, which is how a
     * global scope silently substitutes for a handler's own predicate here.
     */
    private function asNobody(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        $this->assertNull(auth()->user(),
            'Premise: the direct call must run with no principal, as an anonymous request does.');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * What the route-level control IS
     * ---------------------------------------------------------------------------------------------
     */

    public function test_premise_both_platform_analytics_actions_are_routed_where_this_file_says(): void
    {
        $this->assertSame(self::SCREEN, $this->routeFor('index')->uri());
        $this->assertSame(self::EXPORT, $this->routeFor('export')->uri());
    }

    /**
     * THE ROUTE-LEVEL CONTROL, read from the booted route table rather than from the route file,
     * because `route:cache` and a group's own middleware both make the file an incomplete answer.
     */
    public function test_the_route_level_control_is_auth_and_the_operator_gate(): void
    {
        foreach (['index', 'export'] as $action) {
            $middleware = $this->routeFor($action)->gatherMiddleware();

            $this->assertContains(PlatformOperatorOnly::class, $middleware,
                $action.' does not carry the platform-operator gate, and its handler has no check.');
            $this->assertContains('auth', $middleware,
                $action.' does not carry `auth`, which is the ONLY control for an anonymous caller: '
                .'PlatformOperatorOnly passes a null user through to the handler by design.');
        }
    }

    /**
     * SUFFICIENCY HAS A SECOND LIMB, and it is the one the limb above cannot see. CLAUDE.md records
     * that a later declaration of the same method+uri REPLACES the earlier one and silently drops
     * its middleware -- and a module's routes load from `app->booted()`, AFTER `routes/web.php`.
     * With no check in the handler, such a replacement would leave nothing at all.
     *
     * THIS WAS FIRST WRITTEN AS A COUNT -- *"each uri is declared exactly once"* -- AND THAT TEST
     * WAS STRUCTURALLY VACUOUS. Measured: the mutant that declares `GET platform/analytics` a
     * second time with no gate SURVIVED it. `RouteCollection::addToCollections()` assigns into
     * `$this->allRoutes[implode('|', $methods).$domain.$uri]` and `getRoutes()` returns
     * `array_values($this->allRoutes)`, so two declarations of one method+uri collapse to ONE
     * entry -- the later one -- and a count over the booted table can never exceed 1 for a given
     * slot. It could not have failed for the event it was written for. Kept as the measurement
     * rather than deleted, because a count over a route table is a shape that will be written here
     * again.
     *
     * The property that IS observable is the one that matters: whoever wins each uri slot must be
     * the gated action. A duplicate declaration then reddens either way -- it is a different action
     * (identity), or the same action without the gate (middleware).
     */
    public function test_the_route_that_wins_each_uri_slot_is_the_gated_action(): void
    {
        $winners = [];

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (in_array($route->uri(), [self::SCREEN, self::EXPORT], true) && in_array('GET', $route->methods(), true)) {
                $winners[$route->uri()][] = $route;
            }
        }

        foreach ([self::SCREEN => 'index', self::EXPORT => 'export'] as $uri => $action) {
            $this->assertCount(1, $winners[$uri] ?? [],
                'GET '.$uri.' resolved to no route, or to more than the one the route table can hold.');

            $winner = $winners[$uri][0];

            $this->assertSame(PlatformAnalyticsController::class.'@'.$action, $winner->getActionName(),
                'GET '.$uri.' is now served by something else. A later declaration wins the slot and '
                .'brings its own middleware, and this controller has no handler-level check behind it.');
            $this->assertContains(PlatformOperatorOnly::class, $winner->gatherMiddleware(),
                'the route that WINS GET '.$uri.' does not carry the platform-operator gate.');
        }
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * What the HANDLER does when it is reached. Called directly: no middleware runs.
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE MEASUREMENT (b)(2) ASKS FOR. Five principals, one of them nobody, every one of them
     * served every tenant's money by the handler itself.
     *
     * The operator leg is the premise: it proves the fixture really does produce a cross-tenant
     * file, so the four other legs are not passing because the figures are empty for everybody.
     */
    public function test_the_export_handler_serves_cross_tenant_money_to_every_principal_including_none(): void
    {
        [$merchant] = $this->twoTenantsWithMoney();

        $staff = $this->makeStaff($merchant);
        $this->grantPermission($staff, 'Manage Reports');

        $this->assertTrue(Schema::hasColumn('customers', 'type'),
            'Premise: the GAP-307 shape needs a `type` column on `customers`.');

        $shopper = Customer::forceCreate([
            'first_name' => 'Nour',
            'last_name' => 'Saleh',
            'email' => 'shopper-'.$this->uniqueFixtureRef().'@example.test',
            'password' => bcrypt('x'),
            'store_id' => 0,
            'type' => 'super admin',
        ]);

        $principals = [
            'the platform operator (premise: the file is really cross-tenant)' => $this->makePlatformAdmin(),
            'a merchant' => $merchant->fresh(),
            'a staff member holding Manage Reports' => $staff->fresh(),
            'a Customer row typed `super admin` (the GAP-307 shape)' => $shopper,
            'nobody at all' => null,
        ];

        foreach ($principals as $who => $principal) {
            if ($principal === null) {
                $this->asNobody();
            } else {
                $this->app['auth']->forgetGuards();
                $this->actingAs($principal, 'web');
            }

            $response = app(PlatformAnalyticsController::class)
                ->export(Request::create('/'.self::EXPORT, 'GET'));

            $body = $response->getContent();

            $this->assertSame(200, $response->getStatusCode(),
                'the handler did not answer for '.$who.'; a non-200 here would make the currency '
                .'assertions below pass for the wrong reason');

            foreach (['USD', 'SYP'] as $currency) {
                $this->assertStringContainsString($currency, $body,
                    'the export handler, called directly, did NOT carry '.$currency.' for '.$who
                    .' -- if this is red the handler has grown a predicate and (b)(2) has moved');
            }
        }
    }

    /**
     * The screen half of the same measurement, asserted on the view's DATA and not on rendered
     * HTML: the shared admin chrome has its own history of answering 500 for a principal who
     * resolves no store (`GAP-216`), and a 500 from the layout would hide what the handler did.
     */
    public function test_the_screen_handler_reads_every_tenant_for_a_merchant_called_directly(): void
    {
        [$merchant] = $this->twoTenantsWithMoney();

        $this->app['auth']->forgetGuards();
        $this->actingAs($merchant->fresh(), 'web');

        $view = app(PlatformAnalyticsController::class)
            ->index(Request::create('/'.self::SCREEN, 'GET'));

        $this->assertSame('platform.analytics', $view->name());

        $figures = $view->getData()['figures'];

        $this->assertSame('2', $this->plainDigits($figures['stores']->value()),
            'the screen handler, called directly as a MERCHANT, reported a store count other than '
            .'the two tenants on the platform');
    }

    /** Figures are wrapped in bidi isolates for mixed-script rendering; compare without them. */
    private function plainDigits(?string $text): string
    {
        return str_replace(["\u{2066}", "\u{2069}"], '', (string) $text);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The composition: the two gates PARTITION the principals, they do not back each other up
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * `PlatformOperatorOnly` IS NOT DEFAULT-DENY, and that is deliberate and documented in the
     * middleware itself: `auth` runs first and owns the anonymous case, and answering 403 here
     * would replace the sign-in redirect with a dead end. Measured rather than quoted, because the
     * consequence is the sharp half of (b)(2): for an anonymous caller the whole control is `auth`,
     * and the handler behind it serves the platform's figures to nobody at all (asserted above).
     *
     * The merchant leg is the control: it proves this probe can observe a refusal, so the
     * anonymous leg is not passing because the middleware never refuses anything.
     */
    public function test_the_operator_gate_alone_admits_an_anonymous_caller_and_defers_to_auth(): void
    {
        $this->asNobody();

        // A real Response, because handle() declares the return type: a stdClass sentinel makes
        // the probe die with a TypeError INSIDE the pass-through branch, which measures the same
        // thing by accident and asserts nothing.
        $sentinel = new \Illuminate\Http\Response('PASSED-THROUGH-TO-THE-HANDLER', 299);

        $answer = (new PlatformOperatorOnly())->handle(
            Request::create('/'.self::SCREEN, 'GET'),
            fn () => $sentinel
        );

        $this->assertSame($sentinel, $answer,
            'PlatformOperatorOnly refused an anonymous caller. If this is red the middleware is now '
            .'default-deny, which is a tightening -- but `auth` no longer owns the sign-in redirect, '
            .'so check that a signed-out visitor is still redirected and not told 403.');

        [$merchant] = $this->makeTenant();
        $this->app['auth']->forgetGuards();
        $this->actingAs($merchant->fresh(), 'web');

        try {
            (new PlatformOperatorOnly())->handle(
                Request::create('/'.self::SCREEN, 'GET'),
                fn () => $sentinel
            );
            $this->fail('Control: PlatformOperatorOnly admitted a signed-in merchant, so the '
                .'anonymous leg above proves nothing.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode(),
                'the gate must answer 403 and never 401: the shipped Flutter client forces a logout '
                .'on any 401');
        }
    }
}
