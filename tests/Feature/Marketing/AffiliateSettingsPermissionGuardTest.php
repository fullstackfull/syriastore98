<?php

namespace Tests\Feature\Marketing;

use App\Http\Middleware\AffiliateSettingsPermissionGuard;
use App\Models\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-962` (`F-7`) — THE ONLY WRITER OF A MONEY RULE ASKED NO PERMISSION AT ALL.
 * =================================================================================================
 *
 * Found by the independent authorization review of this lane's `F2` work, not by a failure.
 * `Workdo\ProductAffiliate\app\Http\Controllers\ProductAffiliateController::store()` is the only
 * write to `affiliate_settings` in the product. `index()`, three methods above it, requires
 * `isAbleTo('Manage Affiliate Product')`. `store()` requires **nothing** beyond its route group's
 * `['auth', 'web', 'PlanModuleCheck:ProductAffiliate']` — so any authenticated `web` principal of
 * an entitled store could set that store's commission percentage and payout minimum, which is the
 * rule {@see \App\Support\Referrals\ReferralRewards::rewardRule()} reads on every rewarded order.
 * A delegated staff member with a role carrying none of the affiliate permissions could move every
 * future referral payout.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A HOST MIDDLEWARE, AND WHY THE HANDLER IS DRIVEN DIRECTLY RATHER THAN OVER HTTP
 * -------------------------------------------------------------------------------------------------
 *
 * `packages/workdo/` must not be edited, and the module's routes are registered from
 * `$this->app->booted()` — after `routes/web.php` — so a host re-declaration would lose route
 * matching and the guard would silently not apply. `appendToGroup('web', …)` is the vehicle the
 * lane already used for {@see \App\Http\Middleware\AffiliateRateRangeGuard}, for the same reasons.
 *
 * And `ProductAffiliate` is **not** in `PackageServiceProvider::$staticAddons`, so in a test its
 * routes do not exist: a request to `productaffiliate` answers **404**, which satisfies "the write
 * was refused" for entirely the wrong reason. `handle()` is therefore called directly with a
 * request bound to the named route, exactly as `AffiliateRateRangeGuardTest` does and for the
 * reason its docblock gives.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT MAKES EACH CASE NON-VACUOUS
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **A bare 302 proves nothing**, and a flash that says `Permission denied` proves almost
 *    nothing either: `resources/lang/en.json` maps that string onto `PlanModuleCheck`'s own, so
 *    after translation the two are the same bytes and no flash assertion can say which middleware
 *    answered. This guard therefore names the permission it refused on, like
 *    {@see \App\Http\Middleware\FinancePermission} does, and every refusal case keys on that.
 * 2. **Every refusal has a positive control.** A guard that refused everybody would pass every
 *    negative case; the permission holder and the operator are what separate a gate from a wall.
 * 3. **The operator limb comes first and is tested**, because `isAbleTo()` alone REFUSES the
 *    platform operator — Laratrust has no super-admin bypass and the operator holds no merchant
 *    role. Reversing the two limbs is a lockout, not a tightening.
 * 4. **Inertness is measured, not claimed** — on another route, on an unnamed route, and on a
 *    request the router never matched at all.
 */
final class AffiliateSettingsPermissionGuardTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;
    use StripsSourceComments;

    private const CONTROLLER =
        'packages/workdo/ProductAffiliate/src/app/Http/Controllers/ProductAffiliateController.php';

    /** The guard's own answer on the last {@see self::guard()} call. */
    private mixed $answer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['session.store']->forget('error');
    }

    /** Builds a request matched to a named route, the way the router would hand it to the stack. */
    private function requestFor(?string $routeName, string $method = 'POST'): Request
    {
        $request = Request::create('/productaffiliate', $method, ['percentage' => '2.5']);

        if ($routeName === null) {
            /* NO ROUTE AT ALL: a request the router never matched, which is what the stack sees
               for a 404 and for a middleware running outside routing. */
            return $request;
        }

        $route = new Route($method, 'productaffiliate', []);

        if ($routeName !== '') {
            $route->name($routeName);
        }

        $route->bind($request);
        $request->setRouteResolver(static fn (): Route => $route);

        return $request;
    }

    /** Runs the guard and reports whether it passed the request on. */
    private function guard(Request $request): bool
    {
        $reached = false;

        $this->answer = (new AffiliateSettingsPermissionGuard)->handle($request, function () use (&$reached) {
            $reached = true;

            return response('ok');
        });

        return $reached;
    }

    /** Runs the guard, asserts it refused, and returns the reason the principal is given. */
    private function refusalReason(Request $request): string
    {
        $this->app['session.store']->forget('error');

        $this->assertFalse($this->guard($request), 'the guard admitted the request');
        $this->assertInstanceOf(RedirectResponse::class, $this->answer,
            'the refusal is not a redirect, so the principal is left on a page with no answer');

        $reason = $this->app['session.store']->get('error');

        $this->assertIsString($reason,
            'the refusal flashed nothing to the `error` key, which is one of the only two sources '
            . 'layouts/app.blade.php renders -- the F-1 lesson, one guard over');

        return $reason;
    }

    // =============================================================================================
    //  1. THE PREMISES. Both are claims about a VENDORED file, so both are read rather than assumed
    // =============================================================================================

    /**
     * THE HOLE ITSELF: the writer asks no permission, while the reader three methods above does.
     *
     * If upstream ever adds a check to `store()`, this case fails and says so — which is the
     * correct outcome, because the guard would then be asking the question twice and somebody has
     * to decide whether to keep it.
     */
    public function test_the_premise_the_vendored_writer_asks_no_permission_and_the_reader_does(): void
    {
        $methods = [];

        foreach ($this->methodsIn(self::CONTROLLER) as $method) {
            $methods[$method['name']] = $method['body'];
        }

        $this->assertArrayHasKey('store', $methods, 'the only writer of affiliate_settings is gone');
        $this->assertArrayHasKey('index', $methods);

        $this->assertStringContainsString("isAbleTo('Manage Affiliate Product')", $methods['index'],
            'index() no longer names the permission, so the name this guard enforces is no longer '
            . "the module's own and must be re-derived from its seeder");
        $this->assertStringNotContainsString('isAbleTo', $methods['store'],
            'store() now asks a permission of its own: the hole F-7 records is closed upstream and '
            . 'this host guard should be re-read rather than left asking the same question twice');
        $this->assertStringContainsString('$setting->percentage = $request->percentage', $methods['store'],
            'store() no longer assigns the rate, so this file is guarding the wrong handler');
    }

    /**
     * AND THE NAME IS THE MODULE'S OWN, taken from its seeder rather than invented.
     *
     * A permission no row exists for can be held by no role, so gating on an invented name is a
     * permanent refusal for every merchant. This one is created AND granted to the global `admin`
     * role by the module's own `PermissionTableSeeder`, which the enable path runs.
     */
    public function test_the_premise_the_permission_is_the_one_the_module_seeds(): void
    {
        $seeder = (string) file_get_contents(base_path(
            'packages/workdo/ProductAffiliate/src/database/seeders/PermissionTableSeeder.php'
        ));

        $this->assertStringContainsString(
            "'" . AffiliateSettingsPermissionGuard::PERMISSION . "'",
            $seeder,
            'the guard enforces a permission the module does not seed, which is a permanent '
            . 'refusal rather than a gate'
        );
        $this->assertStringContainsString("Role::where('name','admin')", $seeder,
            'the seeder no longer grants the permission to the role every merchant holds, so this '
            . 'gate may now refuse the tenant owner as well');
    }

    // =============================================================================================
    //  2. THE GATE, IN BOTH DIRECTIONS
    // =============================================================================================

    public function test_a_merchant_without_the_permission_cannot_write_the_commission_rate(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $this->actingAs($merchant->fresh());

        $reason = $this->refusalReason($this->requestFor('productaffiliate.store'));

        $this->assertStringContainsString(AffiliateSettingsPermissionGuard::PERMISSION, $reason,
            'the refusal does not name the permission, so it cannot be told apart from the plan '
            . "gate's refusal, which translates to the same bytes");
        $this->assertNotNull($store->id);
    }

    /** THE POSITIVE CONTROL. Without it, a guard that refused everybody would pass every case above. */
    public function test_a_merchant_holding_the_permission_is_admitted(): void
    {
        [$merchant] = $this->makeTenant();
        $this->grantPermission($merchant, AffiliateSettingsPermissionGuard::PERMISSION);

        $merchant = $merchant->fresh();

        $this->assertTrue($merchant->isAbleTo(AffiliateSettingsPermissionGuard::PERMISSION),
            'the fixture does not hold the permission, so admitting it would measure nothing');

        $this->actingAs($merchant);

        $this->assertTrue($this->guard($this->requestFor('productaffiliate.store')),
            'the principal the module grants this permission to was refused by the guard');
    }

    /**
     * THE OPERATOR LIMB, WHICH IS FIRST FOR A MEASURED REASON.
     *
     * `isAbleTo()` alone refuses the platform operator: operator status is a string comparison on
     * `users.type` and the operator holds no merchant role. A guard that asked the permission
     * first would lock them out of a settings write they are entitled to, which CLAUDE.md records
     * having happened once already for six finance names.
     */
    public function test_the_platform_operator_is_admitted_without_holding_the_permission(): void
    {
        $operator = $this->makeMerchant(['type' => 'super admin']);

        $this->assertFalse($operator->isAbleTo(AffiliateSettingsPermissionGuard::PERMISSION),
            'the operator fixture holds the permission, so this case would pass through the wrong limb');

        $this->actingAs($operator->fresh());

        $this->assertTrue($this->guard($this->requestFor('productaffiliate.store')),
            'the platform operator was refused -- the permission limb is running before the operator limb');
    }

    /**
     * AND A MISSING PERMISSION ROW DOES NOT LOCK THE OPERATOR OUT, which is the lockout this
     * project has actually suffered.
     *
     * The gate is deliberately HARD rather than conditional on the row existing: the module's own
     * `index()` already refuses outright on the same name, so in an install whose seeder never ran
     * the screen is unreachable anyway and this guard adds no new lockout — while a conditional
     * gate would leave the write open in exactly that state. What must never happen is the
     * operator being refused, and that is asserted here rather than reasoned about.
     */
    public function test_a_missing_permission_row_refuses_the_merchant_and_still_admits_the_operator(): void
    {
        [$merchant] = $this->makeTenant();
        $this->grantPermission($merchant, AffiliateSettingsPermissionGuard::PERMISSION);

        Permission::where('name', AffiliateSettingsPermissionGuard::PERMISSION)->delete();
        $this->app['cache']->flush();

        $operator = $this->makeMerchant(['type' => 'super admin']);
        $this->actingAs($operator->fresh());

        $this->assertTrue($this->guard($this->requestFor('productaffiliate.store')),
            'with the permission row gone the platform operator is locked out of a settings write');

        $this->actingAs($merchant->fresh());

        $reason = $this->refusalReason($this->requestFor('productaffiliate.store'));
        $this->assertStringContainsString(AffiliateSettingsPermissionGuard::PERMISSION, $reason);
    }

    /** NOBODY AT ALL IS REFUSED, not admitted. The route's own `auth` is a vendored file's property. */
    public function test_an_anonymous_request_is_refused(): void
    {
        $this->assertNull(auth('web')->user(), 'the premise: nobody is signed in');

        $reason = $this->refusalReason($this->requestFor('productaffiliate.store'));

        $this->assertStringContainsString(AffiliateSettingsPermissionGuard::PERMISSION, $reason);
    }

    /** EVERY WRITE VERB THE RESOURCE DECLARES, not only the one the shipped form posts. */
    public function test_all_three_resource_write_routes_are_guarded(): void
    {
        [$merchant] = $this->makeTenant();
        $this->actingAs($merchant->fresh());

        foreach ([
            'productaffiliate.store' => 'POST',
            'productaffiliate.update' => 'PUT',
            'productaffiliate.destroy' => 'DELETE',
        ] as $routeName => $method) {
            $reason = $this->refusalReason($this->requestFor($routeName, $method));

            $this->assertStringContainsString(AffiliateSettingsPermissionGuard::PERMISSION, $reason,
                "[{$routeName}] was refused without naming the permission");
        }
    }

    // =============================================================================================
    //  3. INERT EVERYWHERE ELSE — the half that makes a group-registered middleware safe
    // =============================================================================================

    /**
     * A GUARD ON THE `web` GROUP RUNS ON EVERY MERCHANT REQUEST IN THE PRODUCT, so "it only
     * affects the affiliate settings write" is a claim that has to be measured, not asserted.
     *
     * The three cases are the three ways a request can arrive without being the one guarded: a
     * different named route, a route with no name, and no matched route at all. The second and
     * third are the ones a `routeIs()` short-circuit gets wrong if it is ever rewritten to read
     * the URI or the method instead.
     */
    public function test_it_is_inert_on_every_other_route(): void
    {
        [$merchant] = $this->makeTenant();
        $this->actingAs($merchant->fresh());

        foreach (['dashboard', 'coupon.store', 'product.store', 'marketing.overview'] as $elsewhere) {
            $this->assertTrue($this->guard($this->requestFor($elsewhere)),
                "[{$elsewhere}] the guard refused a route it is not for");
        }
    }

    public function test_it_is_inert_on_an_unnamed_route(): void
    {
        [$merchant] = $this->makeTenant();
        $this->actingAs($merchant->fresh());

        $this->assertTrue($this->guard($this->requestFor('')),
            'the guard refused a route that carries no name at all');
    }

    public function test_it_is_inert_when_the_router_matched_nothing(): void
    {
        [$merchant] = $this->makeTenant();
        $this->actingAs($merchant->fresh());

        $request = $this->requestFor(null);

        $this->assertNull($request->route(), 'the premise: this request has no matched route');
        $this->assertTrue($this->guard($request),
            'the guard refused a request the router never matched, which is every 404 in the product');
    }

    // =============================================================================================
    //  4. IT IS ACTUALLY RUN, AND IN THE RIGHT PLACE
    // =============================================================================================

    /**
     * Asserted over comment-stripped source, because `bootstrap/app.php` explains this guard in a
     * comment that names the class — a census that reads comments can be satisfied by prose about
     * the thing it measures.
     */
    public function test_the_guard_is_appended_to_the_web_group_before_the_rate_guard(): void
    {
        $source = $this->sourceWithoutComments('bootstrap/app.php');

        $permission = strpos($source,
            "appendToGroup('web', \\App\\Http\\Middleware\\AffiliateSettingsPermissionGuard::class)");
        $range = strpos($source,
            "appendToGroup('web', \\App\\Http\\Middleware\\AffiliateRateRangeGuard::class)");

        $this->assertNotFalse($permission,
            'the permission guard is not registered on the `web` group, so nothing runs it');
        $this->assertNotFalse($range, 'the rate guard registration is gone');

        $this->assertLessThan($range, $permission,
            'the range guard runs first, so a principal with no right to touch this setting at '
            . 'all is told which bound their value missed instead of being refused');
    }
}
