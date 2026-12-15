<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Iam\OperatorCapabilities;
use App\Support\Iam\OperatorCapabilityMap;
use App\Support\Iam\OperatorDelegations;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `IAM-001` — THE DOOR THAT MAKES A DELEGATION MEAN SOMETHING.
 *
 * Recovered decision text (plan section **06-G**, the IAM table, row 1):
 * *«صلاحيات دقيقة لموظفي Super Admin.»* — fine-grained permissions for Super Admin **staff**.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * INERT ON A STOCK INSTALL, AND THAT IS THE DESIGN RATHER THAN A CAVEAT
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * This middleware returns `$next($request)` unless the principal is a `User`, IS a platform
 * operator, AND holds a row in `operator_capability_grants`. `PermissionTableSeeder::run()` creates
 * exactly one `super admin` and no path in the application writes that type, so on a stock install
 * the table is empty, `OperatorDelegations::for()` answers `null` for everybody, and **nothing in
 * the product changes**. Every merchant, shopper, driver and the platform's own operator take the
 * first three returns below. A premise case asserts it both ways.
 *
 * That is also why re-gating 68 routes was safe here where
 * `docs/development/phase-6/PHASE-06-IAM-FAMILY.md` §3 judged it unsafe: the scoped operator is a
 * NEW kind of principal that does not exist until somebody creates one, so no existing principal's
 * answer can change. §3's three reasons were (1) the blast radius, (2) no second operator account
 * to grant anything to, (3) which subsets exist is a policy question. (1) is answered by making the
 * new behaviour reachable only by the new principal; (2) is answered by the provisioning screen
 * this family adds, which is what `IAM-003` §5.2 was waiting on; (3) is answered in
 * `OperatorCapabilities`' header — the subsets are read off the operator surface the repository
 * already has, rather than invented.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * A SEPARATE MIDDLEWARE AND NOT A SECOND CLAUSE IN `PlatformOperatorOnly`
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Three reasons, two of them measured elsewhere in this repository:
 *
 *  1. `CLAUDE.md`: reversing the operator-first ordering inside an authorization check is **a
 *     lockout, not a tightening** — `FinancePermission` did it once already for six unseeded
 *     finance names. `PlatformOperatorOnly` stays byte-identical, so its clause order, its
 *     `instanceof User` short-circuit and the 63-route blast radius its own ratchet measures are
 *     all untouched by this change.
 *  2. The surface is BIGGER than that middleware's. `IAM-003` §4.1a measured the shape:
 *     `PlanController@destroy` is a dangerous operator door in the ordinary `auth` group with its
 *     gate in the handler, and *"a surface census cannot see it"*. A group middleware reaches it;
 *     a clause inside `PlatformOperatorOnly` cannot.
 *  3. The skill's §5 rule for a host-side guard: append to the `web` group, never re-declare a
 *     route. Module route files load from `app->booted()` and `RouteCollection` keys on
 *     method+domain+uri, so a module's declaration would win the slot and the middleware would
 *     silently disappear. The group registration also survives `route:cache`.
 *
 * Registered on **`web` and `api`**, because `StoreFinanceController::addBalanceApi()` and
 * `::deductBalanceApi()` — which `IAM-003`'s census found in no dangerous list — are `api/admin`
 * routes the shipped Flutter app reaches, and `CustomAuth` logs a `User`'s Sanctum token into the
 * `web` guard. `DisabledModuleRouteGuard` is registered on both groups for the same reason.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * 403, NEVER 401, AND A FLASH THAT NAMES THE CAPABILITY
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `PlatformOperatorOnly`'s own reason, verbatim: the shipped Flutter app maps any 401 to a forced
 * logout that clears stored preferences, and 403 to a plain "not allowed". So a refusal here is 403
 * for a JSON caller.
 *
 * For a browser the refusal is a redirect with a flash that **names the missing capability**, not a
 * bare `abort(403)`. Two reasons. For the member: a staff member who is simply not allowed on a
 * screen should be told which permission they lack, so they can ask for it, rather than shown a
 * server error page. For a test: `CLAUDE.md` requires a refusal assertion to be keyed on the
 * REASON, because *"a gateless handler's own 'not found' branch is also a 302"* and a flash that
 * says only "denied" cannot distinguish this gate from `PlanModuleCheck` — whose own refusal
 * translates to the same 18 bytes as the ownership guards', measured 2026-12-02. The capability
 * name in the message is the discriminator no other refusal in the application emits.
 *
 * NOTHING HERE IS A `Log::` LINE, checked rather than assumed, so the four `file:line` inventories
 * `CLAUDE.md` §6b names are untouched: this file writes no `Log::` call at all. A refusal is
 * ALSO not audited, deliberately — a refusal is a non-event, and writing a row per refused request
 * would let an unauthenticated flood fill `audit_logs`, which is the write-rate reasoning
 * `OperatorSessionAudit` records for the failed-sign-in row.
 */
class OperatorCapabilityGate
{
    public function handle(Request $request, Closure $next): Response
    {
        /*
         * `Auth::guard('web')` EXPLICITLY and never `auth()->user()`, for `SupportAccessOperator-
         * Controller`'s measured reason: `CustomAuth` can leave the DEFAULT guard set to
         * `customers` or `deliveryboy`, and reading the wrong guard makes the decision about a
         * null instead of about the right person. A scoped operator's own Sanctum token is logged
         * into `web` by that middleware, so this is also where an API caller is found.
         */
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $next($request);
        }

        if (! UserPolicy::isOperator($principal)) {
            return $next($request);
        }

        $delegation = OperatorDelegations::for($principal);

        /* A FULL operator. Every capability, implicitly — the clause that stops this control from
           locking the platform out of itself, which is `IAM-001`'s own stated requirement. */
        if ($delegation === null) {
            return $next($request);
        }

        $required = OperatorCapabilityMap::capabilityFor($request->route());

        /* Outside all three declared sets: this family has nothing to say and the handler's own
           authorization applies, unchanged. `OperatorCapabilityMap`'s header states what that
           leaves unconfined rather than implying it is nothing. */
        if ($required === null || $required === OperatorCapabilityMap::SHARED) {
            return $next($request);
        }

        if ($required !== OperatorCapabilityMap::DENY && $delegation->permits($required)) {
            return $next($request);
        }

        return $this->refuse($request, $required);
    }

    /**
     * The refusal, keyed on the missing capability.
     *
     * `DENY` — an operator-surface route the map does not name — is refused with a sentence that
     * says the screen is not part of this member's delegation rather than naming a capability that
     * does not exist. The census makes that state a red test, so it should never be reachable; the
     * branch exists because default-deny means the unreachable case must still refuse rather than
     * crash on a missing translation key.
     */
    private function refuse(Request $request, string $required): Response
    {
        $message = $required === OperatorCapabilityMap::DENY
            ? __('This screen is not part of your delegated platform access.')
            : __('Your delegated platform access does not include :capability.', [
                'capability' => __(OperatorCapabilities::labelKey($required)),
            ]);

        if ($request->expectsJson()) {
            return response()->json([
                'status' => false,
                'message' => $message,
            ], 403);
        }

        return redirect()->route('dashboard')->with('error', $message);
    }
}
