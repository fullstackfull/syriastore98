<?php

namespace App\Http\Middleware;

use App\Models\Customer;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * `P4-F101` — A SHOPPER SIGNED IN BY A STOREFRONT ROUTE MUST BELONG TO THAT STOREFRONT'S STORE.
 * =================================================================================================
 *
 * THE DEFECT. Three of the eight vendored social sign-in modules resolve a returning shopper with
 * no store predicate and log the result straight into the `customers` guard:
 *
 *   `GoogleLogin::handleGoogleCallback()`        `Customer::where('social_id', $user->id)->first()`
 *   `Signinwithgithub::handleGithubCallback()`   `Customer::where('social_id', $user->id)->first()`
 *   `SignInWithSlack::handleSlackCallback()`     `Customer::where('email', $user->email)->first()`
 *
 * followed by `Auth::guard('customers')->login($row)`. So a shopper arriving at store B's button
 * with a provider identity that already exists on store A is signed in **as store A's customer** —
 * and Slack's, keyed on email alone, adopts a row with no `social_type` at all: an ordinary
 * password account belonging to somebody else. Measured live, not read: all three reproduce in
 * `SocialLoginCrossStoreAdoptionTest` on the real module routes.
 *
 * Five siblings scope correctly (Bitbucket, Facebook, LinkedIn, Outlook, Twitter), as does the
 * host's own `CustomerLoginController::login()` and even GoogleLogin's OWN new-user branch, whose
 * `attempt()` passes `'store_id' => ...`. **So the predicate this middleware enforces is the one the
 * codebase already uses in six places**, not a rule invented here.
 *
 * WHY THE TENANT SCOPE DOES NOT SAVE IT. `Customer` is in `config/tenancy.php`'s `scoped_models`
 * and normally filters. But the callback route is `{slug}/auth/<provider>/call-back` under plain
 * `web` with **no `ActiveTheme`**, so `StoreScope::storefrontStoreId()` returns null,
 * `resolveTenant()` is `MODE_UNRESOLVED`, and `null_tenant => 'open'` adds **no predicate**.
 * CLAUDE.md: *never let the scope be your only tenant check.*
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY HERE, AND NOT IN THE THREE PLACES THAT LOOK MORE OBVIOUS
 * -------------------------------------------------------------------------------------------------
 *
 * **NOT IN THE MODULES.** `packages/workdo/` is vendored and under a modification guard
 * (`guard-no-workdo-changes.sh` in CI); an in-place edit is reverted by the next upstream update and
 * leaves no patch record.
 *
 * **NOT IN `CustomerLoginController`, WHICH IS WHERE `S29` PUT ITS CONTROL.** S29 is the precedent
 * for the MECHANISM — host-side, modules untouched — and its own write-up says why its LOCATION
 * cannot be reused: *"the social button keeps working, because the modules authenticate through
 * `Auth::guard('customers')->attempt()` and never reach this controller."* The same is true of
 * `login()`.
 *
 * **NOT AN AUTH EVENT LISTENER, AND THIS ONE IS A TRAP WORTH RECORDING.** `Illuminate\Auth\Events\Login`
 * fires at exactly the right moment, so a listener is the obvious first choice. But
 * `SessionGuard::login()` fires the event and **then** calls `setUser($user)`. A listener that calls
 * `logout()` therefore has its work half-undone inside the same call: the session is cleared, but
 * `$this->user` is re-set and `loggedOut` reset to false, so `auth('customers')->check()` stays
 * **true** for the rest of the request and `assertAuthenticated()` would pass against a login the
 * control had refused. Read from the framework source before writing this file, not after a red
 * test.
 *
 * **SO: MIDDLEWARE APPENDED TO THE `web` GROUP**, checking after `$next($request)` — the mechanism
 * the tenancy skill prescribes for containing a vendored module, because a group registration
 * survives `route:cache` (the cache stores declared middleware NAMES unexpanded) and a module's own
 * route re-declaration cannot drop it. By the time it runs, the handler has finished, the guard and
 * the session agree, and nothing calls `setUser()` afterwards.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE SCOPE IS DELIBERATELY THE ADOPTION MOMENT, NOT EVERY MISMATCHED SESSION
 * -------------------------------------------------------------------------------------------------
 *
 * It refuses only when **this request performed the sign-in**: no customer on the guard before
 * `$next()`, one after. A shopper who was ALREADY signed in and walks onto another store's pages is
 * left alone — that is a separate, pre-existing finding (one domain-wide session cookie carries a
 * store-A session onto store B, `config/session.php`'s domain and the absence of any logout on
 * mismatch), and it is **not** this one. Widening to every request would change what shoppers
 * observe across the whole storefront, which is a product decision rather than a refusal of an
 * adoption, so it stays out and the other finding stays open on its own row.
 *
 * ON A NON-STOREFRONT ROUTE IT DOES NOTHING. `getRouteStoreId()` answers only for a route whose
 * first segment is `{slug}`/`{slug?}` or which carries a `storeSlug` parameter — the project's own
 * helper, reused rather than re-derived. Merchant panel routes, operator routes and the API return
 * null and are untouched. The `api` group is not `web`, so `CustomAuth`'s token logins never reach
 * this file at all.
 *
 * IT REFUSES; IT NEVER REDIRECTS A SUCCESSFUL SIGN-IN. A shopper whose own store row carries the
 * provider identity matches and passes straight through — asserted, because a control that only
 * denies is indistinguishable from the feature being broken.
 */
