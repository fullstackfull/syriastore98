<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * OWNER DIRECTIVE `PRD-005` CLAUSE (iii) — ADDING A SUGGESTION FROM THE BASKET, WITHOUT JAVASCRIPT
 * AND WITHOUT A SECOND BASKET WRITER.
 * =================================================================================================
 *
 * The directive: *"adding one is an ordinary add-to-cart, not a new basket concept — reuse what you
 * have just built rather than inventing a second grouping mechanism."* So this class contains no
 * basket logic at all. It **forwards the request to `CartController::product_cartlist()`** — the
 * shop's one add-to-basket writer — and converts that handler's JSON envelope into a flash message
 * and a redirect back.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A DOOR EXISTS AT ALL, GIVEN THAT THE WRITER ALREADY HAS ONE
 * -------------------------------------------------------------------------------------------------
 *
 * `POST {slug}/product_cart` answers a JSON envelope for `front-theme.js`'s own button. A plain
 * HTML form pointed at it would therefore land a shopper on a page of JSON — so the storefront's
 * only add-to-basket path is one that needs JavaScript. The bundle selector delivered earlier in
 * this lane works with none, and the two surfaces have to behave the same way, so the suggestion
 * rail posts a real form here and this method translates the answer.
 *
 * WHAT IT DELIBERATELY DOES NOT RE-IMPLEMENT, because the writer already holds every one of them
 * and a copy would be a second place to get them wrong:
 *
 *   * the quantity parser — `product_cartlist()` refuses `0`, `-1`, `2.5` and `'abc'` with its own
 *     sentence, which was a real defect (a non-integer reached `carts.qty`);
 *   * `P4-F003` — a shopper signed in at store B may not fill a basket in store A;
 *   * the product lookup's explicit `products.store_id` predicate (`Product` is outside
 *     `scoped_models`, so no scope adds one — the S19 stock drain);
 *   * every stock and variant refusal, including `INV-006`'s explicit backorder permission;
 *   * the guest basket cookie, which that handler queues itself. The queued cookie rides out on
 *     THIS method's redirect, because `AddQueuedCookiesToResponse` runs on the outbound response
 *     whatever handler built it.
 *
 * -------------------------------------------------------------------------------------------------
 * CALLING A CONTROLLER FROM A CONTROLLER — the one thing worth defending
 * -------------------------------------------------------------------------------------------------
 *
 * It is not `redirect()->action()` and not an internal `Request::create()` sub-request: both of
 * those re-enter the router and would re-run the middleware stack, and a sub-request would also
 * lose the session the flash has to land in. This resolves the controller out of the container and
 * calls the method, so there is ONE execution of ONE writer and the refusal sentences the shopper
 * sees are that writer's own, verbatim.
 *
 * The method is declared to take `(Request $request, $slug)`, so the request object is forwarded
 * unchanged: whatever the rail's form posted (`product_id`, `qty`, `variant_id`) is what the writer
 * reads, and nothing is re-keyed on the way. `$storeSlug` comes from THIS route's own segment, so
 * the store the writer resolves is the store whose page the form was rendered on.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ENVELOPE, AND WHY `status` IS NOT THE ONLY THING READ
 * -------------------------------------------------------------------------------------------------
 *
 * `Utility::success()` and `Utility::error()` both return an ARRAY (not a response), shaped
 * `['status' => 1|0, 'message' => …, 'data' => ['message' => …]]`. The sentence a shopper needs is
 * the one inside `data`, because `message` at the top level is the literal string `successfull` or
 * `fail`. Reading the wrong one would print the word "fail" to a shopper — which is exactly the
 * class of answer `ApiResponser::error()` is recorded for in `CLAUDE.md`.
 */
class ComplementBasketController extends Controller
{
    /**
     * Add a suggested product to the basket and come back to the page the shopper was on.
     *
     * `$storeSlug` is a METHOD ARGUMENT and not `$request->storeSlug`: `Request::__get` reads
     * `all()` BEFORE route parameters, so a body field of the same name would win and the store
     * would be caller-supplied. `getStore()` is not called here at all — the writer does it, and
     * resolving the store twice would be two answers to one question.
     */
    public function add(Request $request, $storeSlug = null): RedirectResponse
    {
        $slug = is_string($storeSlug) ? $storeSlug : '';

        $outcome = app(CartController::class)->product_cartlist($request, $slug);

        /*
         * The writer returns an array in every branch. A future refactor that made it return a
         * response object would otherwise land here as a silent "nothing happened", so the shape
         * is tested rather than assumed: anything else is reported as the generic failure, which
         * is still a sentence and still leaves the basket as the writer left it.
         */
        if (! is_array($outcome)) {
            return redirect()->back()->with('error', __('Something went wrong'));
        }

        $sentence = $outcome['data']['message'] ?? '';
        $sentence = is_string($sentence) && trim($sentence) !== ''
            ? $sentence
            : __('Something went wrong');

        return (int) ($outcome['status'] ?? 0) === 1
            ? redirect()->back()->with('success', $sentence)
            : redirect()->back()->with('error', $sentence);
    }
}
