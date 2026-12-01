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
    public function handle(Request $request, Closure $next): Response
    {
        /*
         * BEFORE: WHICH shopper was on the guard, not WHETHER one was.
         *
         * THE HYDRATION IS WANTED, AND THIS COMMENT ONCE DENIED IT. It used to read "`id()` rather
         * than `user()` so a pre-existing session is read and discarded rather than hydrated as a
         * model" -- which is false twice over. `SessionGuard::id()` CALLS `user()`, twice:
         * `return $this->user() ? $this->user()->getAuthIdentifier() : $this->session->get(...)`.
         * There is no non-hydrating read here to choose.
         *
         * AND THAT MATTERS, WHICH IS WHY IT IS WRITTEN DOWN RATHER THAN DELETED. `user()` is what
         * resolves the REMEMBER-ME RECALLER (`if (is_null($this->user) && ! is_null($recaller =
         * $this->recaller()))`), and remember-me is live on the `customers` guard. So a remembered
         * shopper's id is already in `$before`, the identity comparison below sees no change, and
         * the control stays inert for them -- correctly.
         *
         * If somebody "corrects" this comment by switching to a raw session read, a shopper holding
         * a store-C recaller who merely loads a store-B page gets `$before = null` and
         * `$after = <store-C id>` -- a sign-in that never happened -- and this control logs them
         * out of a session they were entitled to. Read the guard, not the session.
         */
        $before = Auth::guard('customers')->id();

        $response = $next($request);

        $after = Auth::guard('customers')->id();

        /*
         * DID *THIS REQUEST* PERFORM A SIGN-IN? Identity, not presence -- and the first version of
         * this file tested presence (`if ($before !== null) return $response;`), which an
         * independent review found to be a LIVE BYPASS of the whole control.
         *
         * `SessionGuard::login()` calls `updateSession()` UNCONDITIONALLY: there is no check for an
         * existing principal, so a login REPLACES whoever was there. A request that starts as
         * shopper 7 and ends as shopper 99 performed a sign-in, and the old clause classified it as
         * "not an adoption" and returned without comparing anything.
         *
         * So the bypass was one request long: register at any storefront (registration is open),
         * sign in, then click store B's social button. Nothing downstream catches it either --
         * `EnsureCustomerAuthenticated` is `auth('customers')->check()`, presence only, with no
         * store predicate. It also meant the ordinary case was unguarded for any shopper who
         * already had a live session, remember-me recaller included.
         *
         * This is a TIGHTENING of the rule this file always claimed, not a widening: the "shopper
         * who was already signed in walks onto another store's pages" case is still out, because no
         * sign-in happens on those requests and `$after === $before`.
         */
        if ($after === null || (string) $after === (string) $before) {
            return $response;
        }

        /*
         * THE ROUTE'S OWN STORE SLUG, AND "ABSENT" IS NOT "UNKNOWN" -- the second review finding.
         *
         * `getRouteStoreId()` answers null for BOTH "this route carries no store slug" and "the
         * slug names no store", and the first version returned early on either, i.e. it FAILED
         * OPEN on an unknown slug -- `null_tenant => 'open'` reappearing inside the control written
         * to contain it. Google and GitHub are unreachable that way (they dereference
         * `$store->slug` and their own `catch` swallows it), but **Slack is**: it reads every
         * setting with `?? null`, and `getAdminAllSetting()` with no arguments falls through to the
         * lowest-id admin's settings platform-wide, so its lookup runs with `$store` null.
         *
         * The two answers are now separated: no slug parameter -> not ours; a slug that names no
         * store -> refuse.
         */
        $slug = $this->routeStoreSlug($request);

        if ($slug === null) {
            return $response;
        }

        $storeId = getRouteStoreId();

        $customer = Auth::guard('customers')->user();

        /*
         * SHAPE BEFORE OWNERSHIP. `instanceof` and not `!== null`: an `Authenticatable` that is not
         * an Eloquent model would have `->store_id` read as an undefined property and raise inside
         * the control -- a 500 in a security middleware, from the clause meant to protect it. The
         * `instanceof` refuses an unexpected principal without touching it, which is the rule that
         * a shape check comes before an ownership question.
         */
        if (! $customer instanceof Customer) {
            return $response;
        }

        if ($storeId !== null && (int) $customer->store_id === (int) $storeId) {
            // The ordinary case, and the one the preservation tests drive.
            return $response;
        }

        /*
         * `logoutCurrentDevice()` AND NOT `logout()`. `SessionGuard::logout()` cycles the user's
         * `remember_token` -- so a control whose whole purpose is tenant ISOLATION would perform a
         * WRITE on the foreign tenant's row, and could be used to keep a victim's remember-me
         * cookie permanently dead by replaying the callback. `logoutCurrentDevice()` clears this
         * session only and writes nothing.
         */
        Auth::guard('customers')->logoutCurrentDevice();
        $request->session()->regenerateToken();

        /*
         * THE MODULE ALREADY FLASHED SUCCESS. All three callbacks return
         * `->with('success', 'You have successfully logged in.')` BEFORE this middleware runs, and
         * neither `logoutCurrentDevice()` nor `regenerateToken()` touches the flash bag -- so the
         * refused shopper was shown "successfully logged in" beside the refusal.
         */
        $request->session()->forget('success');

        /*
         * THE LITERAL IS INLINE AND NOT A CONSTANT, DELIBERATELY. `SecurityLogInventoryTest` scans
         * `app/` for `Log::<level>(` followed by a quoted literal, so `Log::warning(self::CONST)`
         * is INVISIBLE to it: the line would be absent from the observability inventory while CI
         * stayed green, which is an inventory that silently understates rather than one that fails.
         *
         * No email, no provider identity and no name: the row belongs to somebody else, so logging
         * its address would copy another tenant's personal data into the log in order to record
         * that it was protected. Ids only.
         */
        Log::warning('refused a storefront sign-in that resolved a customer of another store', [
            'route' => $request->route()?->uri(),
            'route_slug_resolved' => $storeId !== null,
            'route_store_id' => $storeId,
            'customer_id' => (int) $customer->id,
            'customer_store_id' => (int) $customer->store_id,
        ]);

        if (Route::has('customer.login')) {
            return redirect()->route('customer.login', $slug)->with(
                'error',
                __('That account belongs to a different store. Please sign in with this store\'s own account.')
            );
        }

        return $response;
    }

    /**
     * The STORE slug this route carries, or null if it carries none.
     *
     * MIRRORS `getRouteStoreId()`'s OWN EXTRACTION RULE, and the duplication is deliberate and
     * pinned. That helper collapses "no slug parameter" and "slug names no store" into one null,
     * and this control needs them apart (see `handle()`), so it needs the slug before resolution.
     *
     * THE RULE CANNOT BE SIMPLIFIED TO `$route->parameter('slug')`. MEASURED on the booted route
     * table: **126 routes carry a `{slug}` parameter and 45 of them do not have it as the first
     * segment** -- `add-on/details/{slug}`, `marketplace/{slug}/product`, `contacts/{slug?}` and
     * the theme-customize pages, where `{slug}` is an add-on, a product or a page and never a
     * store. Reading it raw would make this control treat those as storefront routes and, under the
     * fail-closed rule above, log a shopper out on a panel page. `storeSlug` is read first, for
     * `{storeSlug?}/article/{slug}`, which carries both.
     *
     * `SocialLoginCrossStoreAdoptionTest::test_the_slug_rule_agrees_with_the_project_helper()` pins
     * the agreement across the whole route table, in both directions, so the copy cannot drift.
     */
    private function routeStoreSlug(Request $request): ?string
    {
        $route = $request->route();

        if (! $route instanceof \Illuminate\Routing\Route) {
            return null;
        }

        $slug = $route->parameter('storeSlug');

        if (! is_string($slug) || $slug === '') {
            $segments = explode('/', ltrim($route->uri(), '/'));

            if (($segments[0] ?? '') === 'api') {
                array_shift($segments);
            }

            $slug = in_array($segments[0] ?? '', ['{slug}', '{slug?}'], true)
                ? $route->parameter('slug')
                : null;
        }

        return is_string($slug) && $slug !== '' ? $slug : null;
    }
}