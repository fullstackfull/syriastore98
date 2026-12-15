<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `CUST-005` — SAVING A FAVOURITE WITHOUT JAVASCRIPT, AND WITHOUT A SECOND WISHLIST WRITER.
 * =================================================================================================
 *
 * «التقييمات الموثقة والأسئلة والمفضلة» — *verified reviews, questions and favourites*, bullet 5 of
 * section `03-B`. MEASURED before anything was built here, because three rows in this push had
 * understated delivery and one had overstated it:
 *
 *   * the only control that adds a favourite is a bare `<button class="wishbtn-globaly">` on a
 *     product CARD, read by `public/assets/js/front-theme.js` and posted as JSON. With scripting
 *     off it does nothing at all;
 *   * the product DETAIL page — the one page every product has — carries no favourite control of
 *     any kind. Measured: zero occurrences of `wish` in `front_end/pages/product-detail.blade.php`
 *     and in the three hook stacks it renders;
 *   * `front_end/pages/wishlist.blade.php` renders an EMPTY `div.wishlist-table-section`; the
 *     table is injected by a second AJAX call. With scripting off a shopper's own favourites page
 *     shows no products and not even the "no records found" row the fragment has.
 *
 * So the gap was not the data — `wishlists` and its handlers are present and tenant-predicated —
 * it was that every one of the three shopper actions needed JavaScript.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE WRITER. THIS CLASS CONTAINS NO WISHLIST LOGIC.
 * -------------------------------------------------------------------------------------------------
 *
 * It forwards the request to `WishlistController::product_wishlist()` — the storefront's one
 * favourite writer — and converts that handler's JSON envelope into a flash message and a redirect
 * back. The same shape as `ComplementBasketController::add()`, for the same reason: the writer
 * already holds every predicate and a copy would be a second place to get them wrong.
 *
 * WHAT IS DELIBERATELY NOT RE-IMPLEMENTED HERE, each of which that writer earned the hard way:
 *
 *   * the principal. It MERGES `customer_id` from `auth('customers')` over anything posted, so a
 *     body field naming another shopper cannot win — the pattern `CLAUDE.md` records as the single
 *     most productive source of defects in this codebase;
 *   * the customer-belongs-to-this-store comparison (P2.5-PKG-G): a store-A shopper posting to
 *     store B's slug used to write a `wishlists` row and an `ActivityLog` row into store B;
 *   * the explicit `products.store_id` predicate. `Product` carries `StoreScope` but is absent
 *     from `config/tenancy.php`'s `scoped_models`, so NO predicate is added for any principal —
 *     the fact behind the S19 stock drain;
 *   * the already-a-favourite branch, the activity log and the badge count.
 *
 * Resolved out of the container and called, not `redirect()->action()` and not an internal
 * sub-request: both of those re-enter the router and would re-run the middleware stack, and a
 * sub-request would lose the session the flash has to land in.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ENVELOPE, AND WHY THE STATUS IS NOT THE ONLY THING READ
 * -------------------------------------------------------------------------------------------------
 *
 * `product_wishlist()` answers a `JsonResponse` whose body is `{status: bool, message: string,
 * data: …}`, with the HTTP status carrying information too: **401** for a shopper who is not signed
 * in or belongs to another store, **404** for a store or product that is not this store's, **409**
 * for a product already saved, **422** from the validator. The sentence a shopper needs is
 * `message` in every one of those branches, so this method reads the body rather than the code, and
 * flashes the writer's own words verbatim. A bare "something went wrong" would throw away four
 * distinct refusals that the writer is careful to distinguish.
 */
class FavouriteController extends Controller
{
    /**
     * Save or unsave a product, and come back to the page the shopper was on.
     *
     * `$storeSlug` is a METHOD ARGUMENT and not `$request->storeSlug`: `Request::__get` reads
     * `all()` BEFORE route parameters, so a body field of the same name would win and the store
     * would be caller-supplied. `getStore()` is not called here at all — the writer does it, and
     * resolving the store twice would be two answers to one question.
     */
    public function toggle(Request $request, $storeSlug = null): RedirectResponse
    {
        $slug = is_string($storeSlug) ? $storeSlug : '';

        $outcome = app(WishlistController::class)->product_wishlist($request, $slug);

        /*
         * The writer answers a JsonResponse in every branch. A refactor that returned something
         * else would otherwise land here as a silent "nothing happened", so the shape is tested
         * rather than assumed.
         */
        if (! $outcome instanceof JsonResponse) {
            return redirect()->back()->with('error', __('Something went wrong'));
        }

        $body = $outcome->getData(true);
        $sentence = is_array($body) ? ($body['message'] ?? '') : '';
        $sentence = is_string($sentence) && trim($sentence) !== ''
            ? $sentence
            : __('Something went wrong');

        return ($body['status'] ?? false) === true
            ? redirect()->back()->with('success', $sentence)
            : redirect()->back()->with('error', $sentence);
    }
}