class RefuseCrossStoreCustomerSession
{
    /**
     * The audit line, so a refusal is observable rather than silent.
     *
     * No email, no provider identity and no name: the whole point is that the row belongs to
     * somebody else, so logging its address would copy another tenant's personal data into the log
     * to record that it was protected. Ids and store ids only.
     */
    public const LOG_MESSAGE = 'refused a storefront sign-in that resolved a customer of another store';

    public function handle(Request $request, Closure $next): Response
    {
        /*
         * BEFORE: was anybody already signed in on the shopper guard?
         *
         * `id()` rather than `user()` so a mismatched pre-existing session is not loaded as a
         * model here -- it is read, compared and discarded.
         */
        $before = Auth::guard('customers')->id();

        $response = $next($request);

        if ($before !== null) {
            // Not an adoption: this request did not perform the sign-in. See the class docblock.
            return $response;
        }

        $storeId = getRouteStoreId();

        if ($storeId === null) {
            // Not a storefront slug route, so there is no store for a shopper to belong to.
            return $response;
        }

        $customer = Auth::guard('customers')->user();

        if (! $customer instanceof Customer) {
            return $response;
        }

        if ((int) $customer->store_id === (int) $storeId) {
            // The ordinary case, and the one the preservation tests drive.
            return $response;
        }

        Auth::guard('customers')->logout();
        $request->session()->regenerateToken();

        Log::warning(self::LOG_MESSAGE, [
            'route' => $request->route()?->uri(),
            'route_store_id' => (int) $storeId,
            'customer_id' => (int) $customer->id,
            'customer_store_id' => (int) $customer->store_id,
        ]);

        /*
         * SOMEWHERE SENSIBLE ON THIS STORE, guarded on the route existing: the storefront login
         * route is declared by the host, but this middleware runs on every `web` request and must
         * not turn a refusal into a `RouteNotFoundException`. `getStore()` is the project's own
         * slug resolver.
         */
        $slug = $request->route()?->parameter('slug') ?? $request->route()?->parameter('storeSlug');

        if (is_string($slug) && $slug !== '' && Route::has('customer.login')) {
            return redirect()->route('customer.login', $slug)->with(
                'error',
                __('That account belongs to a different store. Please sign in with this store\'s own account.')
            );
        }

        return $response;
    }
}
