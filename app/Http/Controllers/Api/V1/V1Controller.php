<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\V1CustomerAuth;
use App\Http\Middleware\V1StoreContext;
use App\Models\Customer;
use App\Models\Store;
use App\Traits\ApiResponser;
use Illuminate\Http\Request;

/**
 * Base controller for the api/v1 customer-commerce API.
 *
 * Phase 07 (App Builder / منشئ تطبيقات المتجر), Amendment 04.
 *
 * This is a thin, versioned, contract-tested FACADE over Store Syria's existing
 * commerce engines — it introduces no new financial semantics and no competing
 * engine (Amendment 04 §5). Every handler:
 *   - takes the store from store() (resolved from the route slug by v1.store),
 *     never from request input;
 *   - takes the authenticated shopper from customer() (resolved from the
 *     principal by v1.customer on protected routes), never from request input;
 *   - applies the store id as an EXPLICIT predicate, because Product/Category/
 *     Order are unscoped and null_tenant is 'open' (CLAUDE.md §1);
 *   - answers in the ApiResponser envelope {status,message,data} the Flutter
 *     app already parses (200 with status 0 on refusal; never a new 401).
 */
abstract class V1Controller extends Controller
{
    use ApiResponser;

    /** The store the request is addressed to (guaranteed non-null behind v1.store). */
    protected function store(Request $request): Store
    {
        return $request->attributes->get(V1StoreContext::ATTRIBUTE);
    }

    /** The authenticated shopper (guaranteed non-null behind v1.customer). */
    protected function customer(Request $request): Customer
    {
        return $request->attributes->get(V1CustomerAuth::ATTRIBUTE);
    }
}
