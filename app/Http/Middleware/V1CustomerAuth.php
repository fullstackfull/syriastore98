<?php

namespace App\Http\Middleware;

use App\Support\Api\StorefrontCustomerResolver;
use App\Traits\ApiResponser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires an authenticated customer who belongs to the resolved store, for
 * customer-scoped api/v1 endpoints.
 *
 * Phase 07 (App Builder / منشئ تطبيقات المتجر), Amendment 04 — customer-commerce API.
 *
 * MUST run AFTER `custom.auth` (which 401s a missing/invalid/suspended token and
 * logs a valid token's owner into its guard) and AFTER `v1.store` (which stashes
 * the store). CLAUDE.md §1 (Authentication): `custom.auth` is authN, not authZ —
 * a merchant (User) or driver (DeliveryBoy) token passes it while
 * auth('customers') stays null. So this middleware is the authZ control: it uses
 * the shared StorefrontCustomerResolver, which returns the customer ONLY when the
 * principal is a Customer of this store. A merchant/driver token, or a customer
 * of another store, is refused.
 *
 * The refusal is a 200 {status:0, data.code:'forbidden'} — NOT a 401. A genuinely
 * unauthenticated request was already turned away by custom.auth with the 401 the
 * Flutter app expects; a *wrong-principal* request is a distinct case and must not
 * trigger the app's forced-logout-on-401 for a token that is itself valid. The
 * authenticated customer is stashed under `v1_customer` for handlers to read, so
 * they never re-derive identity from request input.
 */
class V1CustomerAuth
{
    use ApiResponser;

    public const ATTRIBUTE = 'v1_customer';

    public function handle(Request $request, Closure $next): Response
    {
        $store = $request->attributes->get(V1StoreContext::ATTRIBUTE);

        $customer = StorefrontCustomerResolver::resolve($store);

        if (! $customer) {
            return $this->error(
                ['code' => 'forbidden'],
                __('You are not authorized to perform this action.'),
                200
            );
        }

        $request->attributes->set(self::ATTRIBUTE, $customer);

        return $next($request);
    }
}
