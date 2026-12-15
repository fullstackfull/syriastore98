<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Policies\UserPolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GAP-962` (`F-7`) — THE ONLY WRITER OF A MONEY RULE ASKED FOR NO PERMISSION AT ALL.
 * =================================================================================================
 *
 * Found by the independent authorization review of this lane's rate-range work, and measured
 * against the vendored source rather than taken on trust
 * ({@see \Tests\Feature\Marketing\AffiliateSettingsPermissionGuardTest} reads both methods with
 * PHP's tokeniser and asserts the asymmetry in both directions):
 *
 *   `Workdo\ProductAffiliate\app\Http\Controllers\ProductAffiliateController::index()`
 *       -> `if (auth()->user()->isAbleTo('Manage Affiliate Product'))`
 *   `…::store()`  — the ONLY write to `affiliate_settings` in the product —
 *       -> no permission check of any kind; it validates two fields as `required` and assigns.
 *
 * The route group is `['auth', 'web', 'PlanModuleCheck:ProductAffiliate']`, so what stood between
 * an authenticated principal and that write was: being signed in, and the store being entitled to
 * the module. **Any `web` principal of an entitled store could set that store's commission
 * percentage and payout minimum** — the rule {@see \App\Support\Referrals\ReferralRewards} reads
 * on every rewarded order, and the figure `reverse()` recomputes a recovery from. A delegated
 * staff member whose role carries none of the affiliate permissions could move every future
 * referral payout, and nothing in the product would record that they had.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A HOST MIDDLEWARE ON THE `web` GROUP
 * -------------------------------------------------------------------------------------------------
 *
 * `packages/workdo/` is vendored and must not be edited — an in-place fix is reverted by the next
 * upstream update and is refused by `guard-no-workdo-changes.sh`. The route cannot be re-declared
 * from the host either: the addon registers its routes from `$this->app->booted()`, i.e. AFTER
 * `routes/web.php` is read, and `RouteCollection` keys on method+domain+uri, so the module's
 * declaration would win the slot and the middleware would silently disappear. A group
 * registration also survives `route:cache`, because the cache stores declared middleware names
 * unexpanded. {@see AffiliateRateRangeGuard} is the sibling that closes the same form's range
 * question, and `BulkDeleteTenantGuard`, `ModuleResourceOwnershipGuard` and
 * `CampaignsCostOwnershipGuard` are the house precedents.
 *
 * SCOPED BY ROUTE NAME, and inert on everything else before it looks at anything.
 * `Route::resource('productaffiliate', …)` names the three write routes
 * `productaffiliate.store`, `.update` and `.destroy`. `update()` and `destroy()` are empty stubs
 * today; they are covered anyway, because "the stub is harmless" is a property of a vendored file
 * upstream is free to fill in, and a guard scoped to the methods somebody happened to read is the
 * census failure this project records. The GET screens are deliberately NOT covered: `create()`,
 * `edit()` and `show()` render views that carry no tenant data (two of them name a Blade file that
 * does not exist), and `index()` already gates itself.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ORDER OF THE TWO LIMBS IS THE WHOLE OF THE AUTHORIZATION DESIGN
 * -------------------------------------------------------------------------------------------------
 *
 * The operator is tested FIRST. Laratrust runs with `permissions_as_gates => false` and there is
 * no super-admin bypass: operator status is a string comparison on `users.type`, and the platform
 * operator holds no merchant role, so `isAbleTo()` alone REFUSES them. Asking the permission first
 * would be a lockout rather than a tightening — `App\Http\Middleware\FinancePermission`'s docblock
 * records that happening once already, for six unseeded finance names.
 *
 * {@see UserPolicy::isOperator()} is the shared predicate, not a fourth copy of the comparison.
 * Its `rtrim` is of SPACE only and is deliberate: it matches MySQL's PAD SPACE collation, under
 * which a trailing space is ignored and a leading one is not. The trait predicate
 * `ComparesRowOwnership::isPlatformOperator()` uses `trim()`, which would admit `' super admin'`
 * as the operator where the engine would not — the wrong direction for an ADMIT limb, so this
 * guard uses the policy's.
 *
 * -------------------------------------------------------------------------------------------------
 * A HARD GATE, AND THE CONDITIONAL ALTERNATIVE WAS CONSIDERED AND REJECTED WITH A REASON
 * -------------------------------------------------------------------------------------------------
 *
 * `ComparesRowOwnership::permissionIsEnforceable()` exists because a permission with no
 * `permissions` row can be held by no role, so a hard gate on a missing name is a permanent
 * refusal. The guards that use it all have an ownership limb behind it, so their degraded state is
 * still "authenticated and same-store". This guard has no such limb — the handler's own
 * `created_by`/`store_id` predicate is the tenancy half — so a conditional gate would degrade to
 * exactly today's hole: any authenticated principal of the store.
 *
 * NO LEGITIMATE FLOW IS BROKEN BY THIS, which is the acceptance argument and is a measurement
 * rather than an opinion: `index()` already refuses the settings SCREEN to anyone without this
 * permission, so a principal this guard turns away could never have reached the form in the
 * product. The only way to drive `store()` without the permission was to post to it directly.
 * The merchant who owns the tenant is unaffected — the module's seeder grants the permission to
 * the global `admin` role every merchant holds — so what this refuses is a delegated staff member
 * whose role does not carry it, which is exactly who `index()` already refuses.
 *
 * The gate is therefore hard, and the lockout argument does not apply here for a measured reason:
 * the module's own `index()` refuses outright on the SAME name with no condition, so in an install
 * whose `PermissionTableSeeder` never ran the screen cannot be opened in the first place and this
 * guard takes nothing away. The one thing that must never happen is the OPERATOR being locked out,
 * and the operator limb above is first precisely so that it cannot be — asserted, in that exact
 * state, by `test_a_missing_permission_row_refuses_the_merchant_and_still_admits_the_operator`.
 *
 * NO LOG LINE, deliberately. Every `warning`/`critical` level call in `app/` is censused into
 * `docs/security/P01-OBSERVABILITY-INVENTORY.md`; adding one here is a documented change of its
 * own rather than a side effect of a gate, and the refusal is already visible to the principal and
 * attributable to this guard by its message. (The level name is written without its call
 * parentheses above so that this paragraph cannot satisfy that census.)
 */
class AffiliateSettingsPermissionGuard
{
    /**
     * The permission the MODULE defines, taken from its own `PermissionTableSeeder` rather than
     * invented, and the one `index()` already requires. The seeder creates it and grants it to the
     * global `admin` role, which every merchant holds — so this refuses delegated staff whose role
     * does not carry it, and nobody else.
     */
    public const PERMISSION = 'Manage Affiliate Product';

    /** The three write routes `Route::resource('productaffiliate', …)` declares. */
    private const GUARDED_ROUTES = [
        'productaffiliate.store',
        'productaffiliate.update',
        'productaffiliate.destroy',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        // FIRST STATEMENT, so this guard is inert on every other request in the product. `routeIs`
        // answers false for a request the router never matched and for a route with no name.
        if (! $request->routeIs(self::GUARDED_ROUTES)) {
            return $next($request);
        }

        /*
         * EXPLICIT GUARD NAME, NEVER `auth()->user()`. The default guard is mutable here --
         * `CustomAuth` logs a token's owner into whichever of the three guards matches its
         * tokenable class, and `actingAs($customer, 'customers')` sets it in tests -- so
         * `auth()->user()` can answer with an `App\Models\Customer`, on which `isAbleTo()` would be
         * a fatal rather than a refusal.
         *
         * The `instanceof` is the same question asked once: it refuses an anonymous request and a
         * principal of the wrong class together, fail-closed. The route's own `auth` middleware
         * makes the anonymous case defence in depth today, and "the group has auth" is a property
         * of a vendored file this repository may not edit and upstream may change.
         */
        $user = auth('web')->user();

        if (! $user instanceof User) {
            return $this->deny($request);
        }

        if (UserPolicy::isOperator($user)) {
            return $next($request);
        }

        if (! $user->isAbleTo(self::PERMISSION)) {
            return $this->deny($request);
        }

        return $next($request);
    }

    /**
     * THE REFUSAL NAMES THE PERMISSION, and that is not decoration.
     *
     * `resources/lang/en.json` maps `"Permission denied"` onto `"Permission denied "`, so after
     * translation this guard's refusal and `PlanModuleCheck`'s are the same bytes and no flash
     * could say which one answered. Naming the permission — the shape
     * {@see FinancePermission::deny()} already uses — gives the refusal a reason that is this
     * guard's alone, for the merchant reading it and for the tests keying on it.
     *
     * A REDIRECT WITH A FLASH, NOT A `ValidationException` AND NOT A BARE 403. `F-1` measured that
     * the merchant layout renders exactly two flash sources, both toasts, and that a validation
     * error bag reaches no rendered surface at all; a 403 error page would lose the screen. The
     * JSON branch exists because the same group serves AJAX callers and a redirect is unreadable
     * to one.
     */
    private function deny(Request $request): Response
    {
        $message = __('Permission denied') . ' (' . self::PERMISSION . ')';

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['status' => 'error', 'message' => $message], 403);
        }

        return redirect()->route('dashboard')->with('error', $message);
    }
}
