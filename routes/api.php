<?php

use App\Http\Controllers\Api\ApiController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\CodCollectionRecordingController;
use App\Http\Controllers\Api\CodCourierConfirmationController;
use App\Http\Controllers\CouponController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use App\Http\Controllers\Api\DeliverySyriaOrderController;
use App\Http\Controllers\DeliveryBoyNotificationController;
use App\Http\Controllers\Api\DeliveryBoyApiController;
use App\Http\Controllers\MerchantNotificationController;

use App\Http\Controllers\DeliverySyriaStatusController;
/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

// Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
//     return $request->user();
// });

/*
|--------------------------------------------------------------------------
| F241 — the Paytm provider callback. GATED, and registered FIRST on purpose.
|--------------------------------------------------------------------------
|
| WHY IT IS IN THIS FILE AND NOT `web.php`. `routes/api.php` is outside the `web` group: no
| session, no cookie, no CSRF token. That is the whole architecture (§2.2) — the callback
| authenticates by PROVIDER EVIDENCE, so it needs no session, and therefore needs no CSRF
| exemption. `plan-paytm-payment` keeps `auth`, `verified`, `xss` and its CSRF check exactly as
| they are; the owner's instruction not to weaken CSRF on existing session routes is honoured by
| not touching them at all.
|
| WHY IT IS REGISTERED AT THE TOP. CLAUDE.md: "Later route declarations REPLACE earlier ones for
| the same method+URI, silently dropping the earlier middleware." This file also declares
| `Route::post('{slug}/', …)` and a long list of `{slug}/…` patterns. A two-segment literal path
| cannot collide with a one-segment `{slug}/`, and `payment-callback` is not a store slug — but
| the ordering is made explicit rather than relied upon, and `route:list` is checked after any
| change here.
|
| WHY IT IS GATED OFF. The owner's condition is that no callback is exposed until authenticity,
| intent binding, replay resistance and concurrency are proven. Three of the four are proven in
| this repository; the live-provider half of authenticity cannot be — there are no Paytm
| credentials in this container and no route to `securegw.paytm.in`. So the route does not exist
| at all until `PAYTM_CALLBACK_ENABLED` is set to an unambiguous yes. See `config/payments.php`.
|
| NO `throttle` IS APPLIED, deliberately: the `api` group already carries one, and a provider
| retrying a delivery must not be rate-limited into never confirming a captured payment. Every
| call costs one server-to-server status check, which is the cost of knowing.
*/
if (config('payments.paytm_callback_enabled')) {
    Route::post(
        'payment-callback/paytm/plan',
        [\App\Http\Controllers\PaymentCallbackController::class, 'paytmPlan']
    )->name('payment.callback.paytm.plan');
}






Route::post(
    '/delivery-syria/orders/update-status',
    [DeliverySyriaOrderController::class, 'updateStatus']
);

/*
|--------------------------------------------------------------------------
| Phase 07 (Amendment 04) — api/v1 customer-commerce API (additive)
|--------------------------------------------------------------------------
|
| The versioned customer API the White-Label Flutter app (mobile/white-label) consumes.
| It is a thin FACADE over Store Syria's existing commerce engines — no new
| financial semantics, no competing engine (Amendment 04 §5). The store is taken
| from the route slug by `v1.store` (never request input); customer-scoped routes
| additionally carry `custom.auth` (authN) then `v1.customer` (authZ: a customer
| of THIS store — a merchant/driver token or a cross-store customer is refused).
|
| `v1` is a literal first path segment, like `admin`, so these two-plus-segment
| routes cannot collide with the one-segment `{slug}/…` storefront routes below;
| reads use GET, which the POST storefront routes also cannot shadow. Routes for
| later slices (auth, catalogue, cart, checkout, orders) are appended to this
| group as each Stream-A slice lands.
*/
Route::prefix('v1/{slug}')->group(function () {
    // Public bootstrap — a guest must boot the app before signing in. Secret-free.
    Route::get('config', [\App\Http\Controllers\Api\V1\BootstrapController::class, 'config'])
        ->middleware(['v1.store', 'APILog']);

    // Authenticated shopper session probe.
    Route::get('session', [\App\Http\Controllers\Api\V1\BootstrapController::class, 'session'])
        ->middleware(['custom.auth', 'v1.store', 'v1.customer', 'APILog']);

    // --- A2: customer identity ---------------------------------------------
    // register + login are store-scoped (the account is resolved only within the
    // route store); logout ends only the presented shopper's own v1 tokens.
    Route::post('auth/register', [\App\Http\Controllers\Api\V1\CustomerAuthController::class, 'register'])
        ->middleware(['v1.store', 'APILog', 'throttle:auth']);
    Route::post('auth/login', [\App\Http\Controllers\Api\V1\CustomerAuthController::class, 'login'])
        ->middleware(['v1.store', 'APILog', 'throttle:auth']);
    Route::post('auth/logout', [\App\Http\Controllers\Api\V1\CustomerAuthController::class, 'logout'])
        ->middleware(['custom.auth', 'v1.store', 'v1.customer', 'APILog']);

    // Password recovery reuses the existing, already store-scoped + throttled
    // Api\AuthController handlers (single OTP implementation). The route {slug}
    // maps to their $slug parameter.
    Route::post('auth/forgot-password/send-otp', [AuthController::class, 'forgot_password_send_otp'])
        ->middleware(['v1.store', 'APILog', 'throttle:auth']);
    Route::post('auth/forgot-password/verify-otp', [AuthController::class, 'forgot_password_verify_otp'])
        ->middleware(['v1.store', 'APILog', 'throttle:auth']);
    Route::post('auth/forgot-password/reset', [AuthController::class, 'forgot_password_save'])
        ->middleware(['v1.store', 'APILog', 'throttle:auth']);

    // --- A3: profile + delivery addresses (all keyed to the authenticated shopper) ---
    // throttle:120,1 is the abuse limit for authenticated shopper endpoints (the
    // directive asks for rate limiting); it bounds address-creation spam etc.
    Route::middleware(['custom.auth', 'v1.store', 'v1.customer', 'APILog', 'throttle:120,1'])->group(function () {
        Route::get('profile', [\App\Http\Controllers\Api\V1\ProfileController::class, 'show']);
        Route::put('profile', [\App\Http\Controllers\Api\V1\ProfileController::class, 'update']);
        Route::get('addresses', [\App\Http\Controllers\Api\V1\ProfileController::class, 'addresses']);
        Route::post('addresses', [\App\Http\Controllers\Api\V1\ProfileController::class, 'storeAddress']);
        Route::put('addresses/{addressId}', [\App\Http\Controllers\Api\V1\ProfileController::class, 'updateAddress']);
        Route::delete('addresses/{addressId}', [\App\Http\Controllers\Api\V1\ProfileController::class, 'deleteAddress']);
    });

    // --- A4: catalogue reads (public; every query is explicitly store-scoped) ---
    Route::middleware(['v1.store', 'APILog', 'throttle:120,1'])->group(function () {
        Route::get('categories', [\App\Http\Controllers\Api\V1\CatalogueController::class, 'categories']);
        Route::get('products', [\App\Http\Controllers\Api\V1\CatalogueController::class, 'products']);
        Route::get('search', [\App\Http\Controllers\Api\V1\CatalogueController::class, 'search']);
        // GAP-V1-05: product detail by SLUG (literal "by-slug" segment keeps it
        // unambiguous against products/{productId}); same body as show().
        Route::get('products/by-slug/{productSlug}', [\App\Http\Controllers\Api\V1\CatalogueController::class, 'showBySlug']);
        Route::get('products/{productId}', [\App\Http\Controllers\Api\V1\CatalogueController::class, 'show']);
        // Public: approved reviews for a product.
        Route::get('products/{productId}/reviews', [\App\Http\Controllers\Api\V1\WishlistReviewController::class, 'reviews']);

        // GAP-V1-03: address-form geo lookups (global reference tables; public).
        Route::get('geo/countries', [\App\Http\Controllers\Api\V1\GeoController::class, 'countries']);
        Route::get('geo/states', [\App\Http\Controllers\Api\V1\GeoController::class, 'states']);
        Route::get('geo/cities', [\App\Http\Controllers\Api\V1\GeoController::class, 'cities']);
    });

    // --- A5: wishlist + review create (authenticated shopper, own rows only) ---
    Route::middleware(['custom.auth', 'v1.store', 'v1.customer', 'APILog', 'throttle:120,1'])->group(function () {
        Route::get('wishlist', [\App\Http\Controllers\Api\V1\WishlistReviewController::class, 'wishlist']);
        Route::post('wishlist', [\App\Http\Controllers\Api\V1\WishlistReviewController::class, 'add']);
        Route::delete('wishlist/{productId}', [\App\Http\Controllers\Api\V1\WishlistReviewController::class, 'remove']);
        Route::post('products/{productId}/reviews', [\App\Http\Controllers\Api\V1\WishlistReviewController::class, 'addReview']);
    });

    // --- A6: cart (money path — DELEGATES to the existing, hardened cart engine) ---
    // The storefront handlers already enforce: product-in-store, ProductVariant
    // tenancy, qty>=1 (no negative-line charge bypass), server-set price and stock.
    // Reused rather than reimplemented so there is no competing cart engine and no
    // duplicated financial logic (Amendment 04 §5). {slug} maps to their $slug.
    Route::middleware(['custom.auth', 'v1.store', 'v1.customer', 'APILog', 'throttle:120,1'])->group(function () {
        Route::get('cart', [\App\Http\Controllers\Api\V1\CartController::class, 'index']);
        Route::post('cart', [ApiController::class, 'addtocart']);
        Route::post('cart/qty', [ApiController::class, 'cart_qty']);
        Route::post('cart/check', [ApiController::class, 'cart_check']);

        // --- A7: coupons / discounts (existing coupon engine; server-authoritative) ---
        Route::post('cart/apply-coupon', [ApiController::class, 'apply_coupon']);

        // --- A8: shipping methods + payment methods (existing engines) ---
        Route::get('shipping-methods', [ApiController::class, 'delivery_list']);
        Route::post('shipping-charge', [ApiController::class, 'delivery_charge']);
        Route::get('payment-methods', [ApiController::class, 'payment_list']);

        // --- A10: orders (history/detail/returns/cancel). detail and cancel delegate to the storefront
        // doors (resolveViewableOrder / resolveMutableOrder: generic not-found, never 401); a shopper
        // cannot cancel through DashboardController::orderCancel, which knows no customer.
        Route::get('orders', [\App\Http\Controllers\Api\V1\OrderController::class, 'index']);
        Route::get('orders/returns', [ApiController::class, 'return_order_list']);
        Route::post('orders/detail', [\App\Http\Controllers\Api\V1\OrderController::class, 'detail']);
        Route::post('orders/cancel', [\App\Http\Controllers\Api\V1\OrderController::class, 'cancel']);

        // --- A11: loyalty read (existing engine). Returns are orders/returns above.
        // No customer-facing notification/messaging endpoint exists to reuse, so that
        // clause is not wired here ("where approved" — none present).
        Route::get('loyalty', [ApiController::class, 'loyality_program_json']);
        Route::post('loyalty/reward', [ApiController::class, 'loyality_reward']);
    });

    // --- A9: checkout / place order (COD) — the existing order engine, unchanged ---
    // Server-authoritative for totals/stock/eligibility/order state; carries the same
    // LapsedSubscriptionSellingGuard the storefront place-order route carries.
    // `quote` says what the order would cost with an address, a method and a coupon; `checkout` takes
    // the same choices and writes it through `ApiController::place_order()`.
    Route::post('checkout/quote', [\App\Http\Controllers\Api\V1\CheckoutController::class, 'quote'])
        ->middleware(['custom.auth', 'v1.store', 'v1.customer', 'APILog', \App\Http\Middleware\LapsedSubscriptionSellingGuard::class, 'throttle:120,1']);
    Route::post('checkout', [\App\Http\Controllers\Api\V1\CheckoutController::class, 'place'])
        ->middleware(['custom.auth', 'v1.store', 'v1.customer', 'APILog', \App\Http\Middleware\LapsedSubscriptionSellingGuard::class, 'throttle:120,1']);
});







Route::post('{slug}/register', [AuthController::class, 'register'])->middleware(['APILog']); 
Route::post('adminlogin', [DashboardController::class, 'login'])
    ->middleware(['AdminApiLog', 'throttle:auth']);

Route::post('{slug}/forgot-password-send-otp', [AuthController::class, 'forgot_password_send_otp'])->middleware(['APILog', 'throttle:auth']);
Route::post('{slug}/forgot-password-verify-otp', [AuthController::class, 'forgot_password_verify_otp'])->middleware(['APILog', 'throttle:auth']);
Route::post('{slug}/forgot-password-save', [AuthController::class, 'forgot_password_save'])->middleware(['APILog', 'throttle:auth']);
Route::post('{slug}/', [ApiController::class, 'base_url'])->middleware(['APILog']);
Route::post('{slug}/logout', [AuthController::class, 'logout'])->middleware(['custom.auth', 'APILog']);

