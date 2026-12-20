<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `CUST-005` — LEAVING A REVIEW WITHOUT JAVASCRIPT, AND WITHOUT A SECOND REVIEW WRITER.
 * =================================================================================================
 *
 * «التقييمات الموثقة والأسئلة والمفضلة» — *verified reviews, questions and favourites*, bullet 5 of
 * section `03-B`. The favourites half of that bullet shipped with its own no-script door
 * (`FavouriteController`); this is the reviews half, and it was MEASURED before it was built:
 *
 *   * the product page's review LIST already renders server-side
 *     (`front_end/common/product/reviews.blade.php`, fed by `HomeController::product_detail()`), so
 *     a shopper with scripting off can READ reviews;
 *   * but the only writer, `Api\ApiController::add_review()`, is reachable only at
 *     `POST {slug}/add-review`, which carries `custom.auth` — a middleware that refuses any request
 *     with no bearer token BEFORE the handler runs. A cookie-session browser form has no bearer, so
 *     with scripting off there was no way to SUBMIT a review at all.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE WRITER. THIS CLASS CONTAINS NO REVIEW LOGIC.
 * -------------------------------------------------------------------------------------------------
 *
 * It forwards the request to `Api\ApiController::add_review()` — the storefront's one review writer —
 * and converts that handler's JSON envelope into a flash message and a redirect back. The same
 * shape as `FavouriteController::toggle()` and `ComplementBasketController::add()`, for the same
 * reason: the writer already holds every predicate and a copy would be a second place to get them
 * wrong.
 *
 * WHAT IS DELIBERATELY NOT RE-IMPLEMENTED HERE, each of which that writer earned:
 *
 *   * the principal. `add_review()` resolves it through `resolveStoreCustomer()` from
 *     `auth('customers')` and refuses a request with no shopper (HTTP 401) — a body field naming
 *     another shopper cannot win, the pattern `CLAUDE.md` records as the single most productive
 *     source of defects here;
 *   * the customer-belongs-to-this-store comparison (`resolveStoreCustomer()` again);
 *   * the explicit `products.store_id` predicate. `Product` carries `StoreScope` but is absent from
 *     `config/tenancy.php`'s `scoped_models`, so NO predicate is added for any principal — the fact
 *     behind the S19 stock drain;
 *   * the `category_id` and `status` fields, which the writer accepts but no longer trusts: it
 *     derives the category from the product and forces `status = 1`, matching `product_rating()`;
 *   * the `ReviewEligibility` gate (owner question `J19`), per-store and off by default.
 *
 * Resolved out of the container and called, not `redirect()->action()` and not an internal
 * sub-request: both re-enter the router and would re-run the middleware stack — including the
 * `custom.auth` that makes `{slug}/add-review` unreachable from a browser — and a sub-request would
 * lose the session the flash has to land in.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ENVELOPE, AND WHY THE STATUS FIELD IS READ RATHER THAN THE HTTP CODE
 * -------------------------------------------------------------------------------------------------
 *
 * `add_review()` answers an `ApiResponser` envelope — `{status: 1|0, message: string, data: …}` —
 * where `success()` sets `status => 1` and `error()` sets `status => 0`, and the sentence a shopper
 * needs is `message` in every branch (store not found, validator, unauthenticated, foreign product,
 * eligibility). This door reads `status` and flashes `message` verbatim, so a shopper is told
 * exactly what the writer decided rather than a generic "something went wrong".
 */
class ProductReviewController extends Controller
{
    /**
     * Submit a review, and come back to the product page the shopper was on.
     *
     * `$storeSlug` is a METHOD ARGUMENT and not `$request->storeSlug`: `Request::__get` reads
     * `all()` BEFORE route parameters, so a body field of the same name would win and the store
     * would be caller-supplied. `getStore()` is not called here at all — the writer does it.
     */
    public function submit(Request $request, $storeSlug = null): RedirectResponse
    {
        $slug = is_string($storeSlug) ? $storeSlug : '';

        $outcome = app(ApiController::class)->add_review($request, $slug);

        /*
         * The writer answers a JsonResponse in every branch. A refactor returning something else
         * would otherwise land here as a silent "nothing happened", so the shape is checked.
         */
        if (! $outcome instanceof JsonResponse) {
            return redirect()->back()->with('error', __('Something went wrong'));
        }

        $body = $outcome->getData(true);
        $sentence = is_array($body) ? ($body['message'] ?? '') : '';
        $sentence = is_string($sentence) && trim($sentence) !== ''
            ? $sentence
            : __('Something went wrong');

        return (int) (is_array($body) ? ($body['status'] ?? 0) : 0) === 1
            ? redirect()->back()->with('success', $sentence)
            : redirect()->back()->with('error', $sentence);
    }
}
