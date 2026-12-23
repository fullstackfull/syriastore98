<?php

namespace App\Http\Middleware;

use App\Models\Store;
use App\Support\Localization\SafeLocale;
use App\Traits\ApiResponser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the store the current api/v1 customer-API request is addressed to,
 * from the route's {slug} — NEVER from request input.
 *
 * Phase 07 (App Builder / منشئ تطبيقات المتجر), Amendment 04 — customer-commerce API.
 *
 * The generated White-Label customer app is per-merchant: its base URL embeds
 * the store slug (the merchant-specific app configuration from Track A), so the
 * store always arrives as a route segment, exactly as the WorkDo storefront API
 * resolves it with getStore($slug). This is the SAME source getStore() and
 * getRouteStoreId() use.
 *
 * CLAUDE.md §1 (Tenancy): null_tenant => 'open', so the global scope adds no
 * predicate when no tenant resolves, and Product/Category/Order are not scoped
 * at all — therefore the store resolved here is a VALUE handlers must apply as
 * an explicit predicate, never a substitute for one. It is stashed on the
 * request attributes under `v1_store` for the base controller to read.
 *
 * An unknown slug fails closed with a 200 {status:0, data.code:'store_not_found'}
 * envelope (ApiResponser semantics — never a 401, which the shipped Flutter app
 * treats as a forced logout).
 */
class V1StoreContext
{
    use ApiResponser;

    public const ATTRIBUTE = 'v1_store';

    public function handle(Request $request, Closure $next): Response
    {
        $slug = (string) $request->route('slug');

        $store = $slug !== '' ? Store::where('slug', $slug)->first() : null;

        if (! $store) {
            return $this->error(
                ['code' => 'store_not_found'],
                __('Store not found.'),
                200
            );
        }

        $request->attributes->set(self::ATTRIBUTE, $store);

        // The app shows these answers to the shopper as they are, so they come in the language it
        // is running in; a client that names neither language gets the store's own.
        $asked = strtolower(substr((string) $request->header('Accept-Language'), 0, 2));
        App::setLocale(in_array($asked, ['ar', 'en'], true)
            ? $asked
            : SafeLocale::orFallback($store->default_language));

        return $next($request);
    }
}