Route::post('{slug}/landingpage', [ApiController::class, 'landingpage'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/product_banner', [ApiController::class, 'product_banner'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/category', [ApiController::class, 'category'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/category-list', [ApiController::class, 'main_category'])->middleware(['custom.auth','APILog']);    
Route::post('{slug}/search', [ApiController::class, 'search'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/search-guest', [ApiController::class, 'search'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/apply-coupon', [ApiController::class, 'apply_coupon'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/categorys-product', [ApiController::class, 'categorys_product'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/categorys-product-guest', [ApiController::class, 'categorys_product_guest'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/product-detail', [ApiController::class, 'product_detail'])->middleware(['APILog', 'custom.auth']);
Route::post('{slug}/product-detail-guest', [ApiController::class, 'product_detail_guest'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/product-rating', [ApiController::class, 'product_rating'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/random_review', [ApiController::class, 'random_review'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/add-cart', [ApiController::class, 'addtocart'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/cart-qty', [ApiController::class, 'cart_qty'])->middleware(['custom.auth','APILog']);   
Route::post('{slug}/cart-list', [ApiController::class, 'cart_list'])->middleware(['APILog', 'custom.auth']);
Route::post('{slug}/cart-check', [ApiController::class, 'cart_check'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/cart-check-guest', [ApiController::class, 'cart_check_guest'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/wishlist', [ApiController::class, 'wishlist'])->middleware(['APILog', 'custom.auth']);
Route::post('{slug}/wishlist-list', [ApiController::class, 'wishlist_list'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/bestseller', [ApiController::class, 'bestseller'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/bestseller-guest', [ApiController::class, 'bestseller_guest'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/tranding-category', [ApiController::class, 'tranding_category'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/tranding-category-product', [ApiController::class, 'tranding_category_product'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/tranding-category-product-guest', [ApiController::class, 'tranding_category_product_guest'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/home-category', [ApiController::class, 'home_category'])->middleware(['custom.auth','APILog']); // Main category 
Route::post('{slug}/sub-category', [ApiController::class, 'sub_category'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/sub-category-guest', [ApiController::class, 'sub_category_guest'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/featured-products', [ApiController::class, 'featured_products'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/featured-products-guest', [ApiController::class, 'featured_products'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/check-variant-stock', [ApiController::class, 'check_variant_stock'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/delivery-list', [ApiController::class, 'delivery_list'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/shipping', [ApiController::class, 'delivery_list'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/delivery-charge', [ApiController::class, 'delivery_charge'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/payment-list', [ApiController::class, 'payment_list'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/country-list', [ApiController::class, 'country_list'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/state-list', [ApiController::class, 'state_list'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/city-list', [ApiController::class, 'city_list'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/profile-update', [ApiController::class, 'profile_update'])->middleware(['custom.auth', 'APILog']);
Route::post('{slug}/change-password', [ApiController::class, 'change_password'])->middleware(['custom.auth', 'APILog']);
Route::post('{slug}/change-address', [ApiController::class, 'change_address'])->middleware(['custom.auth', 'APILog']);
Route::post('{slug}/user-detail', [ApiController::class, 'user_detail'])->middleware(['custom.auth', 'APILog']);
Route::post('{slug}/add-address', [ApiController::class, 'add_address'])->middleware(['custom.auth', 'APILog']);
Route::post('{slug}/address-list', [ApiController::class, 'address_list'])->middleware(['custom.auth', 'APILog']);
Route::post('{slug}/delete-address', [ApiController::class, 'delete_address'])->middleware(['custom.auth', 'APILog']); 
Route::post('{slug}/update-address', [ApiController::class, 'update_address'])->middleware(['custom.auth', 'APILog']);
Route::post('{slug}/update-user-image', [ApiController::class, 'update_user_image'])->middleware(['custom.auth', 'APILog']);
Route::post('{slug}/confirm-order', [ApiController::class, 'confirm_order'])->middleware(['custom.auth', 'APILog']);
/*
 * SAAS-004. TWO OF THE STOREFRONT API's THREE DOORS THAT OPEN A NEW ORDER -- the third is
 * `order-save`, roughly fifty lines down, which carries the same guard since 2026-12-04. No client
 * in either repository calls the storefront API, but these create orders, so they carry the same
 * guard as the web checkout. The guard reads the store from the ROUTE -- and these spell the
 * parameter `{slug}` where `routes/customer.php` spells it `{storeSlug?}`, which is why
 * `LapsedSubscriptionSellingGuard::resolveStore()` reads both rather than calling `getStore()`.
 *
 * THE GUARD IS LIVE. This comment said *"INERT until `config('saas.grace_period_days')` is set"*
 * until 2026-12-04; the config has shipped a 14-day default since owner decision `J27`
 * (2026-11-30), so day 15 after a lapse refuses here.
 */
Route::post('{slug}/place-order', [ApiController::class, 'place_order'])->middleware(['custom.auth', 'APILog', \App\Http\Middleware\LapsedSubscriptionSellingGuard::class]);
Route::post('{slug}/place-order-guest', [ApiController::class, 'place_order'])->middleware(['custom.auth','APILog', \App\Http\Middleware\LapsedSubscriptionSellingGuard::class]);
Route::post('{slug}/order-list', [ApiController::class, 'order_list'])->middleware([ 'custom.auth','APILog']);
Route::post('{slug}/return-order-list', [ApiController::class, 'return_order_list'])->middleware(['custom.auth', 'APILog']);
Route::post('{slug}/order-detail', [ApiController::class, 'order_detail'])->middleware([ 'custom.auth','APILog']);
Route::post('{slug}/order-status-change', [ApiController::class, 'order_status_change'])->middleware(['custom.auth', 'APILog']);
Route::post('{slug}/product-return', [ApiController::class, 'product_return'])->middleware(['custom.auth', 'APILog']);
Route::post('{slug}/navigation', [ApiController::class, 'navigation'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/tax-guest', [ApiController::class, 'tax_guest'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/extra-url', [ApiController::class, 'extra_url'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/loyality-program-json', [ApiController::class, 'loyality_program_json'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/loyality-reward', [ApiController::class, 'loyality_reward'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/notify_user', [ApiController::class, 'notify_user'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/recent-product', [ApiController::class, 'recent_product'])->middleware(['custom.auth', 'APILog']);
Route::post('{slug}/recent-product-guest', [ApiController::class, 'recent_product'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/releted-product', [ApiController::class, 'releted_product'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/releted-product-guest', [ApiController::class, 'releted_product'])->middleware(['custom.auth','APILog']);

// GAP-268. `Route::post('{slug}/random-product', [ApiController::class, 'random_product'])`
// WAS HERE and is deleted. `Api\ApiController` has no `random_product` (82 methods, measured),
// so every request was an HTTP 500 -- there is no compatible behaviour to preserve and therefore
// no API-compatibility question to escalate. MEASURED before deleting, four ways: the route was
// UNNAMED and referenced nowhere; it is absent from the committed Flutter manifest
// (tests/Support/ApiContract/manifests/flutter-endpoints.json, zero hits), which is what
// .github's check-contract.php gates on -- and that gate only requires every FLUTTER endpoint to
// resolve to a server route, never the reverse, so removing a server route no client names
// cannot redden it; it sits BEFORE the `Route::prefix('admin')->as('admin.')->group(...)` below,
// so it is a storefront route, which no client in either repository calls; and the one way the
// admin app could have
// touched it -- `{slug}` matching the literal `admin`, i.e. POST api/admin/random-product -- is
// not an endpoint the app has. Deleted rather than implemented: a storefront-API handler is the
// `auth('customers')`-fallback family that produced 31 measured defects, and `random_product`'s
// intent is not determinable from its siblings.
//
// THE LINE NUMBERS THIS COMMENT USED TO CARRY ARE GONE ON PURPOSE, 2026-11-26 (SAAS-004).
// It read "line 182, closing at 436". Measured at that commit the real values were **184 and
// 438** -- it was ALREADY TWO STALE and nothing noticed, because no test asserts them. The
// SAAS-004 guard added to the two `place-order` declarations above then moved them a further
// eight -- and then the first two drafts of THIS COMMENT moved them eight and seven more, each
// draft invalidating the number it had just measured. CLAUDE.md records a workstream's own
// citations going stale four times inside one task, "twice by the change that was citing them";
// this paragraph managed it twice by itself in five minutes. SO NO NUMBER IS RECORDED HERE. The
// citation is the declaration below, which a grep finds and which cannot drift.
//
// NOTE FOR THE COORDINATOR: `CLAUDE.md` §1 (Routing) still carries a line RANGE for that group.
// It was already stale before this workstream touched the file, no test asserts it, and any
// insertion above it restales it -- including the correction. The recommendation is to name the
// declaration instead of a range. `CLAUDE.md` is not this workstream's to edit.

Route::post('{slug}/payment-sheet', [ApiController::class, 'payment_sheet'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/user-delete', [ApiController::class, 'user_delete'])->middleware(['custom.auth', 'APILog']);
Route::post('{slug}/subscribe', [ApiController::class, 'subscribe'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/discount-products', [ApiController::class, 'discountProducts'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/add-review', [ApiController::class, 'add_review'])->middleware(['custom.auth','APILog']);
/*
 * SAAS-004. `ordersave()` writes an `Order::SOURCE_STOREFRONT` row from the cart and is never a
 * gateway return (nothing builds this path as a `return_url`), so it is a storefront entry door
 * exactly like `place-order` two dozen lines up, and it carries the same guard. It was the only
 * storefront API order door without one until 2026-12-04, found by inverting
 * `LapsedSubscriptionSellingGuardTest` onto order WRITERS rather than onto a list of three routes.
 */
Route::post('{slug}/order-save', [ApiController::class, 'ordersave'])->middleware(['custom.auth','APILog', \App\Http\Middleware\LapsedSubscriptionSellingGuard::class]);
Route::post('{slug}/order-cancel', [DashboardController::class, 'orderCancel'])->middleware(['custom.auth','APILog']);
Route::post('{slug}/variant-list', [ApiController::class, 'variant_list'])->middleware(['custom.auth','APILog']);

Route::prefix('admin')->as('admin.')->group(function(){
    Route::post('adminlogin', [DashboardController::class, 'login'])->middleware(['AdminApiLog', 'throttle:auth']);
  



  // FIX-1 / admin-auth-coverage-baseline: adminlogout was the last /api/admin/*
  // route with NO route middleware of any kind. It was LOW severity rather than
  // open, because the handler verifies the token itself
  // (Api/DashboardController::logouto:614-651 parses `{id}|{secret}`, loads the
  // personal_access_tokens row and compares with hash_equals before deleting
  // it), which is why the Phase 1A anonymous probe got 401 rather than 200.
  //
  // It is guarded at the route level now so the control is declared where every
  // sibling declares it, instead of depending on one handler continuing to
  // re-implement token verification correctly. `custom.auth` performs exactly
  // the same hash_equals check (App\Http\Middleware\CustomAuth:62-66) and
  // returns the same 401 envelope via ApiResponser, so the wire contract the
  // Flutter app sees on a bad or missing token is unchanged -- still 401, which
  // repo-B lib/network/network.dart:285-287 turns into the forced logout that a
  // logout call wants anyway.
  //
  // AdminApiLog is added for parity with every other admin route; it only logs.
  Route::post('adminlogout', [DashboardController::class, 'logouto'])
      ->middleware(['custom.auth', 'AdminApiLog']);


Route::get('/customer/orders', [DashboardController::class, 'getCustomerOrdersApi'])
    ->middleware(['custom.auth', 'AdminApiLog']);

Route::post('searchCustomerByName', [DashboardController::class, 'searchCustomerByName'])->middleware(['custom.auth', 'AdminApiLog']);

Route::post(
    'store/fcm-token',
    [ApiController::class, 'saveStoreFcmToken']
)->middleware(['custom.auth','AdminApiLog']);


    Route::get('notification', [DashboardController::class, 'noti'])->middleware(['custom.auth','AdminApiLog']);

/*
 * `P02-K12` -- THE MERCHANT'S NOTIFICATION READ STATE, WHICH REACHED NO SERVER AT ALL.
 *
 * The shipped app's `markAsRead` / `markAllAsRead` mutated an in-memory list and a `Prefs` set of
 * "tapped" ids and made NO request, so every reading a merchant did was destroyed by the next
 * refresh, a second device never saw it, and the web bell never moved -- while
 * `store_notifications.is_read` was already on this app's wire, parsed, and written by the web
 * panel. These two routes are where that write goes.
 *
 * **THE PATHS ARE SINGULAR, AND THAT IS LOAD-BEARING RATHER THAN STYLISTIC.** The PLURAL
 * `notifications/mark-as-read` and `notifications/mark-all-as-read` are already declared ABOVE, in
 * this same group, against `DeliveryBoyNotificationController` -- the COURIER app's own read state
 * on a different table, the second of them as a `GET`. CLAUDE.md records that a later declaration
 * of the same method+URI REPLACES the earlier one and silently drops its middleware, so declaring
 * either plural path here would take the courier app's route away with nothing to say so. The
 * merchant's own list route is the singular `notification`, immediately above, so the singular
 * prefix is both free and consistent with the surface it belongs to.
 *
 * The handlers are ADAPTERS over `MerchantNotificationController::markRead` / `::markAllRead`, the
 * reviewed web writers -- see `apiMarkRead()`'s docblock for the four things those two settle and
 * why none of them is restated. `['custom.auth','AdminApiLog']`, the same pair every sibling here
 * carries: the first is the authentication, the second only logs.
 */
Route::post('notification/mark-as-read', [MerchantNotificationController::class, 'apiMarkRead'])
    ->middleware(['custom.auth','AdminApiLog']);
Route::post('notification/mark-all-as-read', [MerchantNotificationController::class, 'apiMarkAllRead'])
    ->middleware(['custom.auth','AdminApiLog']);

Route::post(
    '/orders/update-status',
    [DashboardController::class, 'updateStatus']
)->middleware(['custom.auth', 'AdminApiLog']);

/*
 * ORD-008 -- THE FULFILMENT STAGE WRITE, ADDITIVELY AND BESIDE `update-status` RATHER THAN INSIDE
 * IT. Owner decision 2026-11-30: *"an additive, backward-compatible admin API endpoint for updating
 * picked and packed fulfilment stages"*.
 *
 * A SEPARATE ROUTE AND NOT A NEW FIELD ON `update-status`, because the two write different things:
 * that handler writes `orders.delivered_status` and its switch stamps dates, restocks a
 * cancellation and reverses a wallet entitlement, while this one writes `order_fulfilment_stages`
 * and NEVER touches `orders` at all -- which is the whole compatibility argument
 * (`App\Support\Orders\FulfilmentStage`'s docblock carries it). Adding a `stage` key to the shipped
 * endpoint would have put the two axes behind one request shape the installed app already sends.
 *
 * `custom.auth` and `AdminApiLog`, like every sibling here. The authorization is
 * `OrderPolicy::updateStatus` INSIDE the handler -- see `DashboardController::updateFulfilmentStage`
 * for why it is the same ability as the status door and not a new permission name.
 */
Route::post(
    '/orders/fulfilment-stage',
    [DashboardController::class, 'updateFulfilmentStage']
)->middleware(['custom.auth', 'AdminApiLog']);

/*
 * `INV-008` -- RECORDED SHIPMENTS FOR THE SHIPPED APP: ONE ROUTE THAT CREATES A PARCEL, ONE THAT
 * MOVES ITS STATE.
 *
 * OWNER RULING, 2026-12-05: *"Approve implementing proper recorded shipments with an independent
 * shipment data model ... Complete the intended merchant-facing workflow and Flutter parity where
 * required by the original plan."* The plan requires it here: `MASTER-PRODUCT-PLAN-v1.0-BASE.md`
 * §04-D lists «شحنات جزئية ومستودعات متعددة» and «بيانات تتبع وتكلفة وناقل لكل شحنة عند الحاجة»,
 * and its phase table gives Flutter as «تكامل تدريجي مع قدرات 03-05 عند الحاجة» -- progressive
 * integration AS NEEDED. It is needed for the reason owner ruling `J57` states and `P04-COD-01`
 * cites: the recording surface was a `routes/web.php` door inside the `auth` group, i.e. session
 * only, so a merchant standing in their warehouse with a phone would have been told to record the
 * parcel in an app with nowhere to record it.
 *
 * ADDITIVE, AND BESIDE `update-status` RATHER THAN INSIDE IT -- `ORD-008`'s argument above, in the
 * same words: that handler writes `orders.delivered_status` and its switch stamps dates, restocks a
 * cancellation and reverses a wallet entitlement, while these two write `order_shipments` /
 * `order_shipment_lines` and **never touch `orders` at all**, which is the whole compatibility
 * argument. No existing route, key or value changes; `Inv008ShipmentApiDoorTest` and
 * `Inv008ShipmentsAreAdditiveForOldClientsContractTest` assert both halves.
 *
 * TWO ROUTES AND NOT ONE WITH A MODE FLAG, because recording a parcel and moving a parcel are
 * different writes with different refusal sets: the first is bounded by what the order has left to
 * ship, the second by what state the parcel is in. One endpoint would put both behind a single
 * request shape and a single validator.
 *
 * `custom.auth` and `AdminApiLog`, like every sibling here. The authorization is
 * `OrderPolicy::updateStatus` INSIDE each handler -- the same ability as the status door and
 * `ORD-008`'s stage door, and NOT a new permission name: `Utility::addNewData()` is the seeder, so
 * a permission absent from it is one nobody has and the feature would ship refused for every
 * merchant.
 */
Route::post(
    '/orders/shipment',
    [DashboardController::class, 'recordOrderShipment']
)->middleware(['custom.auth', 'AdminApiLog']);

Route::post(
    '/orders/shipment-state',
    [DashboardController::class, 'updateOrderShipmentState']
)->middleware(['custom.auth', 'AdminApiLog']);

/*
 * `P04-COD-01` -- THE MERCHANT'S CASH-COLLECTION RECORDING, FOR THE SHIPPED APP.
 *
 * OWNER AUTHORISATION, 2026-12-04: *"Development and test preparation of the COD collection-evidence
 * table and surface is authorized. No production execution is authorized."*
 *
 * WHY IT HAD TO BE DECLARED HERE AND NOT ONLY IN `routes/web.php`. Migrating
 * `cod_collection_events` flipped `CodSettlementRule::mechanismIsAvailable()` to true, which turns
 * BOTH payment-status doors from permissive to requiring an authoritative collection event -- the
 * panel's `order_payment_status` AND this family's `orders/update-status`. The recording surface
 * that resolves that refusal was a `routes/web.php` door inside the `auth` group, i.e. session-only,
 * so a merchant in the Flutter app would have been told to record the cash collection in an app with
 * nowhere to record it. Owner ruling `J57` refuses exactly that: *"Complete the approved collection
 * and settlement workflow rather than declaring the functionality complete through a disabled door
 * alone."*
 *
 * `ORD-008` ABOVE IS THE PRECEDENT, for the same reason in the same words: the write half had
 * shipped on the web door only, so the app could see a thing and not change it.
 *
 * A SEPARATE ROUTE AND NOT A NEW FIELD ON `update-status`, following ORD-008's argument: that
 * handler writes `orders` columns and its switch stamps dates, restocks and reverses wallet
 * entitlement, while this one writes `cod_collection_events` and NEVER touches `orders`. Adding a
 * collection payload to the shipped endpoint would put two axes behind one request shape the
 * installed app already sends.
 *
 * `custom.auth` and `AdminApiLog`, like every sibling. **`custom.auth` IS NOT THE GATE**: it admits
 * a `Customer` and a `DeliveryBoy` token while the `web` guard stays null, so the handler requires
 * a `User` principal and asks `OrderPolicy::recordCashCollection` -- the SAME ability the web door
 * uses, not a new permission name, which would be a row no role holds and therefore a permanent 403.
 */
Route::post(
    '/orders/cod-collection',
    [CodCollectionRecordingController::class, 'store']
)->middleware(['custom.auth', 'AdminApiLog']);


    Route::any('base_url', [DashboardController::class, 'base_url'])->middleware(['AdminApiLog']);
    Route::post('currency', [DashboardController::class, 'currency'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('dashboard', [DashboardController::class, 'dashboard'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('categorylist', [DashboardController::class, 'CategoryList'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('productlist', [DashboardController::class, 'ProductList'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('variantlist', [DashboardController::class, 'VariantList'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('orderlist', [DashboardController::class, 'OrderList'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('couponlist', [DashboardController::class, 'CouponList'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('shippinglist', [DashboardController::class, 'ShippingList'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('taxlist', [DashboardController::class, 'TaxList'])->middleware(['custom.auth','AdminApiLog']);

    Route::post('addcategory', [DashboardController::class, 'AddCategory'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('updatecategory', [DashboardController::class, 'UpdateCategory'])->middleware(['custom.auth','AdminApiLog']);
    Route::delete('deletecategory', [DashboardController::class, 'DeleteCategory'])->middleware(['custom.auth','AdminApiLog']);

    Route::post('addcoupon', [DashboardController::class, 'AddCoupon'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('updatecoupon', [DashboardController::class, 'UpdateCoupon'])->middleware(['custom.auth','AdminApiLog']);
    Route::delete('deletecoupon', [DashboardController::class, 'DeleteCoupon'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('generatecode', [DashboardController::class, 'GenerateCode'])->middleware(['custom.auth','AdminApiLog']);

    Route::post('addshipping', [DashboardController::class, 'AddShipping'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('updateshipping', [DashboardController::class, 'UpdateShipping'])->middleware(['custom.auth','AdminApiLog']);
    Route::delete('deleteshipping', [DashboardController::class, 'DeleteShipping'])->middleware(['custom.auth','AdminApiLog']);

    Route::post('addtax', [DashboardController::class, 'AddTax'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('updatetax', [DashboardController::class, 'UpdateTax'])->middleware(['custom.auth','AdminApiLog']);
    Route::delete('deletetax', [DashboardController::class, 'DeleteTax'])->middleware(['custom.auth','AdminApiLog']);
    // TAX-RATES(b) — the tax-METHOD (rate) writers, the WRITE twin of the web TaxMethodController.
    Route::post('addtaxmethod', [DashboardController::class, 'AddTaxMethod'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('updatetaxmethod', [DashboardController::class, 'UpdateTaxMethod'])->middleware(['custom.auth','AdminApiLog']);
    Route::delete('deletetaxmethod', [DashboardController::class, 'DeleteTaxMethod'])->middleware(['custom.auth','AdminApiLog']);
    
    Route::post('addvariant', [DashboardController::class, 'AddVariant'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('updatevariant', [DashboardController::class, 'UpdateVariant'])->middleware(['custom.auth','AdminApiLog']);
    Route::delete('deletevariant', [DashboardController::class, 'DeleteVariant'])->middleware(['custom.auth','AdminApiLog']);

    Route::get('vieworder', [DashboardController::class, 'ViewOrder'])->middleware(['custom.auth','AdminApiLog']);


Route::post('assignOrders', [DashboardController::class, 'assignOrder'])->middleware(['custom.auth','AdminApiLog']);


    Route::get('indexAllPlan', [DashboardController::class, 'indexAllPlan'])->middleware(['custom.auth', 'AdminApiLog']);
    Route::post('updateStoreLanguage', [DashboardController::class, 'updateStoreLanguage'])->middleware(['custom.auth', 'AdminApiLog']);
    Route::get('getAvailableLanguages', [DashboardController::class, 'getAvailableLanguages'])->middleware(['custom.auth', 'AdminApiLog']);


      Route::post(
        '/orders/notes/create',
        [DashboardController::class, 'AddOrderNote']
    )->middleware(['custom.auth','AdminApiLog']);

    Route::delete(
        '/orders/notes/delete',
        [DashboardController::class, 'DeleteOrderNote']
    )->middleware(['custom.auth','AdminApiLog']);

    /*
     * ORD-005 — correct a note's WORDING (text only). The edit twin of the two
     * doors above; the write-vs-read split is the same family, so it carries
     * their middleware. Author-only, both Create+Delete Order Note; see
     * DashboardController::UpdateOrderNote.
     */
    Route::post(
        '/orders/notes/update',
        [DashboardController::class, 'UpdateOrderNote']
    )->middleware(['custom.auth','AdminApiLog']);

Route::post('update-customer', [DashboardController::class, 'updateCustomerInfo'])->middleware(['custom.auth', 'AdminApiLog']);
Route::get('customerlist', [DashboardController::class, 'CustomerList'])->middleware(['custom.auth', 'AdminApiLog']);
Route::delete('destroyCustomer', [DashboardController::class, 'destroy'])->middleware(['custom.auth', 'AdminApiLog']);





Route::post('AddCustomer', [DashboardController::class, 'addCustomer'])->middleware(['custom.auth', 'AdminApiLog']);
    // SAAS-004, DECIDED 2026-12-06, WIRED 2026-12-07. The shipped admin app's order writer is a NEW
    // SALE, so it carries the merchant-side selling guard. The guard resolves the subscription from
    // the authenticated principal and NEVER from this handler's caller-supplied `store_id`, and
    // enforces ONLY when the owner's flag `saas.merchant_selling_gate_active` is set (default FALSE
    // -> inert in production; config/saas.php). When active it answers 403 with the storefront
    // envelope and NEVER 401 (the Flutter client force-logs-out on 401).
    // See docs/development/phase-6/PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md §3b.
    Route::post('createOrderViaApi', [DashboardController::class, 'createOrderViaApi'])->middleware(['custom.auth', 'AdminApiLog', \App\Http\Middleware\LapsedSubscriptionMerchantSellingGuard::class]);
    Route::get('getActivePaymentMethods', [DashboardController::class, 'getActivePaymentMethods'])->middleware(['custom.auth', 'AdminApiLog']);

    Route::get('Top_orders', [DashboardController::class, 'Top_orders'])->middleware(['custom.auth','AdminApiLog']);

    Route::post('createStoreApi', [DashboardController::class, 'createStoreApi'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('updateStoreOwnerInfo', [DashboardController::class, 'updateStoreOwnerInfo'])->middleware(['custom.auth', 'AdminApiLog']);


    Route::delete('deleteorder', [DashboardController::class, 'DeleteOrder'])->middleware(['custom.auth','AdminApiLog']);

    Route::get('createproduct', [DashboardController::class, 'CreateProduct'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('addproduct', [DashboardController::class, 'AddProduct'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('viewproduct', [DashboardController::class, 'ViewProduct'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('updateproduct', [DashboardController::class, 'UpdateProduct'])->middleware(['custom.auth','AdminApiLog']);
    Route::delete('deleteproduct', [DashboardController::class, 'DeleteProduct'])->middleware(['custom.auth','AdminApiLog']); 

    Route::post('searchdata', [DashboardController::class, 'SearchData'])->middleware(['custom.auth','AdminApiLog']);

    Route::get('createreview', [DashboardController::class, 'CreateReview'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('categoryproduct', [DashboardController::class, 'CategoryProduct'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('addreview', [DashboardController::class, 'AddReview'])->middleware(['custom.auth','AdminApiLog']);
Route::delete('deletereview/{id}', [DashboardController::class, 'DeleteReview'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('updatereview', [DashboardController::class, 'UpdateReview'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('reviewstatus', [DashboardController::class, 'ReviewStatus'])->middleware(['custom.auth','AdminApiLog']);

    Route::get('productdropdown', [DashboardController::class, 'ProductDropdown'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('searchproduct', [DashboardController::class, 'SearchProduct'])->middleware(['custom.auth','AdminApiLog']);

    Route::post('searchProductsByName', [DashboardController::class, 'searchProductsByName'])->middleware(['custom.auth','AdminApiLog']);
    
    Route::get('/get-currency-rates', [DashboardController::class, 'getCurrencyRatesApi'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    
    Route::put('/update-currency-rate', [DashboardController::class, 'updateCurrencyRateApi'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    
    Route::put('/toggle-currency-status', [DashboardController::class, 'toggleCurrencyStatusApi'])
        ->middleware(['custom.auth', 'AdminApiLog']);
        
    Route::post('updateCurrencyApi', [DashboardController::class, 'updateCurrencyApi'])
    ->middleware(['custom.auth', 'AdminApiLog']);
    
    Route::post('updateStoreLanguage', [DashboardController::class, 'updateStoreLanguage'])
    ->middleware(['custom.auth', 'AdminApiLog']);
    
    Route::get('getAvailableLanguages', [DashboardController::class, 'getAvailableLanguages'])
    ->middleware(['custom.auth', 'AdminApiLog']);
    

    Route::get('getCurrenciesApi', [DashboardController::class, 'getCurrenciesApi'])->middleware(['custom.auth', 'AdminApiLog']);
    Route::get('getCurrentLanguageAndCurrency', [DashboardController::class, 'getCurrentLanguageAndCurrency']) ->middleware(['custom.auth', 'AdminApiLog']);

Route::get('/countries', [DashboardController::class, 'getCountries'])->middleware(['custom.auth','AdminApiLog']);

Route::get('/getStatesByCountry', [DashboardController::class, 'getStatesByCountry'])->middleware(['custom.auth','AdminApiLog']);

Route::get('/getCitiesByState', [DashboardController::class, 'getCitiesByState'])->middleware(['custom.auth','AdminApiLog']);

    Route::get('reviewlist', [DashboardController::class, 'ReviewList'])->middleware(['custom.auth','AdminApiLog']);

    Route::get('staticsdata', [DashboardController::class, 'StaticsData'])->middleware(['custom.auth','AdminApiLog']);

    Route::post('editprofile', [DashboardController::class, 'EditProfile'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('updatepassword', [DashboardController::class, 'UpdatePassword'])->middleware(['custom.auth','AdminApiLog']);

    Route::post('emailsetting', [DashboardController::class, 'EmailSetting'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('getemailsetting', [DashboardController::class, 'GetEmailSetting'])->middleware(['custom.auth','AdminApiLog']);

    Route::post('loyalitysetting', [DashboardController::class, 'LoyalitySetting'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('getloyalitysetting', [DashboardController::class, 'GetLoyalitySetting'])->middleware(['custom.auth','AdminApiLog']);

    Route::post('cod-payment', [DashboardController::class, 'CodPayment'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('get-cod-payment', [DashboardController::class, 'GetCodPayment'])->middleware(['custom.auth','AdminApiLog']);

    Route::post('bank-payment', [DashboardController::class, 'BankPayment'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('get-bank-payment', [DashboardController::class, 'GetBankPayment'])->middleware(['custom.auth','AdminApiLog']);

    Route::post('stripe-payment', [DashboardController::class, 'StripePayment'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('get-stripe-payment', [DashboardController::class, 'GetStripePayment'])->middleware(['custom.auth','AdminApiLog']);

    Route::post('testmail', [DashboardController::class, 'TestMail'])->middleware(['custom.auth','AdminApiLog']);

    Route::post('changestore', [DashboardController::class, 'ChangeStore'])->middleware(['custom.auth','AdminApiLog']);

    Route::get('getStoreInfo', [DashboardController::class, 'getStoreOwnerInfo'])->middleware(['custom.auth','AdminApiLog']);


    Route::get('view-used-coupon', [DashboardController::class, 'ViewUsedCoupon'])->middleware(['custom.auth','AdminApiLog']);

    Route::delete('deletestore', [DashboardController::class, 'DeleteStore'])->middleware(['custom.auth','AdminApiLog']);

    //delivery boy
Route::post('delivery-login', [DashboardController::class, 'deliveryLogin'])
    ->middleware(['AdminApiLog', 'throttle:auth']);

    Route::get('delivery-order-list', [DashboardController::class, 'DeliveryBoyOrderList'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('order-detail', [DashboardController::class, 'orderDetail'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('status-change', [DashboardController::class, 'statusChange'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('Home', [DashboardController::class, 'deliveryHome'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('delivery-transaction', [DashboardController::class, 'deliveryTransaction'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('change-profile', [DashboardController::class, 'changeProfile'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('logOut', [DashboardController::class, 'logout'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('delete-user', [DashboardController::class, 'delete_user'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('order-cancel', [DashboardController::class, 'orderCancel'])->middleware(['custom.auth','AdminApiLog']);
    /*
     * `J270` (owner, 2026-12-03) -- THE COURIER'S OWN CASH-COLLECTION CONFIRMATION, and it is
     * declared HERE, inside the `//delivery boy` block, on purpose.
     *
     * The ruling approves option D for collector identity and says *"Where required, implement the
     * missing authorized courier confirmation surface."* A courier confirmation has to be
     * attributable to the AUTHENTICATED courier, so it cannot be a second shape of the merchant
     * door at `routes/web.php`'s `cod-collection`: that door's principal is always a `users` row.
     * This block is the driver app's own family and `custom.auth` logs a `DeliveryBoy` token's
     * owner into the `deliveryboy` guard, which is the only guard that can answer the ruling's
     * question.
     *
     * `custom.auth` ALONE IS NOT THE GATE, and the handler says so at length: a merchant's and a
     * shopper's token both pass this middleware while `auth('deliveryboy')` stays null, so the
     * handler derives its courier from the guard and its order from that courier's own assignment,
     * with no request-input fallback anywhere.
     *
     * `AdminApiLog` matches every sibling in this block, so a confirmation is in the same API log
     * as the delivery status change that precedes it.
     */
    Route::post('cod-collection-confirm', [CodCourierConfirmationController::class, 'confirm'])->middleware(['custom.auth','AdminApiLog']);
    // إشعارات المندوب
    Route::post('register-device', [DeliveryBoyNotificationController::class, 'registerDevice'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('notifications', [DeliveryBoyNotificationController::class, 'getNotifications'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('notifications/mark-as-read', [DeliveryBoyNotificationController::class, 'markAsRead'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('notifications/mark-all-as-read', [DeliveryBoyNotificationController::class, 'markAllAsRead'])->middleware(['custom.auth','AdminApiLog']);
    



Route::get('deliveryboysIndex', [DeliveryBoyApiController::class, 'index'])->middleware(['custom.auth', 'AdminApiLog']);

Route::post('deliveryboyStore', [DeliveryBoyApiController::class, 'store'])->middleware(['custom.auth', 'AdminApiLog']);


Route::put('deliveryboysUpdate/{id}', [DeliveryBoyApiController::class, 'update']) ->middleware(['custom.auth', 'AdminApiLog']);

Route::delete('deliveryboysDestroy/{id}', [DeliveryBoyApiController::class, 'destroy'])->middleware(['custom.auth', 'AdminApiLog']);

Route::post('deliveryboysReset-password/{id}', [DeliveryBoyApiController::class, 'resetPassword']) ->middleware(['custom.auth', 'AdminApiLog']);


    //product-brand
    /*
     * LANE N ITEM 3 [2026-12-06] -- THE TWO LISTS THIS FAMILY NEVER HAD.
     *
     * Nine brand/label routes were declared in this block and not one READ the set, so the shipped
     * admin app could create, rename, delete and toggle a brand it could never list, and
     * `ProductModel.fromJson()` parses `brand_id` and `label_id` off a product with nothing to
     * resolve either id against.
     *
     * GET, because they read; `['custom.auth','AdminApiLog']` matches every sibling in this block,
     * so a list is in the same API log as the writes beside it. No duplicate declaration of either
     * URI exists anywhere in this file -- checked, because a later same-method+URI declaration
     * REPLACES the earlier one and silently drops its middleware. `productbrandlist` and
     * `productlabellist` follow the `categorylist`/`productlist`/`variantlist` spelling of the
     * seven list routes above rather than the vendor's `addproductlable` misspelling, which
     * survives in the controller method names (`AddProductLable`) and in `addproductlable`.
     */
    Route::get('productbrandlist', [DashboardController::class, 'ProductBrandList'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('productlabellist', [DashboardController::class, 'ProductLabelList'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('addproductbrand', [DashboardController::class, 'AddProductBrand'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('updateproductbrand', [DashboardController::class, 'UpdateProductBrand'])->middleware(['custom.auth','AdminApiLog']); 
    Route::delete('deleteproductbrand', [DashboardController::class, 'DeleteProductBrand'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('product-brand-status', [DashboardController::class, 'ChangeStatus'])->middleware(['custom.auth','AdminApiLog']); 
    Route::get('product-brand-popular', [DashboardController::class, 'ChangePopular'])->middleware(['custom.auth','AdminApiLog']);

    //product lable
    Route::post('addproductlable', [DashboardController::class, 'AddProductLable'])->middleware(['custom.auth','AdminApiLog']);
    Route::post('updateproductlable', [DashboardController::class, 'UpdateProductLable'])->middleware(['custom.auth','AdminApiLog']);
    Route::delete('deleteproductlable', [DashboardController::class, 'DeleteProductLable'])->middleware(['custom.auth','AdminApiLog']);
    Route::get('product-label-status', [DashboardController::class,'LableChangeStatus'])->middleware(['custom.auth','AdminApiLog']);
    //finical
    Route::get('/wallet/transactions', [\App\Http\Controllers\StoreFinanceController::class, 'walletTransactionsApi'])->middleware(['custom.auth','AdminApiLog']);    
Route::post('/wallet/add-balance', [\App\Http\Controllers\StoreFinanceController::class, 'addBalanceApi'])
    ->middleware(['custom.auth','AdminApiLog']);
    
    Route::post('/wallet/deduct-balance', [\App\Http\Controllers\StoreFinanceController::class, 'deductBalanceApi'])
    ->middleware(['custom.auth','AdminApiLog']);

    /*
     * PHASE 06 SUPPORT-002 -- «مساعدة سياقية وإعلانات للويب وFlutter»: THE FLUTTER HALF.
     *
     * CTRL-003 shipped maintenance announcements to the WEB panel and deliberately left api/admin
     * untouched, so a merchant who only uses the Flutter admin app was told nothing at all when the
     * platform announced an outage. These two GETs close that, and they serve the SAME reader the
     * panel's list page uses (App\Support\Help\MerchantAnnouncements) so the two clients cannot
     * disagree about what was announced.
     *
     * `custom.auth` AND `AdminApiLog`, the same pair every other route in this group carries.
     * `custom.auth` is NOT an audience check -- it logs a token's owner into the guard matching the
     * TOKENABLE CLASS, so a shopper's and a driver's token both pass it -- so each handler derives
     * its principal with `auth('web')->user()` and an `instanceof User` test, and refuses with
     * ApiResponser::error()'s HTTP 200 + `status: 0` rather than a 401 the shipped app would log a
     * merchant out over. MerchantHelpApiTest drives all three token kinds.
     *
     * READS ONLY. Nothing here writes, so neither route needs `xss` dropped and neither carries a
     * prose parameter: `surface` is a key lookup in a constant and `lang` picks one of two
     * repository locales.
     */
    Route::get('announcements', [\App\Http\Controllers\Api\MerchantHelpController::class, 'announcements'])
    ->middleware(['custom.auth','AdminApiLog']);

    Route::get('help-topics', [\App\Http\Controllers\Api\MerchantHelpController::class, 'helpTopics'])
    ->middleware(['custom.auth','AdminApiLog']);

    /*
     * `GAP-1045` -- THE TWO MERCHANT SURFACES THAT STAYED WEB-ONLY, AND THE THIRD THAT DID NOT.
     *
     * The gap row names THREE surfaces with no Flutter parity. One of the three -- the
     * audience-targeted maintenance announcements of `J45` -- is ALREADY CLOSED by the two routes
     * declared immediately above: `GET api/admin/announcements` serves
     * `MerchantAnnouncements::feed()`, which matches the audience through
     * `AnnouncementAudience::reaches()` for the reader's own store. Measured and left alone rather
     * than built twice; the row is corrected in `MASTER-PLAN-GAP-REGISTER.md` in this change. These
     * two are the other two, and they are declared HERE, beside the door whose comment block records
     * the identical gap for announcements, because they are the same shape of omission with the same
     * answer.
     *
     *     merchant-release-notes   J46's merchant-readable release-notes surface
     *     my-features              J47's accurate feature explanation
     *
     * THE PATHS ARE THE WEB ROUTES' OWN SPELLINGS, WHICH IS A DECISION AND NOT A COPY-PASTE.
     * `routes/web.php` records why each is long: `merchant-release-notes` NOT `release-notes`
     * (the operator's `platform/release-notes` is the other surface of `J46`, and two
     * similarly-named declarations are a hazard whether or not today's prefixes separate them), and
     * `my-features` NOT `features` (the vendored `LandingPage` module declares
     * `Route::resource('features', ...)`, so a bare `features` relies on that module's prefix never
     * changing). Keeping the web spelling also means ONE grep finds both halves of each surface
     * across both repositories. It diverges from `merchant-announcements` -> `announcements` above,
     * deliberately: the shorter name was available there and is not here.
     *
     * NEITHER URI IS DECLARED ANYWHERE ELSE IN THIS FILE OR IN `routes/web.php`'s `api` space --
     * checked, because a later declaration of the same method+URI REPLACES the earlier one and
     * silently drops its middleware with it. `ReleaseNotesSurfaceTest` already asserts the web
     * `GET /merchant-release-notes` is declared exactly once, and these are `api/admin/`-prefixed so
     * they cannot collide with it.
     *
     * `['custom.auth','AdminApiLog']`, the pair every sibling in this group carries. **`custom.auth`
     * IS NOT THE GATE**: it logs a token's owner into the guard matching the TOKENABLE CLASS, so a
     * shopper's and a driver's token both pass it here. Each handler therefore derives its principal
     * (`auth('web')` + `instanceof User`) and gates on EXACTLY what its web twin gates on -- an
     * authenticated `User`, with no permission name, because a merchant mints their own roles
     * through the product and `isAbleTo()` alone refuses the platform operator. `my-features`
     * additionally resolves its store by CALLING the web twin's own
     * `availabilityStoreIdFor()` rather than restating its three limbs.
     *
     * **NEVER A 401 ON EITHER PATH**: every refusal is `ApiResponser::error()`'s HTTP 200 with
     * `status: 0`, because the shipped app force-clears its session on a 401 and a driver's token
     * touching a release-notes endpoint would otherwise log a merchant out of everything.
     *
     * GET, because both read. Nothing is dismissed, acknowledged, opted into or out of: what the
     * platform told its merchants is the record somebody asks for afterwards, and availability is
     * the operator's decision. Neither is given a route name, matching every sibling in this group.
     */
    Route::get('merchant-release-notes', [\App\Http\Controllers\Api\MerchantReleaseNotesApiController::class, 'index'])
        ->middleware(['custom.auth','AdminApiLog']);

    Route::get('my-features', [\App\Http\Controllers\Api\MerchantFeatureAvailabilityApiController::class, 'index'])
        ->middleware(['custom.auth','AdminApiLog']);

    /*
     * `INV-002` -- THE FLUTTER HALF OF HELD STOCK: ONE READ DOOR FOR THE NINE FIGURES.
     *
     * WHY IT HAD TO BE DECLARED HERE, MEASURED: `held`, `available` and `over_committed` occur
     * ZERO times in `Api\DashboardController`. This API publishes `products.product_stock` and
     * nothing else, so on a store with holds the merchant's browser shows one number and their
     * phone shows a bigger one, with nothing on the phone able to explain why -- and what a
     * merchant concludes is that the smaller figure is broken. The web half shipped the same day
     * (`routes/web.php`'s `stock-hold` block and `InventoryController::index`); this is the read.
     *
     * `available` CLAMPS AT ZERO AND IS THEREFORE SILENT, so `over_committed` travels in the SAME
     * payload rather than behind a second endpoint: "0 free" and "nothing is promised" are one
     * reading, and a door that published the clamp alone would replace one unexplained number with
     * another. `App\Support\Api\StockHoldPayload` holds that argument and
     * `Inv002StockHoldApiDoorTest` asserts every line carries all nine figures.
     *
     * NO EXISTING ROUTE, KEY OR RESPONSE SHAPE CHANGES. `GET admin/stock-holds` is declared
     * nowhere else in this file -- checked, because a later same-method+URI declaration REPLACES
     * the earlier one and silently drops its middleware -- and no installed copy of the app calls
     * it yet, so it cannot regress one.
     *
     * `['custom.auth','AdminApiLog']`, the pair every sibling in this group carries. **`custom.auth`
     * IS NOT THE GATE**: it logs a token's owner into the guard matching the TOKENABLE CLASS, so a
     * shopper's and a driver's token both pass it here. The handler therefore derives its principal
     * (`auth('web')` + `instanceof User`), asks the EXISTING seeded `Manage Products` -- a new
     * permission name would be a row `Utility::addNewData()` never seeds, which no role could hold
     * -- and refuses with `ApiResponser::error()`'s HTTP 200 + `status: 0`. **Never a 401 on any
     * path**: the shipped app force-clears its session on one, so a driver's token touching a stock
     * endpoint would log a merchant out of the whole app.
     *
     * GET, because it reads and writes nothing. It is NOT given a route name, matching every
     * sibling in this group.
     */
    Route::get('stock-holds', [\App\Http\Controllers\Api\StockHoldApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `INV-002` -- THE WRITE DOOR: END ONE HOLD. Declared beside the read door it completes, because
     * a merchant who can see what is held and cannot end it has been shown a problem and given no
     * button. The web screen was the only place a hold could be released until this route existed.
     *
     * **POST, NOT DELETE AND CERTAINLY NOT GET.** A state-changing GET is refused outright by
     * `StateChangingGetInventoryTest`, and every sibling write in this group is a POST -- so POST is
     * also what the shipped app's client already knows how to send. DELETE would be tidier REST and
     * would buy a new verb for the Flutter networking layer to learn for one endpoint.
     *
     * `{hold}` IS READ AS A METHOD ARGUMENT, never as `$request->hold`: `Request::__get` reads
     * `all()` BEFORE route parameters, so a POSTED body key of the same name would win and the
     * handler would authorise one row while releasing another. NO ROUTE-MODEL BINDING -- nothing is
     * bound to `product_stock_holds`, and a bound model resolves before any gate runs.
     *
     * A SECOND RELEASE OF THE SAME HOLD IS A SUCCESS, not a refusal: the idempotence key is the
     * row's own `released_at` and no client token is accepted. The handler's docblock records that
     * decision and why a caller-supplied `Idempotency-Key` was rejected.
     *
     * `['custom.auth','AdminApiLog']` as every sibling carries, and `custom.auth` IS NOT THE GATE --
     * it logs a token's owner into the guard matching the TOKENABLE CLASS, so a shopper's and a
     * driver's token both pass it. The handler derives its principal and asks the EXISTING seeded
     * `Edit Products`, the write half of the pair the web door uses. **Never a 401 on any path**,
     * because the shipped app force-clears its session on one.
     *
     * NO EXISTING ROUTE, KEY OR RESPONSE SHAPE CHANGES: `POST admin/stock-holds/{hold}/release` is
     * declared nowhere else in this file -- checked, because a later same-method+URI declaration
     * REPLACES the earlier one and silently drops its middleware.
     */
    Route::post('stock-holds/{hold}/release', [\App\Http\Controllers\Api\StockHoldApiController::class, 'release'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `INV-002` -- PLACING A HOLD FROM THE APP. The third and last door of the slice.
     *
     * **`POST admin/stock-holds` AND `GET admin/stock-holds` ARE THE SAME URI AND DO NOT COLLIDE**,
     * because the replacement rule CLAUDE.md records is per method+URI -- checked rather than
     * assumed, and `Inv002StockHoldPlaceDoorTest` asserts BOTH survive with their own actions and
     * middleware, since a declaration that collapsed them would silently drop one's gate.
     *
     * TEN REFUSAL SENTENCES, one per reason, all HTTP 200 with `status: 0`. The vocabulary is
     * `StockHolds::refusalPhrase()` -- the same one the web screen reads, moved there in this
     * commit, because a second `match` is how a phone and a browser come to describe one refusal
     * differently.
     *
     * THE STORE AND THE OWNER COME FROM THE PRINCIPAL. `store_id` is resolved from the authenticated
     * user and `held_by` is their id; the body carries only the hold's own content, and a `store_id`
     * in the BODY selects nothing, which is asserted rather than left to be inferred.
     *
     * **THE HANDLER OPENS NO TRANSACTION, AND THAT IS LOAD-BEARING.** `StockHolds::place()` takes a
     * `lockForUpdate()` as its transaction's FIRST statement and sums the other holds plain
     * afterwards, so the sum sees the latest committed version. An outer transaction here would pin
     * the snapshot before that lock and reintroduce oversell -- the shape measured writing 8
     * redemptions of a coupon capped at 1. A source census asserts the absence.
     *
     * `['custom.auth','AdminApiLog']`, and `custom.auth` IS NOT THE GATE: a shopper's and a
     * driver's token both pass it, so the handler derives its principal and asks the EXISTING seeded
     * `Edit Products`. Never a 401 on any path.
     */
    Route::post('stock-holds', [\App\Http\Controllers\Api\StockHoldApiController::class, 'place'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `MKT-005` / `GAP-191` -- THE MEMBERSHIP TIER A SEGMENT CARRIES, FOR THE SHIPPED ADMIN APP.
     *
     * WHY IT HAD TO BE DECLARED HERE, MEASURED: `customer-segments/{id}/tier` exists in
     * `routes/web.php` inside the `['auth','xss','setlocate','verified']` panel group and had NO
     * `api/admin` door at all, so `customer-segments` and `tier_public_name` occurred ZERO times in
     * `routes/api.php` and in `Api\DashboardController`. A tier is the one segment field that
     * reaches a SHOPPER, so "what is live on my storefront right now" was a question a merchant
     * could answer from a laptop and not from the phone in their hand.
     *
     * GET AND THE READ HALF ONLY. The web door is a POST, and its handler's own docblock records why
     * a blank field may mean "clear this" THERE: that form is rendered with the current values in
     * it. A phone that cleared `tier_benefit` by omitting a key would reproduce exactly the defect
     * `updateTier()` exists to correct -- a merchant re-saving one field and silently taking a
     * storefront label down -- so the write is a separate decision with its own refusal set and is
     * deliberately not declared here.
     *
     * `GET admin/customer-segments/{id}/tier` IS DECLARED NOWHERE ELSE IN THIS FILE -- checked,
     * because CLAUDE.md records that a later same-method+URI declaration REPLACES the earlier one
     * and silently drops its middleware. Nothing shadows it either: the storefront `{slug}/...`
     * routes above are one and two segments deep and this is four.
     *
     * `['custom.auth','AdminApiLog']`, the pair every sibling in this group carries. **`custom.auth`
     * IS NOT THE GATE**: it logs a token's owner into the guard matching the TOKENABLE CLASS, so a
     * shopper's and a driver's token both pass it. The handler derives its principal
     * (`auth('web')` + `instanceof User`), asks the EXISTING seeded `Manage Customer` operator-first
     * -- a new permission name would be a row `Utility::addNewData()` never seeds, which no role
     * could hold -- and resolves the segment through `CustomerSegment::forStore()`, which is the
     * whole of the isolation because that table is in no `scoped_models` list. Every refusal is
     * HTTP 200 with `status: 0` and the web screen's own sentence; **never a 401 on any path**,
     * because the shipped app force-clears its session on one.
     */
    Route::get('customer-segments/{id}/tier', [\App\Http\Controllers\Api\CustomerSegmentTierApiController::class, 'show'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * THE WRITE HALF OF THE DOOR ABOVE. The read shipped and the write did not, so the app could print
     * a tier label and not change it while the web could -- the asymmetry recorded as the parity lane's
     * one residual.
     *
     * SAME URI, DIFFERENT VERB, so it shadows nothing: Laravel keys a route on method+URI, and the
     * `{slug}` concern the GET's own note records is about GET paths. Declared immediately beside its
     * reader deliberately -- the two must move together, and a future reader looking for "is there a
     * write door" finds the answer in one place.
     *
     * NOT a `Route::resource` and not `PUT`: this is a PARTIAL update whose absent keys mean "leave
     * alone", which is `update()`'s whole contract, and POST is what the web form already posts, so
     * the two surfaces stay spelled the same.
     */
    Route::post('customer-segments/{id}/tier', [\App\Http\Controllers\Api\CustomerSegmentTierApiController::class, 'update'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * THE LIST THE TIER DOOR ABOVE NEEDS IN ORDER TO BE REACHABLE AT ALL.
     *
     * MEASURED BEFORE IT WAS WRITTEN: nothing in the shipped admin app carries a segment id. The
     * string `segment` occurs in three files of `lib/` and in none of them as an identifier, and
     * there was no `api/admin` segment route of any kind -- so `customer-segments/{id}/tier` alone
     * is an endpoint whose only caller would be a merchant typing a primary key. This is the door
     * that answers "which segments does my store have, and which of them are live on my storefront".
     *
     * IT MIRRORS `CustomerSegmentController::index()`, which has shipped on the web since `MKT-004`:
     * the same `forStore()` predicate, the same `orderBy('name')`, the same page size of 25 (the web
     * states its reason -- one uncached count subquery PER ROW, because a dynamic segment's
     * membership is its rule evaluated now), and the same "a dynamic segment whose stored rule no
     * longer parses matches nothing and the merchant must be told" distinction. It adds nothing the
     * web screen does not print and changes no existing contract.
     *
     * THE PAGINATION KEYS ARE `Api\DashboardController::CustomerList()`'s, key for key. A third
     * pagination spelling inside one API is a client branch nobody asked for.
     *
     * `GET admin/customer-segments` IS DECLARED NOWHERE ELSE IN THIS FILE -- checked, for the reason
     * the tier route's own note gives. The two are different URIs (`customer-segments` is one
     * segment deep, the tier is three), so neither shadows the other.
     *
     * AND THE REASON NOTHING ELSE SHADOWS IT IS NOT THE ONE THIS NOTE GAVE UNTIL 2026-12-13, when an
     * independent authorization review refused it. It said *"Laravel matches the static
     * `customer-segments` ahead of any `{slug}` pattern regardless of order"*. **It does not.**
     * `RouteCollection` matches in REGISTRATION ORDER, so a `{slug}`-shaped GET declared above this
     * group would win and answer this URI with a storefront handler -- and the three door tests
     * could not see it, because they filter `Route::getRoutes()` on this exact URI and so pin the
     * DECLARATION rather than the absence of an earlier pattern that outranks it.
     *
     * The conclusion is nonetheless true, for a reason that is measured rather than assumed: of the
     * **82** routes this file registers before `Route::prefix('admin')` below, **every one is a
     * `Route::post`** -- not one `get`, `any` or `match` -- so no earlier declaration can match a GET
     * at all. The first `Route::get` in the file is already inside the admin group. That is a fact
     * about this file's present contents and not a property of the router: a single storefront
     * `Route::get('{slug}/...')` added above the group would shadow all three of these doors.
     *
     * SAME GATE, SAME STORE RESOLVER, SAME THREE REFUSAL SENTENCES as the tier door -- one handler
     * class holds both, so a list and a detail screen cannot come to disagree about who may look.
     */
    Route::get('customer-segments', [\App\Http\Controllers\Api\CustomerSegmentTierApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `MKT-004` -- THE SEGMENT LIFECYCLE'S CREATE AND DELETE, FOR THE SHIPPED ADMIN APP.
     *
     * The list, the tier read and the tier WRITE above let a merchant SEE their segments and publish a
     * tier from the phone; they could not CREATE a segment or REMOVE one -- those two web screens
     * (`CustomerSegmentController::store()`/`destroy()`) had no `api/admin` door, so the segment
     * lifecycle was whole on a laptop and a two-thirds screen on the device. These close it.
     *
     * POST `customer-segments` shares the GET's URI, DIFFERENT VERB, so it shadows nothing: Laravel
     * keys a route on method+URI. It is the web UPSERT -- create, or re-save a name -- and POST is what
     * the web form already posts. DELETE `customer-segments/{id}` is a new URI AND a new verb; every one
     * of the 82 routes this file registers before `Route::prefix('admin')` is a `Route::post`, so no
     * earlier declaration can match a DELETE at all, and `{id}` is read as a METHOD ARGUMENT in the
     * handler, never from request input.
     *
     * `['custom.auth','AdminApiLog']`, the family pair. **`custom.auth` IS NOT THE GATE** (it passes a
     * shopper's and a driver's token): the handler asks the EXISTING seeded `Manage Customer`
     * operator-first and resolves every segment through `CustomerSegment::forStore()`, the whole of the
     * isolation for a table in no `scoped_models` list. Every refusal is HTTP 200 `status: 0` with the
     * web screen's own sentence; never a 401, because the shipped app force-clears its session on one.
     */
    Route::post('customer-segments', [\App\Http\Controllers\Api\CustomerSegmentTierApiController::class, 'store'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    Route::delete('customer-segments/{id}', [\App\Http\Controllers\Api\CustomerSegmentTierApiController::class, 'destroy'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `MKT-004` -- STATIC-SEGMENT MEMBER MANAGEMENT, FOR THE SHIPPED ADMIN APP.
     *
     * Create + delete let a merchant make and remove a segment from the phone; these let them CURATE a
     * static one's membership -- the whole point of a static segment, which was otherwise create-only
     * on the device (a merchant could make an empty list and had to open the web to put anyone in it).
     * The web twins are `CustomerSegmentController::show()` (the members list), `::addMember()` and
     * `::removeMember()`.
     *
     * THREE URIs, each a different method+URI so none shadows another: `GET` and `POST` share
     * `customer-segments/{id}/members` (list vs add), and `DELETE` takes the longer
     * `customer-segments/{id}/members/{customer}` (the customer id a PATH segment, never request
     * input). All carry the family `['custom.auth','AdminApiLog']`; the handler gates on the same
     * `Manage Customer` (operator-first), resolves the segment through `CustomerSegment::forStore()`
     * and the customer through an explicit `store_id` predicate, and refuses a dynamic segment's
     * hand-editing. Every refusal is HTTP 200 `status:0`; never a 401. NO money travels.
     */
    Route::get('customer-segments/{id}/members', [\App\Http\Controllers\Api\CustomerSegmentTierApiController::class, 'members'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    Route::post('customer-segments/{id}/members', [\App\Http\Controllers\Api\CustomerSegmentTierApiController::class, 'addMember'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    Route::delete('customer-segments/{id}/members/{customer}', [\App\Http\Controllers\Api\CustomerSegmentTierApiController::class, 'removeMember'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `ORD-008` -- THE WAREHOUSE WAVE ON A PHONE, AND THE ONLY ORDER DOCUMENT THAT IS NOT PER ORDER.
     *
     * WHY IT HAD TO BE DECLARED HERE, MEASURED: four sibling order documents ship on the web -- the
     * invoice, the shipping label, the per-order packing list and this wave -- and the admin app has
     * only the invoice. `order.pick_list` is a web GET returning a Blade keyed on `?orders[]=`, so a
     * merchant standing in their own warehouse holding a phone had no way to see which SKUs a batch
     * of orders needs. This returns the DATA that view renders, from the same
     * `PickList::forOrders()` builder, so the two surfaces cannot disagree about what is in a wave.
     *
     * `/orders/pick-list` AND NOT A PARAMETER ON ANY EXISTING ORDER ROUTE. Every other `/orders/*`
     * declaration in this group is a POST or a DELETE that WRITES (`update-status`,
     * `fulfilment-stage`, `shipment`, `shipment-state`, `cod-collection`, `notes/*`); this one
     * writes nothing, so it is a GET and a path of its own. `GET admin/orders/pick-list` is declared
     * nowhere else in this file -- checked, for the replacement rule above.
     *
     * READ ONLY, which is load-bearing rather than incidental: marking a wave picked stays with
     * `OrderFulfilment`, per order, where the owner's 2026-11-29 stage decision put it, and this app
     * already has `POST /orders/fulfilment-stage` for that write. A document that advanced a stage
     * would make printing a side effect.
     *
     * `['custom.auth','AdminApiLog']` as every sibling carries, and `custom.auth` IS NOT THE GATE.
     * The handler derives its principal, asks the EXISTING seeded `Show Order` operator-first -- the
     * READ permission the web twin uses, not `Manage Order`, because a door demanding a write
     * permission to print a document would push merchants to over-grant their pickers -- and filters
     * the caller's order ids against the PRINCIPAL's store, never a request value. Its three refusal
     * sentences are `OrderPickListController`'s own constants, imported rather than re-typed, so the
     * phone and the browser describe one refusal the same way. HTTP 200 + `status: 0` throughout.
     */
    Route::get('orders/pick-list', [\App\Http\Controllers\Api\OrderPickListApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `INV-001` / `INV-002` — WHERE THE UNITS ARE. THE TWO WAREHOUSE READ DOORS.
     *
     * The web panel has shipped `warehouses`, `warehouses/stock`, the allocation SET and `INV-003`'s
     * MOVE since `INV-001`, and this file declared NO warehouse route at all -- which the two
     * comments above, at `random-product` and at the pick-list, had each described in passing: a
     * merchant standing in their own warehouse holding a phone could see what was RESERVED and what
     * was being PICKED and not where anything IS. These are the read half, mirroring the two web
     * SCREENS one for one.
     *
     * THE READ HALF. **THIS PARAGRAPH ONCE SAID THE WRITES WOULD NEVER BE HERE** -- *"READ ONLY, AND
     * THE WRITES ARE NOT HERE BY DECISION RATHER THAN BY OMISSION ... no Feature test in this
     * repository can fail for a concurrency defect in a new write door"* -- and the write doors were
     * declared below later the same day, because that conclusion did not follow from its own true
     * premises. The correction is at the declarations and at length in the controller's docblock.
     *
     * THE GATE IS THE WEB TWIN'S OWN METHOD, `WarehouseController::permits()`, called rather than
     * copied: operator first (`isAbleTo()` alone refuses the platform operator), then the tenant
     * root, then `Manage Products` EVALUATED IN THIS STORE. The store comes from the PRINCIPAL
     * ({@see \App\Support\Api\AdminApiStore}) and an operator who has named no merchant is
     * refused rather than served store 1. Both refusal sentences are that controller's constants.
     *
     * THERE IS NO `GET warehouses/{id}` HERE, so `warehouses/stock` has no literal-versus-placeholder
     * ordering question to get wrong -- the same note the web declarations carry, and worth repeating
     * because later declarations REPLACE earlier ones for the same method+URI in this codebase and
     * silently drop the earlier middleware.
     */
    Route::get('warehouses', [\App\Http\Controllers\Api\WarehouseApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    Route::get('warehouses/stock', [\App\Http\Controllers\Api\WarehouseApiController::class, 'stock'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `INV-001` / `INV-003` — THE TWO WRITE DOORS, ADDED 2026-12-15, AND THE COMMENT ABOVE SAID THEY
     * WOULD NOT BE.
     *
     * It read *"READ ONLY, AND THE WRITES ARE NOT HERE BY DECISION RATHER THAN BY OMISSION"*, on the
     * ground that the MOVE's guarantees rest on a real engine while `lockForUpdate()` compiles to
     * nothing on SQLite. Both halves of that are true and the conclusion was wrong: these doors
     * implement no concurrency of their own -- they call the same two mutators the web panel has
     * called since `INV-001` -- and the two harnesses the comment named as the missing evidence
     * already existed and were re-run on MariaDB 10.11.14 before these lines were written (18/0 and
     * 16/0, exit 0). The controller's own docblock carries the correction at length.
     *
     * **THE WEB TWIN'S URIs, ONE FOR ONE.** `POST warehouses/stock/{product}` is the SET and
     * `POST warehouses/transfer/{product}` is the MOVE, which is how `routes/web.php` spells them
     * and for the reason recorded there: the two doors take different bodies, so a merchant and a
     * support engineer read one operation with one name on both surfaces.
     *
     * **NEITHER COLLIDES WITH A READ.** `GET warehouses/stock` and `POST warehouses/stock/{product}`
     * differ in both method and URI, and there is no `POST warehouses/{id}` here for `transfer` to
     * be read as an id of -- the same note the web declarations carry, and worth repeating because
     * later declarations REPLACE earlier ones for the same method+URI in this codebase and silently
     * drop the earlier middleware.
     */
    Route::post('warehouses/stock/{product}', [\App\Http\Controllers\Api\WarehouseApiController::class, 'allocate'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    Route::post('warehouses/transfer/{product}', [\App\Http\Controllers\Api\WarehouseApiController::class, 'transfer'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `INV-001` (PLACE CRUD) — CREATE, RENAME AND REMOVE A WAREHOUSE, ADDED 2026-12-18, THE PHONE'S
     * TWIN OF `routes/web.php`'s `warehouses` resource.
     *
     * **THE PLACE WRITES, NOT THE STOCK WRITES.** The two POSTs above move UNITS between places and
     * preserve the sellable total; these three manage the places themselves. The web panel has shipped
     * them since `INV-001` (`store`/`update`/`destroy`), and the app had read doors and stock-move
     * doors but no way to add a second warehouse or rename one — which is the remaining write parity
     * the owner's priority 2 names.
     *
     * **THE METHODS ARE THE ADMIN GROUP'S OWN CONVENTION, NOT THE WEB TWIN'S.** The web resource uses
     * `PUT warehouses/{id}`; here RENAME is a `POST`, like `allocate`/`transfer`/`stocktake` above, so
     * the whole admin surface writes with one verb and a client needs no method override. REMOVE is a
     * real `DELETE`, which the group already uses elsewhere. The route id is the sole authority on
     * WHICH warehouse — a posted `warehouse`/`id` body key is read by nothing, and there is no
     * route-model binding (`Warehouse` is in no `scoped_models` list, so a bound model would be the
     * S19 shape); the handler resolves the id through the service's own write-side ownership check.
     *
     * **`warehouses` NOW CARRIES BOTH A GET AND A POST**, which do not collide (different method), and
     * `warehouses/{warehouse}` is declared AFTER `warehouses/stock` and `warehouses/transfer/{product}`
     * so neither of those literal-first URIs can be read as `{warehouse}` — the same ordering note the
     * block above carries, repeated because later declarations REPLACE earlier ones for the same
     * method+URI in this codebase and silently drop the earlier middleware. The gate is the web twin's
     * own `WarehouseController::permits()`, called inside {@see \App\Http\Controllers\Api\WarehouseApiController}.
     */
    Route::post('warehouses', [\App\Http\Controllers\Api\WarehouseApiController::class, 'storePlace'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    Route::post('warehouses/{warehouse}', [\App\Http\Controllers\Api\WarehouseApiController::class, 'updatePlace'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    Route::delete('warehouses/{warehouse}', [\App\Http\Controllers\Api\WarehouseApiController::class, 'destroyPlace'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `INV-003` — THE STOCKTAKE AND THE ADJUSTMENT, ADDED 2026-12-15 ON THE OWNER'S OWN APPROVAL,
     * AND THE WAREHOUSE BLOCK ABOVE RECORDS WHY THEY WERE NOT HERE BEFORE.
     *
     * Its controller's docblock closes *"WHAT IS STILL NOT HERE, and this one IS a scope decision: no
     * stocktake and no adjustment. Both change `products.product_stock` — HOW MANY there are rather
     * than WHERE they are — which is a stock business rule and therefore an owner decision."* That was
     * correct and it is SUPERSEDED rather than refuted: the owner authorised both on 2026-12-15, in
     * those words, *"using the existing warehouse business rules, permissions and audit history"*. The
     * engineering claim is unchanged — these doors do move a sellable total — and what changed is who
     * had decided.
     *
     * **THE WEB TWIN'S URIs, ONE FOR ONE** (`routes/web.php`'s `stocktake` block): `GET stocktake` is
     * the screen, `POST stocktake/count` is the count and `POST stocktake/adjust` is the write-off.
     * `count` and `adjust` are different URIs on purpose, so neither can be read as the other's
     * parameter and a log line says which operation a merchant performed.
     *
     * **THE READ AND THE WRITES ASK DIFFERENT PERMISSION NAMES**, which no route can express and is
     * therefore stated here as well as in the controller: `GET` asks `Manage Products`, both `POST`s
     * ask `Edit Products`, and the read door publishes `may_write` so the app hides a form it would be
     * refused rather than offering one that fails on submit.
     *
     * **NOTHING COLLIDES.** `GET stocktake` and the two POSTs differ in method, URI or both, and there
     * is no `POST stocktake/{id}` here for either verb to be read as an id of — worth saying because
     * later declarations REPLACE earlier ones for the same method+URI in this codebase and silently
     * drop the earlier middleware.
     */
    Route::get('stocktake', [\App\Http\Controllers\Api\StocktakeApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    Route::post('stocktake/count', [\App\Http\Controllers\Api\StocktakeApiController::class, 'count'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    Route::post('stocktake/adjust', [\App\Http\Controllers\Api\StocktakeApiController::class, 'adjust'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `RET-003` / `RET-004` — EXCHANGES AGAINST A DELIVERED ORDER, FROM THE ADMIN APP.
     *
     * **THE WEB TWIN'S OPERATION, NOT ITS URI.** `routes/web.php` spells this `POST order-exchange`
     * keyed on a body `id`; the READ has no web route because the web panel lists exchanges inside
     * the order-detail Blade rather than over JSON. The app needs both, so a `GET` is added here for
     * the list and the `POST` mirrors the write. The order id is a request value, not a route
     * placeholder — there is no route-model binding anywhere in this repository, and binding a typed
     * `Order` would be the S19 shape (`Order` is in no `scoped_models` list).
     *
     * **NOTHING COLLIDES.** `GET order-exchanges` and `POST order-exchange` differ in both method and
     * URI, and no other admin route shares either. The gate is the order policy, re-checked by the
     * engine — see {@see \App\Http\Controllers\Api\OrderExchangeApiController}.
     */
    Route::get('order-exchanges', [\App\Http\Controllers\Api\OrderExchangeApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    Route::post('order-exchange', [\App\Http\Controllers\Api\OrderExchangeApiController::class, 'store'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `RET-002` — THE RETURN-INSPECTION WORKLIST, FROM THE ADMIN APP.
     *
     * **THE WEB TWIN'S OPERATION, NOT ITS URI.** `routes/web.php` spells this
     * `GET order-return-queue` and renders a Blade worklist; this returns the SAME
     * `ReturnInspectionQueue::forStore()` array as JSON so the app lays it out natively. The store
     * is resolved from the PRINCIPAL ({@see \App\Support\Api\AdminApiStore}), never from the request,
     * and the builder store-scopes its own read — the whole tenancy control, because `Order` is in
     * no `scoped_models` list. READ ONLY; recording a verdict stays on `order.return.inspection`.
     *
     * **NOTHING COLLIDES.** `GET order-returns` shares neither method nor URI with any other admin
     * route. See {@see \App\Http\Controllers\Api\OrderReturnQueueApiController}.
     */
    Route::get('order-returns', [\App\Http\Controllers\Api\OrderReturnQueueApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `RET-002` — RECORD ONE LINE'S INSPECTION VERDICT, FROM THE ADMIN APP.
     *
     * The web twin is `POST order-return-inspection` (`OrderController::order_return_inspection`),
     * gated by `OrderPolicy::updateStatus` and recording through `ReturnInspection::record()`. This
     * mirrors it: the order id is a request value (no route placeholder — no route-model binding
     * exists here, and `Order` is in no `scoped_models` list), the policy is re-applied as a boolean
     * so a refusal is the never-401 envelope rather than a thrown 403, and the verdict vocabulary and
     * the upsert are the engine's (the line-membership check is the controller's own guard, mirroring
     * the web twin's private method). It writes a verdict and nothing else — no stock or refund
     * semantics are invented. See {@see \App\Http\Controllers\Api\OrderReturnQueueApiController::recordInspection()}.
     */
    Route::post('order-return-inspection', [\App\Http\Controllers\Api\OrderReturnQueueApiController::class, 'recordInspection'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `ANA-002` — ORDER COUNT BY STATUS, FROM THE ADMIN APP.
     *
     * The web twin is `ReportController::showOrderStatusReport`, gated by `ReportPermission`'s
     * `Manage Order Reports`. This mirrors it and reuses the SAME aggregation reader
     * ({@see \App\Support\Analytics\OrderStatusAnalytics::countsFor()}), so the panel and the phone
     * cannot disagree about the count. Operator-first, then `Manage Order Reports`, then the store
     * from the principal (`Order` is in no `scoped_models` list, so the reader's `store_id` predicate
     * is the whole tenancy control). READ ONLY; the period is opt-in; no money travels on it — a
     * status is an operational fact, not a figure. See
     * {@see \App\Http\Controllers\Api\OrderStatusAnalyticsApiController::index()}.
     */
    Route::get('order-status-report', [\App\Http\Controllers\Api\OrderStatusAnalyticsApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `ANA-SUMMARY` — the merchant analytics headline, the admin-API READ twin of the web
     * `/analytics` screen ({@see \App\Http\Controllers\MerchantAnalyticsController::index()}). It
     * reuses the screen's own reader {@see \App\Support\Metrics\MerchantAnalyticsFigures::forStore()}
     * and surfaces ONLY the five operational KPIs (orders, visits, conversion, customers, retention),
     * each with its caveat keys — NO money (payments/profit stay on the web dashboard, pending the
     * owner's deferred financial review). Gate is `ReportAccess::permits(.., 'Manage Reports')`, the
     * web `index` action's own predicate, store-unaware in faithful parity; the store comes from the
     * principal via `AdminApiStore`. READ ONLY.
     * {@see \App\Http\Controllers\Api\MerchantAnalyticsSummaryApiController::index()}.
     */
    Route::get('merchant-analytics', [\App\Http\Controllers\Api\MerchantAnalyticsSummaryApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `ANA-003` — CUSTOM REPORT DEFINITIONS, the admin-API twin of the web `analytics/reports`
     * journey ({@see \App\Http\Controllers\MerchantAnalyticsController::customReports()},
     * `storeCustomReport()`, `destroyCustomReport()}). A merchant lists their saved report
     * definitions, builds a new one (one grouping, one-to-five measures, an optional order-state
     * filter) and deletes one — METADATA ONLY: a definition is choices and a name, so NO figure is
     * computed here and NO money or PII travels (running a definition into figures is a later,
     * separate slice). It reuses the web screen's own value object and store
     * ({@see \App\Support\Reports\CustomReportDefinition}, {@see \App\Services\Reports\CustomReportDefinitions}),
     * so the panel and the phone cannot disagree about what a definition is. Gate is
     * `ReportAccess::permits(.., 'Manage Reports')` — the web routes' own predicate, operator-first
     * then tenant-owner then the named permission, store-unaware in faithful parity; the store comes
     * from the principal via `AdminApiStore` and never the body. The deletable/replaceable name
     * travels in the BODY, never a path segment (merchant-typed text). READ door + two WRITE doors;
     * every refusal is HTTP 200 + `status: 0` keyed on `data.outcome`, never a 401.
     * {@see \App\Http\Controllers\Api\CustomReportDefinitionApiController}.
     */
    Route::get('analytics-custom-reports', [\App\Http\Controllers\Api\CustomReportDefinitionApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::post('analytics-custom-reports', [\App\Http\Controllers\Api\CustomReportDefinitionApiController::class, 'store'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::delete('analytics-custom-reports', [\App\Http\Controllers\Api\CustomReportDefinitionApiController::class, 'destroy'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `ANA-003` (run) — RUN a saved definition and return its result table. The ONE door of this
     * family that carries money, by the same argument `product-price-explanation` makes: a report
     * result with its figures removed explains nothing. Money travels as a SERVER-COMPOSED STRING
     * ({@see \App\Support\Metrics\MoneyText::amount}), never a float; counts as integers. Reuses the
     * web screen's own `CustomReportRun::compute` (the SAME computation the web and the export run,
     * so the three surfaces cannot disagree), with the definition resolved from THIS store's document
     * by the `report` name in the query, the opt-in `ss_period`, and the labels/caveats/notes rendered
     * in the request's `lang`. Same `ReportAccess::permits(.., 'Manage Reports')` gate and principal
     * store resolution as the list/write doors; READ ONLY; every refusal HTTP 200 + `status: 0`.
     * {@see \App\Http\Controllers\Api\CustomReportDefinitionApiController::run()}.
     */
    Route::get('analytics-custom-report-run', [\App\Http\Controllers\Api\CustomReportDefinitionApiController::class, 'run'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `STAFF-001` — the merchant's own TEAM, the admin-API READ twin of the web `users` roster
     * ({@see \App\Http\Controllers\UserController::index()}). Lists this store's colleagues with
     * their role names and status; READ ONLY (inviting/editing/enabling a login stay on the web).
     * NO contact PII travels — name, roles, type and two status flags, never email or phone. The
     * gate mirrors the web (`Manage User`) with a type-`admin` tenant-owner pass that EXCLUDES the
     * platform operator (`creatorId() === id` is true for `super admin` too, so `type` is checked),
     * and the roster is scoped by TWO named predicates (`created_by = creatorId()` and
     * `current_store`), because `User` is in no `scoped_models` list. Store from the principal via
     * `AdminApiStore`; every refusal HTTP 200 + `status: 0`, never a 401.
     * {@see \App\Http\Controllers\Api\StoreStaffApiController::index()}.
     */
    Route::get('store-staff', [\App\Http\Controllers\Api\StoreStaffApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `ROLE-001` — the tenant's ROLES and the permission names each grants, the admin-API READ twin
     * of the web `roles` roster ({@see \App\Http\Controllers\RoleController::index()}) and the
     * companion to `store-staff` (who is on the team vs what each role may do). READ ONLY: creating
     * and editing a role stay on the web. NO PII — role and permission names only. Gate is
     * `Manage Role` with the operator-excluded tenant-owner pass (the `super admin` holds every
     * permission by seeding, so the operator is refused up front via `UserPolicy::isOperator`, and
     * the `super admin` ROLE is excluded from the result by name); scoped by `created_by =
     * creatorId()`, because `Role` is in no `scoped_models` list. Store from the principal; every
     * refusal HTTP 200 + `status: 0`, never a 401.
     * {@see \App\Http\Controllers\Api\StoreRoleApiController::index()}.
     */
    Route::get('store-roles', [\App\Http\Controllers\Api\StoreRoleApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `PRICE-006` — "explain how this price was calculated", the admin-API twin of
     * `GET product-price-explanation/{id}` in `routes/web.php`. READ ONLY: it reads an already
     * computed, charge-reconciled breakdown from the shipped pricing engine and writes nothing.
     *
     * A GET with the product id in the QUERY STRING (`?id=` or `?product_id=`) rather than a path
     * parameter, so the path is `product-price-explanation` with no `{id}` to collide with any
     * other product route. The id is coerced strictly (`filter_var`, not `is_numeric`), the store
     * comes from the authenticated principal and never the body, and every refusal is HTTP 200 +
     * `status: 0` keyed on `data.outcome` — never a 401, which force-logs-out the shipped app.
     * `['custom.auth','AdminApiLog']`, the same pair every sibling here carries; `custom.auth` is
     * NOT the gate (it admits a shopper's and a driver's token), the controller's operator-first →
     * `Manage Products` → store-predicate chain is.
     */
    Route::get('product-price-explanation', [\App\Http\Controllers\Api\ProductPriceExplanationApiController::class, 'show'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `INV-006` — THE STORE'S BACKORDER POLICY, FROM THE ADMIN APP. A `Manage Products` READ AND
     * TWO `Edit Products` WRITES.
     *
     * The read's web twin is `BackorderPolicyController::index` (`routes/web.php` `GET backorder-policy`),
     * gated by `Manage Products`. It mirrors that onto the SAME readers
     * ({@see \App\Services\Commerce\BackorderPromises::defaultChoiceFor()} and `::promises()`): the
     * store's default backorder choice, the choice set, and the products that already permit a
     * backorder with the date each is promised for. The READ itself WRITES NOTHING and cannot change
     * any product's permission; the store default and promised date are set by the two POST doors
     * below. The store comes from the PRINCIPAL
     * ({@see \App\Support\Api\AdminApiStore}), never the request; `Product` and `Setting` are in no
     * `scoped_models` list, so the explicit `store_id` on the products query and inside the readers is
     * the whole tenancy control. Every refusal is HTTP 200 + `status: 0` keyed on `data.outcome` —
     * never a 401, which force-logs-out the shipped app. `['custom.auth','AdminApiLog']`, the same
     * pair every sibling carries; `custom.auth` is NOT the gate (it admits a shopper's and a driver's
     * token), the controller's operator-first → `Manage Products` → store-predicate chain is.
     * `GET backorder-policy` shares neither method nor URI with any other admin route.
     *
     * The two POST doors beside it set the store default and promise/clear a product's date — the
     * write twins of `BackorderPolicyController::storeDefault`/`::promise`, gated by `Edit Products`,
     * reusing `BackorderPromises::rememberDefault`/`::rememberPromise`. Neither changes a product's
     * oversell permission: the default applies to future products only, and a promise is a date, not a
     * permission. The product id is a ROUTE parameter (`whereNumber`), never a body key — the writer
     * re-checks its store. Store from the principal; never a 401.
     */
    Route::get('backorder-policy', [\App\Http\Controllers\Api\BackorderPolicyApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::post('backorder-policy/default', [\App\Http\Controllers\Api\BackorderPolicyApiController::class, 'storeDefault'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::post('backorder-policy/products/{product}/promise', [\App\Http\Controllers\Api\BackorderPolicyApiController::class, 'promise'])
        ->whereNumber('product')
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * Phase 07 App Builder (Amendment 04, AB-04) — the merchant's App Studio project doors. The store
     * is resolved from the authenticated principal (`AdminApiStore::forPrincipal`), never from request
     * input; a non-User token is refused 200 `status:0` (never 401). `app-studio`, `app-studio/project`
     * and `app-studio/draft` each share method+URI with no other admin route.
     */
    Route::get('app-studio', [\App\Http\Controllers\Api\AppStudioApiController::class, 'show'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::post('app-studio/project', [\App\Http\Controllers\Api\AppStudioApiController::class, 'storeProject'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::post('app-studio/draft', [\App\Http\Controllers\Api\AppStudioApiController::class, 'saveDraft'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    // AB-06 — operator-only platform-wide App Studio ops overview (refuses every merchant principal).
    Route::get('app-studio/operator/overview', [\App\Http\Controllers\Api\AppStudioApiController::class, 'operatorOverview'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    /*
     * AB-06 — the SUPER ADMIN App Builder operations doors (operator-only, platform-wide). Each gates on
     * `UserPolicy::isOperator()` FIRST inside the handler (CLAUDE.md §1: `isAbleTo()` alone refuses the
     * operator); a merchant/customer/driver token passes `custom.auth` but is refused 200 `status:0`,
     * never 401. Template-version management, generator/queue health, job history + diagnostics, artifact
     * retention, audit history, and the server-side commercial-activation gate (OFF by default).
     */
    Route::get('app-studio/operator/template-versions', [\App\Http\Controllers\Api\AppStudioOperatorController::class, 'templateVersions'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::post('app-studio/operator/template-versions/{templateVersion}', [\App\Http\Controllers\Api\AppStudioOperatorController::class, 'setTemplateVersionStatus'])
        ->whereNumber('templateVersion')
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::get('app-studio/operator/health', [\App\Http\Controllers\Api\AppStudioOperatorController::class, 'health'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::get('app-studio/operator/jobs', [\App\Http\Controllers\Api\AppStudioOperatorController::class, 'jobs'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::get('app-studio/operator/artifacts', [\App\Http\Controllers\Api\AppStudioOperatorController::class, 'artifacts'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::get('app-studio/operator/audit', [\App\Http\Controllers\Api\AppStudioOperatorController::class, 'audit'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    // The commercial-activation gate: a READ of the state, and an ATTEMPT refused server-side while OFF.
    Route::get('app-studio/operator/commercial-activation', [\App\Http\Controllers\Api\AppStudioOperatorController::class, 'commercialStatus'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::post('app-studio/operator/commercial-activation', [\App\Http\Controllers\Api\AppStudioOperatorController::class, 'commercialActivate'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    // AB-04 v3 — the store's App Studio assets: list, and upload one (image or Firebase client file).
    // The file rides the multipart body; the store is resolved from the principal. No source/export here.
    Route::get('app-studio/assets', [\App\Http\Controllers\Api\AppStudioApiController::class, 'assets'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::post('app-studio/assets', [\App\Http\Controllers\Api\AppStudioApiController::class, 'uploadAsset'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    // AB-04 v4 — a SIMULATED validation preview of the saved draft (no generator, persists nothing).
    Route::get('app-studio/validate', [\App\Http\Controllers\Api\AppStudioApiController::class, 'validateDraft'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    // AB-04 v5 — the capability MENU (operator/template-defined features) merged with the merchant's
    // saved choices; READ ONLY (choices are saved through the draft-save door). No generator.
    Route::get('app-studio/capabilities', [\App\Http\Controllers\Api\AppStudioApiController::class, 'capabilities'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    /*
     * AB-04 v6 — the merchant generation workspace: ENQUEUE a build, read build history + one build's
     * state/events/checksums, and an INTERNAL authorized download of a verified artifact. The store is
     * resolved from the principal; the export id is a numeric ROUTE parameter authorised through the
     * caller's own project (a foreign id is a 200 `status:0` `not_found`, never 401). `generate` only
     * enqueues (a worker runs it); download is gated behind `app_studio.internal_download_enabled`
     * (DEFAULT OFF — source redistribution / commercial activation stay disabled) and re-verifies the
     * archive before streaming. No new financial semantics; no shell execution; no secret on any door.
     */
    Route::post('app-studio/generate', [\App\Http\Controllers\Api\AppStudioApiController::class, 'generate'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::get('app-studio/exports', [\App\Http\Controllers\Api\AppStudioApiController::class, 'exports'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::get('app-studio/exports/{export}/download', [\App\Http\Controllers\Api\AppStudioApiController::class, 'download'])
        ->where('export', '[0-9]{1,18}')
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::get('app-studio/exports/{export}', [\App\Http\Controllers\Api\AppStudioApiController::class, 'exportShow'])
        ->where('export', '[0-9]{1,18}')
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `PRICE-002` — THE STORE'S CONFIGURED PRICE LISTS, FROM THE ADMIN APP. READ ONLY.
     *
     * The web twin is `PriceListController::index` (`routes/web.php` `GET price-lists`), gated by
     * operator -> tenant owner -> `Manage Product`. This mirrors it onto the SAME reader
     * ({@see \App\Support\Commerce\PriceListDirectory::forStore()}): the store's per-product base
     * prices with their segment, market, priority and active flag, each name resolved through the
     * store's own catalogue. The store comes from the PRINCIPAL ({@see \App\Support\Api\AdminApiStore}),
     * never the request, and `price_lists` is in no `scoped_models` list, so the reader's own
     * `where('store_id', ...)` is the whole tenancy control. It writes nothing and re-prices nothing;
     * the pricing engine's `PriceListReader` does not read this door. A `unit_price` travels (a
     * merchant must see their price) but cannot be moved here. NEVER a 401: every refusal is HTTP 200
     * + `status: 0` keyed on `data.outcome`. `GET price-lists` shares neither method nor URI with any
     * other admin route.
     */
    Route::get('price-lists', [\App\Http\Controllers\Api\PriceListApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `PRICE-002` WRITE — CREATE / RE-PRICE / REMOVE A PRICE LIST ROW FROM THE ADMIN APP.
     *
     * The write twins of `PriceListController::store`/`update`/`destroy` (`routes/web.php`
     * `POST price-lists`, `PUT price-lists/{price_list}`, `DELETE price-lists/{price_list}`), onto the
     * SAME store-scoped writer ({@see \App\Support\Commerce\PriceListDirectory::create()}/`update()`/
     * `delete()`) and the web twin's own three ownership checks (product, segment, market all of the
     * caller's store). RENAME/RE-PRICE is `POST price-lists/{priceList}`, NOT `PUT`, per the admin-API
     * convention every sibling write follows (tax methods, warehouses); the id is the route segment,
     * never the body. `price_lists` is in no `scoped_models` list, so the writer's `where('store_id')`
     * is the whole tenancy control — a foreign or missing id writes nothing and comes back "not
     * found", never success. `custom.auth` is NOT the gate (it admits a shopper's and a driver's
     * token); the controller's operator → tenant-owner → `Manage Product` chain is. NEVER a 401:
     * every refusal is HTTP 200 + `status: 0` keyed on `data.outcome`. The `unit_price` is rounded to
     * 2 dp before storing and `market_id` is read with `has()` (present-but-empty clears the market;
     * absent leaves it) — both the web twin's documented money rules, carried verbatim.
     *
     * The create POST shares the `price-lists` PATH with the read GET (distinct METHOD), exactly as
     * the warehouse create door shares `warehouses` with its list; `price-lists/{priceList}` is a new
     * path carrying POST (rename) and DELETE (remove) under one declaration apiece.
     */
    Route::post('price-lists', [\App\Http\Controllers\Api\PriceListApiController::class, 'store'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::post('price-lists/{priceList}', [\App\Http\Controllers\Api\PriceListApiController::class, 'update'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::delete('price-lists/{priceList}', [\App\Http\Controllers\Api\PriceListApiController::class, 'destroy'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `PRICE-002(c)` — THE STORE'S MARKETS (PRICE-002'S FOURTH AXIS), FROM THE ADMIN APP. READ ONLY.
     *
     * The web twin is `StoreMarketController::index` (`routes/web.php` `GET store-markets`), gated by
     * operator -> tenant owner -> `Manage Product`. This mirrors it onto the SAME reader
     * ({@see \App\Support\Commerce\MarketDirectory::forStore()}): the store's markets (name, handle,
     * default and active flags) with the per-market count of price rows that target each. The store
     * comes from the PRINCIPAL ({@see \App\Support\Api\AdminApiStore}), never the request, and the
     * caller names no `market_id`; `store_markets` is in no `scoped_models` list, so the reader's own
     * `where('store_id', ...)` is the whole tenancy control. It writes nothing — it cannot create,
     * rename, (de)activate, re-default or delete a market. NEVER a 401: every refusal is HTTP 200 +
     * `status: 0` keyed on `data.outcome`. `GET store-markets` shares neither method nor URI with any
     * other admin route.
     */
    Route::get('store-markets', [\App\Http\Controllers\Api\StoreMarketApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `INV-002` / `INV-009` — THE STOCK-LEVELS CATALOGUE, FROM THE ADMIN APP. READ ONLY.
     *
     * The web twin is `InventoryController::index` (`routes/web.php` `GET inventory`), gated by
     * operator -> tenant owner -> `Manage Products`. This mirrors it onto the SAME engine
     * ({@see \App\Support\Commerce\InventoryFigures::forLine()} over
     * {@see \App\Support\Commerce\InventoryQuantities::forProduct()}): the store's whole catalogue,
     * paged, each product and variant carrying the three quantities (recorded / available / held /
     * over-committed / reserved / on-hand) in the SAME `StockHoldPayload::line()` shape the
     * `stock-holds` door emits, plus each product's backorder promise date. The store comes from the
     * PRINCIPAL ({@see \App\Support\Api\AdminApiStore}), never the request; `Product` is in no
     * `scoped_models` list, so the reader's `where('store_id', ...)` is the whole tenancy control.
     * It writes nothing — the stocktake and hold write surfaces stay with their own `Edit Products`
     * doors. NEVER a 401: every refusal is HTTP 200 + `status: 0` keyed on `data.outcome`. Distinct
     * from `stock-holds` (the held ledger / one named product), which it does not replace, and shares
     * neither method nor URI with any other admin route.
     */
    Route::get('inventory', [\App\Http\Controllers\Api\InventoryApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `INV-003` -- ONE PRODUCT'S STOCK-MOVEMENT HISTORY ON A PHONE, READ-ONLY.
     *
     * The admin-app twin of {@see \App\Http\Controllers\InventoryController::history()}: the
     * time-ordered answer to *"why is this 7 and not 9"* -- what orders TOOK and GAVE BACK
     * interleaved with what a person or an import SET, through the one reader
     * {@see \App\Support\Commerce\StockHistory::forProduct()}. It computes NO balance and NO total
     * (D-15), reports absence as absence (`records_available`), keeps movements and corrections
     * distinguishable, and passes the variant ids so a variant product's history is not empty. NO
     * MONEY travels; it writes nothing. The store comes from the PRINCIPAL
     * ({@see \App\Support\Api\AdminApiStore}); the product is read WITHOUT a store filter and its
     * `store_id` compared, so *"no such product"* and *"another store's product"* are different
     * sentences -- the `?product=` shape {@see \App\Http\Controllers\Api\StockHoldApiController}
     * already uses. NEVER a 401: every refusal is HTTP 200 + `status: 0` keyed on `data.outcome`.
     * A FLAT first segment (not `inventory/{product}/history`), so there is no placeholder to read as
     * an id and the parameterised-route census is unmoved.
     */
    Route::get('inventory-history', [\App\Http\Controllers\Api\InventoryApiController::class, 'history'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `SHIP-ZONES(a)` — THE STORE'S SHIPPING ZONES, FROM THE ADMIN APP. READ ONLY.
     *
     * The web twin is `ShippingZoneController::index` (`routes/web.php` `shipping-zone.index`), gated
     * by operator -> tenant owner -> `Manage Shipping Zone`. This mirrors it: the store's zones,
     * paged, each with its region (country/state names) and the NAMES of the methods attached. The
     * store comes from the PRINCIPAL ({@see \App\Support\Api\AdminApiStore}), never the request;
     * `ShippingZone` is in no `scoped_models` list, so the reader's `where('store_id', ...)` is the
     * whole tenancy control, and method names are confined through the store's own zone ids.
     * **NO MONEY travels on this door** — `shipping_methods.cost` is never read; a zone is a name, a
     * region and a list of method names, and the only figure is the method COUNT. It writes nothing
     * (create/rename/delete and the per-method charges stay with their own web handlers). NEVER a
     * 401: every refusal is HTTP 200 + `status: 0` keyed on `data.outcome`. Shares neither method nor
     * URI with any other admin route.
     */
    Route::get('shipping-zones', [\App\Http\Controllers\Api\ShippingZoneApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `MKT-007` — THE RECOVERY QUEUE, FROM THE ADMIN APP. READ ONLY.
     *
     * The web twin is `RecoveryQueueController::index` (`routes/web.php` `GET recovery-queue`),
     * gated by `Abandon Cart`. This mirrors it onto the SAME single tenant-scoped reader
     * ({@see \App\Models\MarketingRecoveryCandidate::forStore()}): the held abandoned baskets and
     * unfinished payments, each with the reason it was held, plus the two send-gate facts so the app
     * can state in words that nothing is chased. The store comes from the PRINCIPAL
     * ({@see \App\Support\Api\AdminApiStore}), never the request, and the model is in no
     * `scoped_models` list so the reader's `store_id` predicate is the whole tenancy control.
     *
     * NO SEND CONTROL. There is no POST here: the recovery ACTION stays the web panel's per-cart
     * click, exactly as the web screen surfaces none. `GET recovery-queue` shares neither method nor
     * URI with any other admin route. See {@see \App\Http\Controllers\Api\RecoveryQueueApiController}.
     */
    Route::get('recovery-queue', [\App\Http\Controllers\Api\RecoveryQueueApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `MKT-005(a)` — THE LOYALTY PROGRAMME, FROM THE ADMIN APP. READ ONLY.
     *
     * The web twin is `LoyaltyProgrammeController::index` (`routes/web.php` `GET marketing/loyalty`),
     * gated through `MarketingScreenAccess` on `Manage Loyalty`. This mirrors it onto the SAME single
     * authority ({@see \App\Support\Loyalty\LoyaltyProgramme::forStore()} for the rules and
     * {@see \App\Support\Loyalty\LoyaltyProgramme::summaryFor()} for the totals), computing nothing of
     * its own so the app, the web screen and a shopper's panel cannot disagree. The store comes from
     * the PRINCIPAL ({@see \App\Support\Api\AdminApiStore}), never the request, and this door takes no
     * id of any kind. **The authz has NO tenant-owner pass** — that absence is an owner decision the
     * web `MarketingScreenAccess` records and `SavedViewPolicy` pins, so this door mirrors it exactly
     * (operator-first then `Manage Loyalty`) rather than adding the `creatorId()` limb the
     * inventory/pricing/shipping doors carry. No point transaction and no per-shopper balance travels;
     * the only money figures are the merchant's own point value and the outstanding balance's value,
     * as the web screen shows them, quoted to the minor unit. It writes nothing (switch/rules/redeem
     * stay with their own web handlers). NEVER a 401: every refusal is HTTP 200 + `status: 0` keyed on
     * `data.outcome`. `GET loyalty-programme` shares neither method nor URI with any other admin route.
     * See {@see \App\Http\Controllers\Api\LoyaltyProgrammeApiController}.
     */
    Route::get('loyalty-programme', [\App\Http\Controllers\Api\LoyaltyProgrammeApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `MKT-005(a)` -- THE MERCHANT'S REFERRAL PROGRAMME, READ-ONLY, FOR THE SHIPPED ADMIN APP.
     *
     * The sibling of the loyalty door above, built the same way. The web twin is
     * `ReferralProgrammeController::index` (`routes/web.php` `GET marketing/referrals`), gated through
     * `MarketingScreenAccess` on `Manage Referrals`. This mirrors it onto the SAME single authority
     * ({@see \App\Support\Referrals\ReferralProgramme::summaryFor()}), computing nothing of its own.
     * The store comes from the PRINCIPAL ({@see \App\Support\Api\AdminApiStore}), never the request,
     * and this door takes no id of any kind. **The authz has NO tenant-owner pass** -- the same owner
     * decision the loyalty door records, so this mirrors it (operator-first then `Manage Referrals`).
     * READ ONLY: the rule lives in the vendored `affiliate_settings` and even the web screen only
     * reports it, so there is no writer. SUMMARY ONLY: unlike the web twin this door does NOT list the
     * reward ledger rows (money + customer-adjacent), the same scoping decision the loyalty door took;
     * the two money figures that DO travel (the payout threshold and the total granted) are quoted to
     * the minor unit as STRINGS. NEVER a 401: every refusal is HTTP 200 + `status: 0` keyed on
     * `data.outcome`. `GET referral-programme` shares neither method nor URI with any other admin
     * route. See {@see \App\Http\Controllers\Api\ReferralProgrammeApiController}.
     */
    Route::get('referral-programme', [\App\Http\Controllers\Api\ReferralProgrammeApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `MKT-camp(a)` -- THE MERCHANT'S MARKETING CAMPAIGNS, READ-ONLY, FOR THE SHIPPED ADMIN APP.
     *
     * The third of the marketing read doors, built like the loyalty and referral ones. The web twin
     * is `MarketingCampaignController::index` (`routes/web.php` `GET marketing/campaigns`), gated
     * through `MarketingScreenAccess` on `Manage Campaigns`. This mirrors it onto the SAME authority
     * ({@see \App\Support\Marketing\Campaigns::page()}) with the SAME status vocabulary
     * ({@see \App\Support\Marketing\CampaignStatus}). The store comes from the PRINCIPAL, never the
     * request, and this door takes no id. **The authz has NO tenant-owner pass** (the marketing owner
     * decision). **READ ONLY and load-bearing**: the app LISTS campaigns and their send counts; it
     * cannot compose, preview, schedule, SEND or cancel -- sending is consent-gated (`D8`) and stays
     * on the web composer. NO message body travels. NEVER a 401: every refusal is HTTP 200 +
     * `status: 0` keyed on `data.outcome`. See {@see \App\Http\Controllers\Api\MarketingCampaignApiController}.
     */
    Route::get('marketing-campaigns', [\App\Http\Controllers\Api\MarketingCampaignApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * SAAS-001 — the merchant's own subscription invoices, read-only, mirroring the web billing
     * screen (`routes/web.php` `GET subscription` list and `GET subscription/invoice/{number}`).
     * Two GET doors, identifier in the QUERY STRING (`subscription-invoice?number=`) like the rest
     * of the admin API, so no `{number}` path segment can collide with a store `{slug}/` pattern or
     * need slash-encoding. A GET writes nothing (`issueMissing: false`); the figures are read
     * verbatim from `SubscriptionInvoices` with its owner predicate intact. Neither URI is shared
     * with any other admin route. See {@see \App\Http\Controllers\Api\SubscriptionInvoiceApiController}.
     */
    Route::get('subscription-invoices', [\App\Http\Controllers\Api\SubscriptionInvoiceApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    Route::get('subscription-invoice', [\App\Http\Controllers\Api\SubscriptionInvoiceApiController::class, 'show'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * ORD-009 — the "needs follow-up" centre, read-only, mirroring the web follow-up screen
     * (`routes/web.php` `GET order-follow-up`, `OrderFollowUpController::index`). One GET: every order
     * waiting on the merchant with the REASON each one does, grouped by why, oldest first. The reason
     * authority is `App\Support\Orders\OrderFollowUp` — the same one the web screen renders — so no
     * age threshold and no `payment_status` normalisation is invented on this surface. Store from the
     * authenticated principal (`AdminApiStore::forPrincipal`), never request input; `Order` is in no
     * `scoped_models` list, so the handler's `where('store_id', …)` is the whole tenancy control. No
     * money travels: a reason is a fact about `delivered_status`/`return_status`. `GET order-follow-up`
     * shares neither method nor URI with any other admin route.
     * See {@see \App\Http\Controllers\Api\OrderFollowUpApiController}.
     */
    Route::get('order-follow-up', [\App\Http\Controllers\Api\OrderFollowUpApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `RET-02` — the return window. The web panel
     * (`routes/web.php` `POST return-policy.update`, `ReturnPolicySettingController::update`) WRITES
     * the figure; the GET door reads it and the POST door sets it, so the shipped Flutter app can both
     * show a merchant their configured window (and the reasons it can never bound) and change it. Store
     * from the principal, never the request body; no money travels: a window is a number of days and a
     * policy. Store-UNAWARE authorization on both verbs, mirroring the web twin's own
     * `StoreSettingsAccess::permits()` gate exactly, and the POST carries the web twin's own
     * `integer|min:0|max:365` validator. `GET`/`POST return-policy` share neither verb nor handler with
     * any other admin route.
     * See {@see \App\Http\Controllers\Api\ReturnPolicyApiController}.
     */
    Route::get('return-policy', [\App\Http\Controllers\Api\ReturnPolicyApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);
    Route::post('return-policy', [\App\Http\Controllers\Api\ReturnPolicyApiController::class, 'update'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `CHAN-001` — the sales-channel list, READ ONLY. The web panel
     * (`routes/web.php` `GET merchant/channels`, `MerchantChannelController::index`) renders the
     * channels, their sync state and the import ledger; every write stays there behind
     * `OperatorCatalogueWrite` (F206). This door reads the SAME `ChannelCatalogue`/`ChannelSyncLedger`/
     * `ExternalOrderImport` services and reuses `MerchantChannelAccess` whole for authz. No money:
     * a channel is a code, two switches, an authority and a sync tally. Store from the principal, no
     * `store_id`.
     */
    Route::get('sales-channels', [\App\Http\Controllers\Api\SalesChannelApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

    /*
     * `TAX-RATES` — the store's tax classes and their RATES, READ ONLY. The web panel exposes these
     * over two screens (`routes/web.php` `GET taxes` -> `TaxController::index` lists the classes,
     * `GET taxes/{tax}` -> `TaxController::show` lists one class's methods via `TaxMethodDataTable`);
     * the admin API exposed only the bare class names (`taxlist`) and never the rates. This door
     * reads both in one request, with the SAME store-scoped method query the web datatable uses. NO
     * money: a tax rate is a percentage, a policy parameter, not a currency amount. `Tax`/`TaxMethod`
     * are in no `scoped_models` list, so an explicit `store_id` from the principal is the whole
     * tenancy control; every write stays on the web panel. Store from the principal, no `store_id`.
     */
    Route::get('tax-rates', [\App\Http\Controllers\Api\TaxRateApiController::class, 'index'])
        ->middleware(['custom.auth', 'AdminApiLog']);

});






Route::post('/delivery-syria/status', [
    DeliverySyriaStatusController::class,
    'updateStatus'
])->middleware(['throttle:60,1']);










Route::post('{slug}/currency', [ApiController::class, 'currency'])->middleware(['custom.auth','APILog']);