<?php

namespace App\Http\Controllers;

use App\Models\{ActivityLog, ProductAttributeOption, ProductVariant, Store};
use App\Models\Utility;
use App\Support\Catalogue\CustomisationRefusalMessages;
use App\Support\Commerce\GuestBasketIdentity;
use App\Services\ProductCustomisations;
use App\Services\AbandonedMessageDispatch;
use App\Models\Cart;
use App\Models\{Customer, Product, User};
use App\Models\Coupon;
use App\Models\Plan;
use App\Models\ShippingZone;
use App\Models\TaxOption;
use App\Models\DeliveryAddress;
use App\Models\TaxMethod;
use App\Models\Shipping;
use App\Models\ShippingMethod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use App\Http\Controllers\Api\ApiController;
use Session;
use Illuminate\Support\Facades\Crypt;
use App\DataTables\AbandonCartDataTable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class CartController extends Controller
{
    public function cart_list_sidebar(Request $request, $storeSlug)
    {
        $store = getStore($storeSlug);
        if (empty($store)) {
            $return['status'] = false;
            $return['message'] = __('Something went wrong');
            $return['sub_total'] = 0;
            return response()->json($return);
        }
        $slug  = $store->slug;
        /*
         * `$admin &&` -- a store whose owner row is gone read `->plan_id` on null, which PHP 8
         * treats as a warning, so the sidebar silently showed no shipping row instead of saying
         * anything. Found by independent review of P4-F014's family.
         *
         * THIS SITE STILL HAS NO `type == 'admin'` TEST, and that is left alone on purpose: all
         * thirteen order writers DO test it, so for a store whose owner is not type `admin` the
         * shopper's sidebar shows a shipping row that no writer will charge. That is the same
         * quoted-versus-charged divergence class as P4-F014 through a different door, recorded as
         * **P4-F122**. Narrowing this read to match the writers is the right direction -- widening
         * the writers would start adding a delivery charge to live orders on stores that have none
         * today -- but either way it moves money on live stores and is not a drive-by change.
         */
        $admin = User::find($store->created_by);
        $plan  = $admin ? Plan::find($admin->plan_id) : null;
        if (!$request->shipping_price) {
            /*
             * F263 (2 of 4). STORE-SCOPED, THE SAME WAY `get_shipping_method()` BELOW ALREADY IS.
             *
             * This was a bare `ShippingMethod::find($request->method_id)`. `ShippingMethod` is not
             * in `config/tenancy.php`'s `scoped_models`, so no global scope adds a predicate, and
             * `method_id` is caller-supplied — so the sidebar applied ANY tenant's shipping cost,
             * at that tenant's figure, to this store's displayed total. That is a cross-tenant
             * READ of a merchant-controlled money column, and `cost` can legitimately be
             * negative (see the P01-COMMERCE-SEC-01 note on `get_shipping_method`), so the figure
             * shown to a shopper could be pulled down by another store's row.
             *
             * This path only DISPLAYS: `$request['shipping_final_price']` feeds the sidebar's
             * totals, and the payable is computed by `process-order` from `get_shipping_method`'s
             * already-scoped lookup. So poisoning a payable through this door is NOT claimed — the
             * defect fixed here is the cross-tenant read and the wrong number on the screen.
             *
             * A NULL `store_id` is still accepted, exactly as the sibling does: the column is
             * nullable and legacy rows may not carry it, and refusing those would hide a
             * merchant's OWN shipping method — a broken storefront rather than a fix. What is
             * refused is a method belonging to a DIFFERENT store.
             */
            $shippingMethod = ShippingMethod::where('id', $request->method_id)
                ->where(function ($q) use ($store) {
                    $q->where('store_id', $store->id ?? 0)->orWhereNull('store_id');
                })
                ->first();

            if ($shippingMethod) {
                $request['shipping_final_price'] = $shippingMethod->cost;
            } else {
                $request['shipping_final_price'] = 0;
            }
        } else {
            $request['shipping_final_price'] = $request->shipping_price ?? 0;
        }

        if (auth('customers')->guest()) {
            $response = Cart::cart_list_cookie($request->all(), $store->id);
            $response = json_decode(json_encode($response));
        } else {
            $request->merge(['customer_id' => auth('customers')->user()->id, 'store_id' => $store->id, 'slug' => $slug,'status' => true, 'order_type' => $request->order_type ?? '']);

            $api = new ApiController();
            $data = $api->cart_list($request, $storeSlug);
            $response = $data->getData();
        }

        $return['status'] = $response->status;
        $return['message'] = $response->message;
        $return['sub_total'] = 0;
        $tax_option = TaxOption::where('store_id', $store->id)
            ->pluck('value', 'name')->toArray();
        if ($response->status == 1) {
            $default_checkout_btn = 'off';

            /*
             * `PRICE-006` (owner ruling 2026-12-13) -- THE SHOPPER'S PRICE BREAKDOWN, COMPUTED ONCE
             * FOR ALL THREE CART SURFACES.
             *
             * This method is the ONLY render site of `cart-list`, `cart-list-sidebar` and
             * `checkout-cart-list` (grepped: three `view(...)` calls, all below, and no `@include`
             * of any of them anywhere), and the cart and checkout PAGES are both filled from here
             * by `get_cartlist()` in `front-theme.js`. So one call here is the whole cart journey,
             * and the three summaries cannot drift apart.
             *
             * THE SHIPPING FIGURE IS THE ONE THAT WENT INTO THE PAYABLE, not a second reading of
             * it, and it is read with the SAME cast both basket readers use:
             * `ApiController::cart_list()` (`$shipping_price = (float) ($request['shipping_final_price'] ?? 0)`)
             * and `Cart::cart_list_cookie()` (`(float) $shipping_price_1`, from an uncast
             * `$data['shipping_final_price'] ?? 0`). A row carrying 15.75 against a payable built
             * from 15 would make the breakdown fail to reconcile and withdraw itself, which is the
             * right behaviour for a real disagreement and the wrong behaviour for one this line
             * introduced.
             *
             * THIS LINE CARRIED `(float) (int)` UNTIL 2026-12-13, ON A COMMENT THAT WAS FALSE WHEN
             * IT WAS WRITTEN. It said both readers take `(int)` and that the cast was therefore
             * "mirrored rather than corrected". Both readers are `(float)`: the `#137` audit
             * REMOVED the `(int)` from them, and its account still sits 30 lines above one of them
             * (`app/Models/Cart.php`: *"`(int)` TRUNCATED THE CARRIAGE"*, measured on `cost =
             * '8.50'`). So the cast mirrored nothing and introduced the exact disagreement the
             * paragraph above says to avoid -- on a store with a fractional delivery charge the
             * payable kept the fraction, the shipping row lost it, `settle()` found a >= 0.005
             * disagreement and `unavailable()` fired, so ALL THREE cart panels rendered nothing.
             * Found by an independent review of this slice; nothing asserted it, because every
             * shipping fixture in its tests was a whole number and called the service directly.
             * `ShopperPriceBreakdownRendersTest::test_a_fractional_delivery_charge_still_gets_a_panel()`
             * now drives this line.
             *
             * AND THE SECOND CLAIM IN THAT COMMENT WAS WRONG TOO, so it is not restated: it said
             * `$request['shipping_final_price']` is "the SERVER's own resolution -- the block above
             * replaces any posted value". Only the FIRST branch of that block does
             * (`$shipping->shipping_cost` from a store-scoped row, floored). The second is
             * `$request['shipping_final_price'] = $request->shipping_price ?? 0;` -- verbatim
             * passthrough -- and it is the branch `get_cartlist()` takes whenever the page already
             * holds a shipping figure. That is not a hole: this path only DISPLAYS, to the poster's
             * own screen, the displayed total carried the same posted figure before this slice, and
             * `place_order` re-resolves and zeroes the field (`P01-SEC-14` F5). But a future reader
             * deciding whether to trust that input must not be told "server" where the code says
             * "caller" -- `get_shipping_method`'s two panel call sites ARE server-derived and the
             * distinction is theirs to keep.
             *
             * NULL WHERE THE PLAN HAS NO SHIPPING, which makes the service state that delivery is
             * calculated at checkout instead of printing a 0.00 shipping row on a store that will
             * never charge one.
             *
             * THE PAYABLE IS LEFT TO THE SERVICE, which takes the basket's own `total_sub_price` --
             * the figure `ApiController::place_order()` prices the order from and the figure the
             * checkout summary prints. Passing a figure assembled here would be a second payable.
             */
            $ssPriceBreakdown = \App\Services\Commerce\ShopperPriceExplanation::forBasket(
                $response->data,
                $store,
                (isset($plan) && $plan->shipping_method == 'on')
                    ? (float) ($request['shipping_final_price'] ?? 0)
                    : null
            );

            $return['cart_total_product'] = $response->data->cart_total_product;
            $return['html'] = view('front_end.pages.cart-list-sidebar', compact('slug', 'response', 'tax_option', 'store', 'ssPriceBreakdown'))->render();

            $return['checkout_html'] = view('front_end.pages.cart-list', compact('slug', 'response', 'tax_option', 'store', 'ssPriceBreakdown'))->render();
            $return['checkout_html_2'] = view('front_end.pages.checkout-cart-list', compact('slug', 'response', 'tax_option', 'store', 'default_checkout_btn', 'plan', 'ssPriceBreakdown'))->render();
            //$return['checkout_html_products'] = view('front_end.pages.checkout-product-list', compact('response', 'currency', 'currency_name', 'store'))->render();
            //$return['checkout_amounts'] = view('front_end.pages.checkout-amount', compact('response', 'currency', 'currency_name', 'store'))->render();
            if (module_is_active('SkipCart')) {
                $enable_skip_cart = Utility::GetValueByName('enable_skip_cart', $store->id);
                $checkout_setting = Utility::GetValueByName('skip_cart_checkout_setting', $store->id);
                if ((isset($checkout_setting) && $checkout_setting == 'sticky_cart') && $enable_skip_cart == 'on') {
                    //$return['sticky_product_list'] = view('skip-cart::theme.sticky-product-list', compact('response', 'currency', 'currency_name', 'store', 'slug'))->render();
                }
            }
            $return['sub_total'] =  $response->data->final_price ?? ($response->data->sub_total ?? 0);
        }
        return response()->json($return);
    }

    public function cart_remove(Request $request)
    {
        $slug = !empty($request->route('storeSlug')) ? $request->route('storeSlug') : '';
        $store = getStore($slug);

        /*
         * P4-F009, 2026-12-01: THIS ANSWERED `{"status":1}` FOR A SLUG THAT NAMES NO STORE.
         *
         * The finding's point is the ANSWER, not a crash: a caller was told a basket line had been
         * removed when no store was ever resolved, so it cannot tell "removed" from "there was
         * nothing to remove here". Driven before this guard: `{"status":1}`.
         *
         * Refused rather than silently succeeding, in the same envelope shape as
         * `cart_list_sidebar()`. The guest arm below deletes through the cart COOKIE and would
         * otherwise run whatever the slug said, which is the half that made the success envelope
         * look plausible.
         */
        if (empty($store)) {
            return response()->json([
                'status' => 0,
                'message' => __('Something went wrong'),
            ]);
        }

        if (auth('customers')->guest()) {
            $Carts = Cookie::get('cart');
            $cart = Cart::forGuestCookie($Carts)->where('product_id',$request->product_id)->where('variant_id',$request->variant_id)->delete();
            Cookie::queue('cart', $Carts, 1440);
        } else {
            // P1-SEC-24. The row is looked up THROUGH the caller's own basket: the id is the request's, cart ids are
            // sequential, and Cart is store-scoped, so without the customer predicate any logged-in customer could
            // delete any other customer's basket line in the store.
            $cart = Cart::forCustomer(auth('customers')->id())->where('id', $request->cart_id)->first();

            // activity log
            if ($cart && $store) {
                $ActivityLog = new ActivityLog();
                $ActivityLog->customer_id = $cart->customer_id ?? null;
                $ActivityLog->log_type = 'remove to cart';
                $ActivityLog->remark = json_encode(
                    [
                        'product' => $cart->product_id,
                        'variant' => $cart->variant_id,
                    ]
                );
                $ActivityLog->store_id = $store->id;
                $ActivityLog->save();
                $cart->delete();
            }
        }

        $return['status'] = 1;
        return response()->json($return);
    }

    public function cartClear(Request $request)
    {
        $slug = !empty($request->route('storeSlug')) ? $request->route('storeSlug') : '';
        
        if (auth('customers')->guest()) {
            $cartId = Cookie::get('cart');
            $cart = Cart::forGuestCookie($cartId)->delete();
            Cookie::queue('cart', $cartId, 1440);
        } else {
            $carts = Cart::where('customer_id', auth('customers')->id())->delete();
        }

        $return['status'] = 1;
        return response()->json($return);
    }

    public function change_cart(Request $request, $storeSlug)
    {
        $slug = !empty($storeSlug) ? $storeSlug : '';
        $store = getStore($slug);
        
        $cart_id = $request->cart_id;
        $quantity_type = $request->quantity_type;
        if (auth('customers')->guest()) {
            $Carts = Cookie::get('cart');
            

            $param = [
                'product_id' => $request->product_id,
                'variant_id' => $request->variant_id,
                'quantity_type' => $quantity_type,
            ];

            $request->merge($param);

            $response = Cart::cart_qty_cookie($request);
            return response()->json($response);
        } else {
            // P1-SEC-24. Looked up through the caller's own basket: the id is the request's, so an unknown or foreign id
            // was a null dereference (HTTP 500) and an existence oracle for cart ids in every store. (No cross-customer
            // WRITE: cart_qty re-resolves the principal and touches the caller's own row -- probed.)
            $Cart = Cart::forCustomer(auth('customers')->id())->where('id', $cart_id)->first();

            if (empty($Cart)) {
                return response()->json(['status' => 0, 'message' => __('Product not found.'), 'data' => ['message' => __('Product not found.')]]);
            }

            $param = [
                'customer_id' => $Cart->customer_id,
                'product_id' => $Cart->product_id,
                'variant_id' => $Cart->variant_id,
                'quantity_type' => $quantity_type,
                'slug' => $slug,

            ];

            $request->merge($param);

            $api = new ApiController();
            $data = $api->cart_qty($request, $slug);
            $response = $data->getData();

            return response()->json($response);
        }
    }

    public function product_cartlist(Request $request, $slug)
    {
        $slug = !empty($slug) ? $slug : '';
        $store = getStore($slug);

        /*
         * P4-F007, 2026-12-01: AN UNKNOWN SLUG REACHED THE REST OF THIS METHOD AND 500'd.
         *
         * `getStore()` answers null for a slug that names no store, and every statement below
         * assumes it did not -- the store predicate on the product lookup, the `store_id` written
         * onto the cart row, the activity log. Driven before this guard was added:
         * `POST /{unknown}/product_cart` answered **HTTP 500**.
         *
         * Refused in the shape this file already uses for the same condition in
         * `cart_list_sidebar()`: a JSON envelope the storefront's own script can read, never an
         * exception. `CartHandlersOnAnUnknownSlugTest` asserts the status AND that no `carts` row
         * is written -- an orphaned line for a store that does not exist would be worse than the
         * crash, because nothing can read it back.
         */
        if (empty($store)) {
            return Utility::error(['message' => __('Something went wrong')]);
        }

        $customer = auth('customers')->user();
        $customer_id = $customer->id ?? 0;

        /*
         * P4-F003 -- A SIGNED-IN SHOPPER MAY ONLY FILL A BASKET IN THEIR OWN STORE.
         *
         * This handler takes its tenant from the URL SLUG (`getStore($slug)` above) and its
         * principal from the `customers` session guard, and never compared the two. So a
         * shopper signed in at store B could POST `{storeA-slug}/product_cart` and persist a
         * `carts` row in store A carrying store B's `customer_id` -- plus an `activity_logs`
         * row -- and `PaymentController::processOrder()` then carries that foreign customer id
         * onto an order in store A. Cross-tenant ATTRIBUTION: an order in store A from a
         * customer who does not exist in store A.
         *
         * THE GLOBAL SCOPE DOES NOT STOP IT, and relying on it is the mistake CLAUDE.md names
         * outright. `Cart` and `Customer` are both allowlisted in `config/tenancy.php`, but a
         * shopper authenticates on the `customers` guard, which leaves the DEFAULT guard empty
         * -- `StoreScope::resolveTenant()` then resolves nothing and `null_tenant => 'open'`
         * adds NO predicate. And the slug is CALLER INPUT, so comparing the row's `store_id` to
         * it would compare the caller's own two values; what makes this a tenant check is that
         * one side is the PRINCIPAL.
         *
         * THE SAME COMPARISON THE SIBLING AND THE API TWINS ALREADY MAKE.
         * `WishlistController::product_wishlist()` carries it as a measured security fix, and
         * all four API cart entry points gate on `ApiController::resolveStoreCustomer()`. This
         * writer was the one surface nobody had posted as a customer of a different store --
         * the sibling authorization test drives only the `callApi(...)` paths.
         *
         * A NULL `store_id` IS TOLERATED, deliberately and for the sibling's stated reason:
         * `resolveStoreCustomer()`'s docblock records the legacy-row count as a measurement
         * still owed rather than a closed question, so narrowing it here would be a different
         * decision taken quietly.
         *
         * GUESTS ARE UNAFFECTED. `$customer` is null for a guest basket, which takes the
         * cookie-identified branch below and has no `store_id` to compare; the condition fires
         * only when somebody IS signed in.
         *
         * THE REFUSAL SHAPE IS `Utility::error()`, AND THE FIRST VERSION OF THIS FIX GOT IT WRONG
         * IN A WAY THAT HURT AN ORDINARY SHOPPER. It returned a bare
         * `response()->json(['status' => 0, 'message' => ...])`, copied from
         * `cart_list_sidebar()` -- A DIFFERENT ENDPOINT WITH A DIFFERENT CONSUMER -- and the
         * comment here claimed that envelope was what this route's client reads. It is not.
         * `public/assets/js/front-theme.js` dereferences `response.data.count` on the FIRST line
         * of its success handler, BEFORE it looks at `status`, so an envelope with no `data` key
         * threw a TypeError and aborted the handler: no toast, no count update, a dead button and
         * no explanation. The refused shopper is not a prober -- the `customers` cookie is
         * per-host and storefronts are path-prefixed (see the session note later in this file),
         * so somebody with an account at one store who browses another is signed in and now
         * correctly refused, and the refusal has to be legible to them.
         *
         * Every other refusal in this handler returns `Utility::error(['message' => ...])`, which
         * renders `{status, message, data: {message}}` -- the shape that JS reads, and the one
         * `BilingualCartCheckoutHarnessTest` already pins as `data.message`. Still HTTP 200,
         * still `status: 0`, no 401, nothing new for the Flutter client. Found by independent
         * review, not by me; the lesson is that "the route's own shape" means the shape THIS
         * route's consumer parses, not the shape of the nearest handler in the same file.
         */
        if (
            $customer
            && $customer->store_id !== null
            && (int) $customer->store_id !== (int) $store->id
        ) {
            return Utility::error(['message' => __('Something went wrong')]);
        }


        $product_id = $request->product_id;
        $variant_id = $request->variant_id ?? 0;

        // P01-SEC-14 F1. THE SOURCE OF THE NEGATIVE CART LINE, and the one writer with no
        // validation at all. `$request->qty ?? 0` took whatever was posted to the storefront web
        // route `{storeSlug?}/product_cart` (routes/customer.php) and wrote it to `carts.qty`
        // under the session customer's own id and this store -- exactly the rows the API order
        // writers price. MEASURED through those writers with a -5 row present: a basket worth
        // 1000.00 recorded `product_price` and `final_price` of 750.0, and the discounted
        // product's stock went UP from 20 to 25.
        //
        // The three order handlers and payment_sheet now refuse such a basket, but closing it
        // where it is written is what stops the row existing. An adversarial review of
        // P01-SEC-14 E traced this path; the API's own entry point (addtocart) was validated in
        // that commit and this one was missed.
        //
        // REFUSES rather than clamps, and nothing legitimate is refused: the storefront's own JS
        // already clamps to 1 before posting (public/assets/js/front-theme.js:275-278, and the
        // ProductQuickView module's view does the same), "remove" is a different endpoint with a
        // `quantity_type` of its own, and there is no weighed/decimal quantity anywhere in the
        // platform. So a non-positive value reaching here is not a client doing its job.
        $qty = $request->qty ?? 0;

        if (! is_numeric($qty) || (int) $qty < 1 || (float) $qty != (int) $qty) {
            Log::warning('product_cart: refused a non-positive or non-integer quantity', [
                'store_id' => $store->id ?? null,
                'customer_id' => $customer_id,
                'qty' => is_scalar($qty) ? (string) $qty : gettype($qty),
            ]);

            return Utility::error(['message' => __('Please choose a quantity of at least 1.')]);
        }

        $qty = (int) $qty;
        $size_data = '';
        $final_price = 0;
        $cart_count = 0;

        if (module_is_active('SizeGuideline')) {
            $size_data = $request->size_data ?? '';
        }
        $settings = Utility::Setting($store->id);

        $product = Product::find($product_id);
        if (empty($product)) {
            return Utility::error(['message' => __('Product not found.')]);
        }

        /*
         * P01-COMMERCE-SEC-01. THE PRODUCT MUST BELONG TO THIS STORE.
         *
         * `Product::find()` adds NO predicate for anybody. Product is not in
         * config/tenancy.php's `scoped_models`, so StoreScope::isActiveFor() short-circuits for it
         * -- not for a customer, not for a guest, not for the operator. So this route accepted ANY
         * tenant's product id and wrote it into THIS store's cart.
         *
         * MEASURED end to end, through these routes alone and with no account:
         *   POST /{storeA}/product_cart  with product_id = <a store-B product>, qty 7
         *     -> HTTP 200, "added successfully", carts row product_id=<B's>, store_id=<A's>
         *   POST /{storeA}/get-payment-paiementpro   (a legitimate return)
         *     -> store B's products.product_stock 90 -> 83
         *
         * Two anonymous requests drain another merchant's inventory, and on CinetPay, Easebuzz and
         * PaiementPro -- which verify no payment at all -- without paying for anything. The
         * gateway-return loops cannot catch it: they decrement whatever product_id the cart row
         * holds, and the row looks entirely ordinary by then.
         *
         * This is the same defect family as the S19 cross-tenant stock drain, and the same lesson:
         * a `customer_id` sweep cannot find it, because the attacker-controlled identifier is the
         * PRODUCT id. See the P01-SEC-14 F1 note above -- closing it where the row is WRITTEN is
         * what stops the row existing, and it is the only place one change covers every reader.
         *
         * Only a PROVABLE mismatch is refused. A product whose own `store_id` is null is left
         * alone: the column is nullable, and refusing those would break a storefront rather than
         * fix one, which is a defect of its own.
         */
        if (!empty($product->store_id) && !empty($store->id) && (int) $product->store_id !== (int) $store->id) {
            Log::warning('product_cart: refused a product belonging to another store', [
                'store_id' => $store->id,
                'product_store_id' => $product->store_id,
                'product_id' => $product_id,
                'customer_id' => $customer_id,
            ]);

            return Utility::error(['message' => __('Product not found.')]);
        }

        /*
         * `PRD-003` — A PERSONALISATION THE SHOP WOULD REFUSE NEVER BECOMES A BASKET LINE.
         *
         *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
         *
         * THE GATE IS HERE, IN THE WRITER, AND NOT ONLY ON THE FORM THAT COLLECTS THE ANSWERS.
         * `ProductPersonalisationController` renders a real form and shows a sentence beside each
         * refused field, but it is not the only door into this method: `front-theme.js`'s
         * attribute-driven button posts here from the product page and from every product card in
         * the shop, and `complement.add` forwards here too. A `required` customisation field whose
         * rule lived in the form would therefore be required only for the shopper who used the
         * form — which is to say not required at all, and a merchant who marked an engraving
         * mandatory would receive orders with no engraving and no indication that anything was
         * missing.
         *
         * ONE JUDGEMENT, TWO PRESENTATIONS. `ProductCustomisations::judge()` is the same call the
         * door makes, writing nothing; this arm turns its first reason into the one sentence this
         * method's JSON envelope has room for, so even the AJAX toast says what to do.
         *
         * INERT WHERE THE FEATURE DOES NOT APPLY, which is every store that has not used it and
         * every environment whose migration has not run: `judge()` answers `[]` when the tables
         * are absent and `[]` for a product that offers no fields, and the ordinary button posts
         * no `customisation` key at all — so for them this is `[] === []` and the behaviour is
         * byte-for-byte what it was. `CartCustomisationLineTest` asserts that direction as
         * well as the refusals.
         *
         * THE STORE IS `$store->id` FROM `getStore($slug)` ABOVE AND THE PRODUCT IS THIS METHOD'S
         * OWN STORE-CHECKED `$product`, never `$request->product_id` again: re-reading the input
         * here would judge one product's fields while the row written below belongs to another.
         */
        $ssCustomisationAnswers = ProductCustomisations::postedAnswers($request->input('customisation'));
        $ssCustomisationErrors = ProductCustomisations::judge($store->id, $product->id, $ssCustomisationAnswers);

        if ($ssCustomisationErrors !== []) {
            Log::warning('product_cart: refused an unacceptable product personalisation', [
                'store_id' => $store->id,
                'product_id' => $product->id,
                'customer_id' => $customer_id,
                'reasons' => array_values($ssCustomisationErrors),
            ]);

            return Utility::error([
                'message' => CustomisationRefusalMessages::first(
                    $ssCustomisationErrors,
                    ProductCustomisations::forProduct($store->id, $product->id)
                ),
            ]);
        }

        if (!$customer) {
            if (!empty($variant_id) || $variant_id != 0) {
                $ProductVariant = ProductVariant::where('id', $variant_id)
                    ->where('product_id', $product_id)
                    ->first();
                if (empty($ProductVariant)) {
                    return Utility::error(['message' => __('Product not found.')]);
                }
                $product->setAttribute('variantId', $variant_id);
                $variationOptions = explode(',', $ProductVariant->variation_option);
                $variant_enable = in_array('enabled', $variationOptions);
                if($variant_enable == false){
                    return Utility::error(['message' => __('Product variant is not available.')]);
                }
                $variant_stock_status = in_array('manage_stock', $variationOptions);
                if ($variant_stock_status == true) {
                    $stock = !empty($ProductVariant->stock) ? $ProductVariant->stock : 0;
                    if ((isset($settings['out_of_stock_threshold']) && ($stock <= $settings['out_of_stock_threshold']) && $ProductVariant->stock_order_status == 'not_allow') || ($ProductVariant->stock_status == 'out_of_stock')) {
                        return Utility::error(['message' => __('Product has out of stock.')]);
                    }
                } else {
                    $stock = !empty($ProductVariant->stock) ? $ProductVariant->stock : ($product->product_stock ?? 0);
                    if (isset($settings['out_of_stock_threshold']) && ($stock <= $settings['out_of_stock_threshold']) && $product->stock_order_status == 'not_allow') {
                        return Utility::error(['message' => __('Product has out of stock.')]);
                    }
                }
    
                $final_price = floatval($product->final_price) * floatval($qty);
            } else {
                if (module_is_active('SizeGuideline')) {
                    if ($product->variant_product == 1) {
                        $ProductVariant = ProductVariant::find($variant_id);
                        if (empty($ProductVariant)) {
                            return Utility::error(['message' => __('Product not found.')]);
                        }
                        $product->setAttribute('variantId', $variant_id);
                        $var_stock = !empty($ProductVariant->stock) ? $ProductVariant->stock : ($product->product_stock ?? 0);
                        if(!$size_data)
                        {
                            if (empty($variant_id) || $variant_id == 0) {
                                return Utility::error(['message' => __('Please Select a variant in a product.')]);
                            } else if ((isset($settings['out_of_stock_threshold']) && ($var_stock <= $settings['out_of_stock_threshold']) && $ProductVariant->stock_order_status == 'not_allow') || ($ProductVariant->stock_status == 'out_of_stock')) {
                                return Utility::error(['message' => __('Product has out of stock.')]);
                            }
                        }
                    } else {
                        if ((isset($settings['out_of_stock_threshold']) && ($product->product_stock <= $settings['out_of_stock_threshold']) && $product->stock_order_status == 'not_allow') || ($product->track_stock == 0 && $product->stock_status == 'out_of_stock')) {
                            return Utility::error(['message' => __('Product has out of stock.')]);
                        }
                    }
                    if($size_data)
                    {
                        $request_value = [
                            'qty' => $qty,
                            'varint' => $variant_id ?? '',
                            'product_id' => $product->id,
                            'size_data' => $size_data ?? '',
                        ];
                        $size_price = \Workdo\SizeGuideline\app\Models\SizeGuideline::Size_Product_price($product, $request_value, $store);
                        $final_price = floatval($size_price['final_price'] ?? $product->final_price) * floatval($qty);
                    }else{
                        $final_price = floatval($product->final_price) * floatval($qty);
                    }
                }else{
                    if ($product->variant_product == 1) {
                        if (empty($variant_id) || $variant_id == 0) {
                            return Utility::error(['message' => __('Please Select a variant in a product.')]);
                        }
                    } else {
                        if ((isset($settings['out_of_stock_threshold']) && ($product->product_stock <= $settings['out_of_stock_threshold']) && $product->stock_order_status == 'not_allow') || ($product->track_stock == 0 && $product->stock_status == 'out_of_stock')) {
                            return Utility::error(['message' => __('Product has out of stock.')]);
                        }
                    }
                    $final_price = floatval($product->final_price) * floatval($qty);
                }
            }

            /*
             * P4-F004. THE BASKET THIS REQUEST IS ABOUT, NOT THE SESSION THIS REQUEST IS IN.
             *
             * This was `session()->getId()`. Every READER of a guest basket keys it on the `cart`
             * cookie (`cart_remove`:135, `cartClear`:170, `change_cart`:189,
             * `Cart::cart_list_cookie`:243, `PaymentService`, the gateway return handlers,
             * `CustomerLoginController`'s sign-in migration) -- only this writer keyed it on the
             * session id, and then overwrote the cookie with it where it is queued below.
             *
             * A session lives 120 minutes (`config/session.php`); the cookie below is queued for
             * 1440. So for twenty-two hours of every day the cookie outlives the session that
             * minted its value, and the first add after the id turned over created a row under an
             * identifier no earlier row carried AND renamed the basket to it: every line already
             * in that basket became unreadable, unbuyable and undeletable at once. To the shopper,
             * adding an item emptied their basket; to the merchant it is an abandoned basket the
             * shopper did not abandon.
             */
            $session_id = GuestBasketIdentity::forRequest();
            $cart = Cart::forGuestCookie($session_id)
                ->where('product_id', $request->product_id)
                ->where('variant_id', $variant_id)
                ->where('store_id', $store->id)
                ->first();
                
        } else{

            if ($product->variant_product == 1) {
                /*
                 * PAIRED TO THIS PRODUCT. P01-COMMERCE-SEC-03 FOLLOW-UP.
                 *
                 * This was `ProductVariant::find($request->variant_id)`. The product above IS
                 * store-scoped (P01-COMMERCE-SEC-01) -- but `ProductVariant` carries no StoreScope
                 * and is not in config/tenancy.php's `scoped_models`, so SCOPING THE PRODUCT DOES
                 * NOT SCOPE THE VARIANT: `find()` reached any tenant's variant row, it came back
                 * non-empty, and `$cart->variant_id` was written from it. The guest arm at :277 has
                 * been paired since P01-COMMERCE-SEC-01; this authenticated twin was not, which is
                 * the web counterpart of the `addtocart` defect recorded as S36-1.
                 *
                 * It also mattered for AVAILABILITY once the checkout writers began refusing such
                 * baskets: a shopper could poison their own cart here and then be unable to check
                 * out at all.
                 */
                $ProductVariant = ProductVariant::where('id', $request->variant_id)
                    ->where('product_id', $request->product_id)
                    ->first();
                if (empty($ProductVariant)) {
                    return Utility::error(['message' => __('Please Select a variant in a product.')], __('Please Select a variant in a product.'));
                }
                $variant_id = isset($ProductVariant->id) ? $ProductVariant->id : $request->variant_id;

                $product->setAttribute('variantId', $variant_id);
                $variationOptions = explode(',', $ProductVariant->variation_option);
                $variant_enable = in_array('enabled', $variationOptions);
                if($variant_enable == false){
                    return Utility::error(['message' => __('Product variant is not available.')]);
                }
                $variant_stock_status = in_array('manage_stock', $variationOptions);
                if ($variant_stock_status == true) {
                    $stock = !empty($ProductVariant->stock) ? $ProductVariant->stock : 0;
                    if ((isset($settings['out_of_stock_threshold']) && ($stock <= $settings['out_of_stock_threshold']) && $ProductVariant->stock_order_status == 'not_allow') || ($ProductVariant->stock_status == 'out_of_stock')) {
                        return Utility::error(['message' => __('Product has out of stock.')]);
                    }
                } else {
                    $stock = !empty($ProductVariant->stock) ? $ProductVariant->stock : ($product->product_stock ?? 0);
                    if (isset($settings['out_of_stock_threshold']) && ($stock <= $settings['out_of_stock_threshold']) && $product->stock_order_status == 'not_allow') {
                        return Utility::error(['message' => __('Product has out of stock.')]);
                    }
                }
            } else {
                if(module_is_active('PreOrder') && isset($customer)){
                    $pre_order_detail = \Workdo\PreOrder\app\Models\PreOrder::where('store_id', $store->id)->first();
                    $pre_order_setting = \Workdo\PreOrder\app\Models\PreOrderSetting::where('product_id', $product->id)->where('status', 1)->where('store_id', $store->id)->first();
                    if(isset($pre_order_setting) && isset($pre_order_detail) && $pre_order_detail->enable_pre_order == 'on'){
                        if ($pre_order_setting->qty <= 0) {
                            return Utility::error(['message' => __('Product has out of stock.')], __('Product has out of stock.'));
                        }
                    }
                }else{
                    if (($product->product_stock <= $settings['out_of_stock_threshold'] && $product->stock_order_status == 'not_allow') || ($product->track_stock == 0 && $product->stock_status == 'out_of_stock')) {
                        return Utility::error(['message' => __('Product has out of stock.')], __('Product has out of stock.'));
                    }
                }
            }
            $final_price = floatval($product->final_price) * floatval($request->qty);

            if (module_is_active('SizeGuideline') && isset($request->size_data)) {
                $cart = Cart::where('customer_id', $customer_id)
                    ->where('product_id', $request->product_id)
                    ->where('variant_id', $variant_id)
                    ->where('size_data', $request->size_data)
                    ->where('store_id', $store->id)
                    ->first();
            }else{
                $cart = Cart::where('customer_id', $customer_id)
                    ->where('product_id', $request->product_id)
                    ->where('variant_id', $variant_id)
                    ->where('store_id', $store->id)
                    ->first();
            }

            /*
         * PLACED ABOVE THE ACTIVITY LOG, not beside the cart write. An adversarial authz review
         * pointed out that the first version of this gate sat after `$ActivityLog->save()`, so a
         * refused add still left a row claiming "add to cart" with the variant that was rejected --
         * and that the API twin has the opposite order. Not money, not stock, not cross-tenant;
         * corrected because an audit trail of refused actions is worse than no row at all.
         *
         * (And the first attempt at this move put the block in `cart_remove()` instead, because
         * "the first // activity log in the file" is not the same thing as "this method's". Caught
         * by reading the result rather than trusting the edit.)
         */
        /*
         * AND THE PAIR ABOUT TO BE PERSISTED IS VALIDATED ONCE, FOR EVERY ARM.
         * P01-COMMERCE-SEC-03 FOLLOW-UP -- the same gate ApiController::addtocart received, for
         * the same reason: this method resolves `$variant_id` in three places (:277 paired, :306
         * unpaired inside the SizeGuideline module arm, :362 paired by the change above) and the
         * plain-product arm validates no variant at all, so a stray id reached the row verbatim.
         * One gate before the write makes the stored row sound regardless of which arm produced
         * the value, including the module arm no test in this repository can exercise.
         *
         * `product_id`, not `store_id`: `product_variants.store_id` is nullable, and the
         * store-scoped `$product` lookup above has already settled the tenancy.
         */
        if (!empty($variant_id) && (int) $variant_id !== 0) {
            $variantBelongsToProduct = ProductVariant::where('id', $variant_id)
                ->where('product_id', $request->product_id)
                ->exists();

            if (! $variantBelongsToProduct) {
                return Utility::error(
                    ['message' => __('Please Select a variant in a product.')],
                    __('Please Select a variant in a product.')
                );
            }
        }

        // activity log
            $ActivityLog = new ActivityLog();
            $ActivityLog->customer_id = $customer_id;
            $ActivityLog->log_type = 'add to cart';
            $ActivityLog->remark = json_encode(
                [
                    'product' => $request->product_id,
                    'variant' => $variant_id,
                ]
            );
            $ActivityLog->store_id = $store->id;
            $ActivityLog->save();
        }

        /*
         * `PRD-003` — TWO DIFFERENT PERSONALISATIONS ARE TWO DIFFERENT LINES.
         *
         * Every arm above looks a line up on `(customer|cookie, product, variant, store)`, so a
         * mug engraved «Omar» would have merged into the line holding one engraved «Ali»: the
         * quantity would read 2 and `ProductCustomisations::put()`'s `updateOrCreate` on
         * `(cart_id, customisation_id)` would replace «Ali» with «Omar». The shopper pays for two
         * and receives two of the second, having been shown nothing at all.
         *
         * NOT A NEW BASKET CONCEPT — the one this file already uses. The `SizeGuideline` arm a few
         * lines above adds `size_data` to its own lookup for exactly this reason, so two sizes are
         * two lines. `lineCarries()` carries the whole argument, including why it fails towards a
         * NEW line and answers "merge as before" for every product that offers no fields.
         *
         * PLACED HERE, at the one point all three arms converge, rather than inside each of them:
         * the guest arm, the module arm and the authenticated arm each resolve `$cart`
         * differently, and a rule repeated three times is a rule that will be right in two places.
         */
        if (! empty($cart)
            && ! ProductCustomisations::lineCarries($store->id, $product->id, $cart->id, $ssCustomisationAnswers)
        ) {
            $cart = null;
        }

        if (empty($cart)) {
            $cart = new Cart();
        } else {
            $final_price += $cart->price;
            $qty = $cart->qty + $qty;
        }

        $cart->customer_id    = $customer_id;
        $cart->product_id     = $request->product_id;
        $cart->variant_id     = !empty($variant_id) ? $variant_id : 0;
        $cart->qty            = $qty;
        $cart->price          = $final_price;
        if ($customer && module_is_active('SizeGuideline') && isset($request->size_data)) {
            $cart->size_data  = !empty($request->size_data) ? $request->size_data : '';
        }
        if ($customer && module_is_active('PreOrder') && isset($request->order_type)) {
            $cart->order_type = !empty($request->order_type) ? $request->order_type : '';
        }
        if (!$customer){
            $cart->cookie_session_id   = $session_id;
        }
        $cart->store_id       = $store->id;

        /*
         * `J8` / `GAP-288` — THE PRODUCT'S NAME, COPIED ONTO THE ROW SO A LATER DELIST CAN BE NAMED.
         *
         * `$product` is this method's own store-checked lookup above, never request input. THIS
         * writer's admission rule is the nullable-tolerant provable-mismatch one, so a product whose
         * own `store_id` is NULL reaches this line — and `CartProductSnapshot::forWrite()` requires
         * EQUALITY, so such a product gets NO snapshot and its stale line keeps the nameless
         * message. Deliberate, and its own test case: a new field does not have to inherit an
         * accepted residual.
         *
         * SPREAD, NOT ASSIGNED, so `save()` cannot reference a column that is absent in production.
         */
        foreach (\App\Support\Commerce\CartProductSnapshot::forWrite($product, $store->id) as $ssColumn => $ssValue) {
            $cart->{$ssColumn} = $ssValue;
        }

        $cart->save();

        /*
         * `PRD-003` — AND THE ANSWERS ARE WRITTEN AGAINST THE LINE THAT WAS JUST SAVED.
         *
         * AFTER `save()` BECAUSE THE PIVOT IS KEYED ON `carts.id`, which a new line does not have
         * until then. `ProductCustomisations::record()` re-runs the same judgement the gate above
         * already passed — one rule set, `decide()` — so it cannot store something the gate would
         * have refused, and it writes through Eloquent (`updateOrCreate`), which flushes the model
         * cache a raw builder write would leave stale.
         *
         * THE RETURN IS NOT INSPECTED, AND THAT IS NOT CARELESSNESS: there is nothing left for it
         * to report. Any refusal has already returned above, and a `stored` count of 0 is the
         * correct outcome for a product with no fields and for a basket whose answers were all
         * optional and blank. Checking it here would mean this method deciding a second time.
         */
        ProductCustomisations::record($store->id, $product->id, $cart->id, $ssCustomisationAnswers);

        if (!$customer) {
            /*
             * THE BADGE COUNTS THIS STORE, which the lookup and the write above already do and
             * this line did not. `Cart` is allowlisted in `config/tenancy.php`, but
             * `null_tenant => 'open'` means the global scope adds NO predicate for an anonymous
             * guest -- so an unscoped count here answered with the shopper's lines in EVERY store
             * that shares the cookie (`config/session.php`'s path is `/`, and storefronts are
             * path-prefixed on one host). A shopper who had visited store B saw B's lines in
             * store A's basket badge.
             *
             * Pre-existing -- the session id spanned stores within a session too -- but the fix
             * above makes the identifier last the cookie's 24 hours instead of the session's two,
             * so the window grows and it is closed here. Found by the independent review of this
             * change, which also noted the shape: for a signed-in MERCHANT browsing a storefront
             * the scope DOES resolve and narrow this line, so the control worked for one
             * principal and not for another.
             */
            $cart_count = Cart::forGuestCookie($session_id)->where('store_id', $store->id)->count();
            Cookie::queue('cart', $session_id, 1440);
        } else {
            $cart_count = Cart::where('customer_id', $customer_id)->where('store_id', $store->id)->count();
        }
        if (!empty($cart_count)) {
            return Utility::success(['message' => __(':product added successfully.', ['product' => $product->name]), 'count' => $cart_count]);
        } else {
            return Utility::error(['message' => __('Cart is empty.'), 'count' => $cart_count]);
        }
    }

    public function get_shipping_method(Request $request, $slug)
    {
        $store = getStore($slug);

        /*
         * P4-F013(b), THE SIBLINGS. The census in `CartStoreResolutionClusterTest` enumerates
         * every handler in this file that calls `getStore()`, and finds SEVEN. These two were
         * the members nobody had posted an unknown slug to, which is the same way F-SEC-09
         * survived F-SEC-08 in `WishlistController`: the fix goes to the method under review and
         * the siblings that return no HTML are not looked at.
         *
         * IT SAID "FOUR" AND KEYED ON THE PARAMETER SPELLING UNTIL INDEPENDENT REVIEW. Filtering
         * on a `$slug` parameter made it blind to `cart_list_sidebar($storeSlug)`,
         * `change_cart($storeSlug)` and `cart_remove()`, which reads `route('storeSlug')` and
         * has no slug parameter at all -- three handlers in this same file, outside a population
         * whose entire purpose was to be exhaustive. None was an open hole, so the cost was
         * ratchet quality rather than product, but a new handler in either spelling would have
         * joined the family silently. Cite the census, not this figure.
         *
         * Same stack, same group in `routes/customer.php`, same shape: `getStore($slug)` is
         * null for a slug no store carries, and the dereference follows with no guard. The
         * census is a ratchet, so a fifth handler added without a guard fails rather than
         * joining them silently.
         */
        if (empty($store)) {
            return response()->json([
                'status' => 0,
                'message' => __('Something went wrong'),
            ]);
        }

        /*
         * P01-COMMERCE-SEC-01. STORE-SCOPED. This was `ShippingMethod::find($request->method_id)`
         * -- no store predicate, and ShippingMethod is NOT in config/tenancy.php's scoped_models,
         * so the global scope adds none either. `method_id` is caller-supplied at BOTH legs of a
         * checkout, so any shopper could apply ANY tenant's shipping method, at that tenant's
         * cost, to their own order.
         *
         * `cost` is a merchant-controlled string column written with no validation by
         * ShippingMethodController::update(), so a merchant can publish a NEGATIVE one. MEASURED,
         * before this change: posting only `method_id=<store B's 'Local pickup', cost '-50'>` to
         * {slug}/process-order produced a SERVER-COMPUTED checkout state carrying
         * shipping_final_price '-50' and cartlist_final_price 50.0 -- the payable -- and the
         * following gateway return, posting no money fields at all, wrote an order with
         * product_price 100.0 and final_price 50.0. For AuthorizeNet the same figure is the amount
         * captured from the card (GuardsGatewayReturn::serverPayableAmount()).
         *
         * This is why the gateway-return guards could not see it: the state really was the
         * server's. The server had computed a poisoned figure one leg earlier.
         *
         * A NULL store_id is still accepted. The column is nullable and legacy rows may not carry
         * it; refusing those would hide a merchant's own shipping method, which is a broken
         * storefront rather than a fix. What is refused is a method belonging to a DIFFERENT store.
         */
        $shippingMethods = ShippingMethod::where('id', $request->method_id)
            ->where(function ($q) use ($store) {
                $q->where('store_id', $store->id ?? 0)->orWhereNull('store_id');
            })
            ->first();
        if (auth('customers')->guest()) {
            $response = Cart::cart_list_cookie($request->all(), $store->id);
            $response = json_decode(json_encode($response));
        } else {
            /*
             * GAP-243 / P3-F116 — THE ADDRESS MUST BE THE AUTHENTICATED SHOPPER'S OWN.
             *
             * This was `DeliveryAddress::find($request->billing_address_id)`: a liveness check on
             * an id the caller chose, not an identity check. `DeliveryAddress` is NOT in
             * `config/tenancy.php`'s `scoped_models` and carries no scope, so EVERY address row in
             * the database answered -- another shopper's in this store, or another tenant's
             * customer's. The three merged values then feed `cart_list()`, which selects the
             * merchant's tax methods BY JURISDICTION, so the quote's tax block reads the foreign
             * row's country/state/city back out.
             *
             * Found by the independent review of the API fix (GAP-235,
             * `ApiController::apply_coupon:5447`), which went looking for the same statement
             * elsewhere: this is it, byte-for-byte, on the web storefront.
             *
             * THE PREDICATE IS THE CUSTOMER, NOT THE STORE. This statement is inside the `else` arm
             * of `auth('customers')->guest()`, so a Customer is on the guard by construction -- the
             * next line already dereferences `auth('customers')->user()->id` to key `cart_list()`,
             * which is the identity the quote is computed for. A `store_id` predicate would be
             * weaker: `delivery_addresses.store_id` is nullable, and a NEIGHBOUR IN THE SAME STORE
             * is this store's row, so a store predicate admits it. Same shape as
             * `ApiController::update_address()`/`delete_address()`.
             *
             * Only the lookup changes: the merge, and everything after it, is untouched, so a
             * client sending its own address id is unaffected. Pinned by
             * `StorefrontShippingMethodAddressTenancyTest` (cross-tenant, same-store neighbour, and
             * the shopper's own address as the control).
             */
            $address = DeliveryAddress::where('id', $request->billing_address_id)
                ->where('customer_id', auth('customers')->user()->id)
                ->first();
            if ($address) {
                $parms['billing_info']['delivery_country'] = $address->country_id;
                $parms['billing_info']['delivery_state'] = $address->state_id;
                $parms['billing_info']['delivery_city'] = $address->city_id;
                $request->merge($parms);
            }
            $request->merge(['customer_id' => auth('customers')->user()->id, 'store_id' => $store->id, 'slug' => $slug]);
            $api = new ApiController();
            $data = $api->cart_list($request, $slug);
            $response = $data->getData();
        }
        \Session::put('shipping_method', '1');
        if (!empty($shippingMethods)) {
            /*
             * `GAP-262` / `P04-P8-02` — THE ARM IS CHOSEN BY THE METHOD'S IDENTITY, NOT BY ITS NAME.
             * =========================================================================================
             *
             * This read `$shipp_name = $shippingMethods->method_name` and compared it against three
             * hardcoded ENGLISH literals, with an `else` that set the cost to **0**. `method_name` is
             * free text the merchant types into the zone form's tags input (no `in:` rule on
             * `ShippingZoneController::store`), so a method the merchant named themselves SHIPPED
             * FREE and the merchant absorbed the carrier's cost on every such order.
             *
             * MEASURED on one row, same `cost`, same zone, same jurisdiction, the name the only
             * variable: `'Local pickup'` -> `shipping_final_price` **"$25.00"**;
             * `'استلام من المتجر'` — the Arabic for the same thing — -> **"$0.00"**. On a product whose
             * premise is bilingual operation, naming your own method in your own language IS the
             * trigger.
             *
             * `ShippingMethodKind::of()` answers from `shipping_methods.method_type`, a stable
             * non-display column, and falls back to a deterministic READ-TIME map over the four
             * names the platform itself has ever written. So a declared method is priced correctly
             * under ANY name, in either language, and every row that exists today — none of which
             * carries an identity — reaches exactly the arm it reaches now.
             *
             * **WHAT THE DEFAULT ARM COSTS IS NOT CHANGED HERE, AND THAT IS DELIBERATE.** Charging
             * for a method that ships free today is a live, shopper-visible price change — owner
             * decision **I13** (`docs/development/OWNER-DECISION-PACKAGE.md`), unanswered. This is
             * the switch I13 flips: the `default` below, and its twin in
             * `Api\ApiController::delivery_charge()`, which charges the method's own `cost` for the
             * same row. That divergence is pinned and unchanged.
             *
             * `$shipp_name` IS GONE, and its absence was measured rather than assumed. A first draft
             * of this note said it was "kept because the payload publishes it further down"; a grep
             * of the whole file found THREE occurrences, all inside this comment and the assignment
             * itself, so the variable was dead. The method name this endpoint's payload does carry
             * (`$return['shipping_method']`, in `get_shipping_data()`) is the whole ROW, assigned
             * from its own lookup, and nothing here feeds it.
             *
             * Pinned by `ShippingMethodKindIdentityTest` (the identity routes every arm under an
             * Arabic name) and by `ShippingAndTaxReconciliationTest`'s two GAP-262 cases (nothing is
             * priced differently), which must stay green together.
             */
            $ssMethodKind = \App\Support\Shipping\ShippingMethodKind::of($shippingMethods);


if ($ssMethodKind === \App\Support\Shipping\ShippingMethodKind::DELIVERY_SYRIA) {
    $totalWeight = 0;
foreach ($response->data->product_list as $item) {
    /*
     * P4-F077. STORE-SCOPED. This was a bare `Product::find($item->product_id)`.
     *
     * `Product` is absent from config/tenancy.php's scoped_models, so StoreScope adds no
     * predicate for any principal, and a `carts` row CAN name another tenant's product --
     * ForeignProductCartChainTest records that the poisoned row survives the refusal that
     * stops it being ordered, and both cart readers keep it in the priced basket. So this
     * sum weighed another merchant's catalogue and this method's own
     * P01-COMMERCE-SEC-01 note explains why that is money: the figure becomes
     * cartlist_final_price, the payable.
     *
     * MEASURED before this predicate: a store-A basket of one 1kg own line plus one
     * 10kg foreign line quoted 55.00 where the store's own basket is 5.00.
     *
     * A foreign line is SKIPPED, not 500ed -- the remaining lines still get a quote, which
     * is what a shopper with one bad row should see. The decision itself lives in
     * CartLineProduct::ofStore() so this quote and Api\ApiController::delivery_charge
     * cannot drift. Pinned by ShippingQuoteForeignProductTest, controls included.
     */
    $product = \App\Support\Commerce\CartLineProduct::ofStore($item->product_id, $store->id ?? null);
    if ($product === null) {
        continue;
    }

    // التعديل هنا: استخدام 'product_weight' بدلاً من 'weight'
    $itemWeight = ($product->product_weight > 0) ? $product->product_weight : 1;

    // حساب الوزن الإجمالي
    $totalWeight += ($itemWeight * $item->qty);
}
    /*
     * P4-F081, 2026-12-01: a `\Log::info("DEBUG SHIPPING: …")` stood here and ran on EVERY
     * shipping quote -- from the cart, from the checkout, and on every address change. Removed.
     *
     * It is a log-CONTENT question and not a noise one: `CLAUDE.md` records that
     * `storage/logs/api-*.log` is known to hold plaintext credentials and that a reviewer is told
     * not to read it, so commerce figures written beside them add to a pile a human may not open.
     * `tests/Unit/Commerce/NoDebugLoggingOnCommercePathsTest` is why it does not come back -- a
     * statement left behind by a debugging session is the one kind re-added by the next one.
     */
    // حساب التكلفة النهائية وتسميتها لتطابق ما يستخدمه النظام
    $shipping_final_price = $totalWeight * $shippingMethods->cost;
    
    // تعريف المتغير الذي يسبب الخطأ في السطر 469 لضمان عدم حدوث Undefined variable
    $cost_totle = $shipping_final_price; 
    
    $total_shipping_price = $shipping_final_price;
}
            elseif ($ssMethodKind === \App\Support\Shipping\ShippingMethodKind::FLAT_RATE) {
                if ($shippingMethods->calculation_type == 1) {
                    $cost_totle = Cart::calculateFlatRateShippingAmount($shippingMethods, $shippingMethods->cost, $response->data->product_list, $store->id ?? null);
                    $shipping_final_price =  $cost_totle;
                    $total_shipping_price = $cost_totle;
                } else {
                    $cost_totle = Cart::calculateFlatRateShippingAmount($shippingMethods, $shippingMethods->cost, $response->data->product_list, $store->id ?? null);
                    $shipping_final_price =  $cost_totle;
                    $total_shipping_price = $cost_totle;
                }
            } elseif ($ssMethodKind === \App\Support\Shipping\ShippingMethodKind::LOCAL_PICKUP) {
                $cost_totle = $shipping_final_price =  $shippingMethods->cost;
                $total_shipping_price = $shipping_final_price;
            } else {
                /*
                 * `GAP-262` — THE DEFAULT ARM, AND THE ONE SWITCH OWNER DECISION **I13** FLIPS.
                 *
                 * Reached by a method declared `free_shipping` — for which **0 is correct**, and
                 * which is why this arm is not simply wrong — and by one whose kind is UNKNOWN: no
                 * declared identity and a name the platform never wrote. For that second case this
                 * zero is the defect `GAP-262` records, and changing it is a live price change the
                 * standing rules reserve to the owner. The storefront API's twin
                 * (`Api\ApiController::delivery_charge()`) already charges the method's own `cost`
                 * here; the two doors' disagreement about the same row is pinned by
                 * `ShippingAndTaxReconciliationTest::test_the_two_shipping_doors_disagree_about_an_unrecognised_method_name`.
                 */
                $cost_totle = $shipping_final_price =  0;

                $total_shipping_price = $shipping_final_price;
            }

            /*
             * P01-COMMERCE-SEC-01. A SHIPPING CHARGE IS NEVER NEGATIVE.
             *
             * Every branch above multiplies or copies `$shippingMethods->cost`, which is a
             * merchant-controlled string column written with no validation. A negative one does
             * not merely zero the shipping -- it is SUBTRACTED from the payable, because
             * PaymentController::prepareFinalRequestData() folds the delivery price into
             * `cartlist_final_price` and Cart::cart_list_cookie() adds it into `total_sub_price`.
             * So a negative charge is a discount on the goods, and on the card capture.
             *
             * The floor is applied here rather than at the six call sites because this method is
             * the single chokepoint they all share: PaymentController::processShipping() at
             * initiation, the five gateway returns, and PaymentController::getProductStatus().
             * It cannot refuse a legitimate charge, since no legitimate charge is below zero.
             */
            foreach (['cost_totle', 'shipping_final_price', 'total_shipping_price'] as $moneyVar) {
                if (isset($$moneyVar) && is_numeric($$moneyVar) && $$moneyVar < 0) {
                    $$moneyVar = 0;
                }
            }

            /*
             * P4-F077, SECOND AND THIRD SITES. The classification below decides whether the
             * carriage is zeroed -- it is only zeroed when EVERY line is digital -- so an
             * unscoped `Product::find()` here let another tenant's product decide this store's
             * shipping charge, in the direction the shopper notices.
             *
             * MEASURED before this predicate: a store-A basket holding nothing but this store's
             * own download, plus one row naming store B's physical product, was charged 25.00
             * where the store's own basket ships free. The foreign line was counted into
             * `$product_digital_not_id` and defeated the test.
             *
             * `$products_datas->product_type` was also dereferenced with no null guard, while the
             * weight branch above guarded it -- two readings of the same lookup in one method.
             * `CartLineProduct::ofStore()` answers null for both a foreign and a missing row and
             * the line is skipped, which is how the API twin already behaves.
             */
            $product_digital_id = $product_digital_not_id = [];
            foreach ($response->data->product_list as $item) {
                $products_datas = \App\Support\Commerce\CartLineProduct::ofStore($item->product_id, $store->id ?? null);
                if ($products_datas === null) {
                    continue;
                }
                if ($products_datas->product_type == 'digital') {
                    $product_digital_id[] = $products_datas->id;
                } else {
                    $product_digital_not_id[] = $products_datas->id;
                }
            }

            if (count($product_digital_id) > 0 && count($product_digital_not_id) == 0) {
                $total_shipping_price = 0;
                $shipping_final_price = 0;
            }
            $price = $cost_totle;
            $total_price = $total_shipping_price;

            if (module_is_active('FreeShippingPopup')) {
                $admin          = User::find($store->created_by);
                $plan           = Plan::find($admin->plan_id);
                $adminSetting   = getAdminAllSetting($store->created_by, $store->id);
                if (isset($plan->modules) && strpos($plan->modules, 'FreeShippingPopup') !== false) {
                    if (isset($adminSetting['free_shipping_popup_enabled']) && $adminSetting['free_shipping_popup_enabled'] == 'on' && isset($adminSetting['free_shipping_apply_price']) && ($response->data->total_sub_price ?? 0) >= $adminSetting['free_shipping_apply_price']) {
                        $return['shipping_final_price'] = 0;
                        $return['shipping_total_price'] = currency_format_with_sym(($response->data->total_sub_price ?? 0), $store->id);
                        $return['total_sub_price'] = ($response->data->total_sub_price ?? 0);
                    } else {
                        $return['shipping_final_price'] = $shipping_final_price ?? 0;
                        $return['shipping_total_price'] = currency_format_with_sym(($response->data->total_sub_price ?? 0) + $total_shipping_price, $store->id);
                        $return['total_sub_price'] = ($response->data->total_sub_price ?? 0) + $shipping_final_price;
                    }
                } else {
                    $return['shipping_final_price'] = $shipping_final_price ?? 0;
                    $return['shipping_total_price'] = currency_format_with_sym(($response->data->total_sub_price ?? 0) + $total_shipping_price, $store->id);
                    $return['total_sub_price'] = ($response->data->total_sub_price ?? 0) + $shipping_final_price;
                }
            } else {
                $return['shipping_final_price'] = $shipping_final_price ?? 0;
                $return['shipping_total_price'] = currency_format_with_sym(($response->data->total_sub_price ?? 0) + $total_shipping_price, $store->id);
                $return['total_sub_price'] = ($response->data->total_sub_price ?? 0) + $shipping_final_price;
            }

            $return['cart_total_product'] = $response->data->cart_total_product ?? null;
            $return['cart_total_qty'] = $response->data->cart_total_qty ?? null;
            $return['original_price'] = $response->data->original_price ?? 0;
            // $return['total_final_price'] = $response->data->total_final_price ?? 0;
            $return['total_final_price'] = $total_shipping_price ?? 0;
            $return['final_price'] = $response->data->final_price ?? 0;
            $return['total_coupon_price'] = $response->data->total_coupon_price ?? 0;
            $return['total_coupon_price_with_currency'] = currency_format_with_sym(($response->data->total_coupon_price ?? 0), $store->id);
            $return['tax_id_value'] = $response->data->tax_id ?? null;
            $return['final_tax_price'] = $response->data->total_tax_price ?? 0;
            $return['tax_price'] =($response->data->total_tax_price ?? 0);
            /*
             * `#137` AUDIT, 2026-12-04 -- `shipping_final_price` IS A DISPLAY STRING FROM HERE ON,
             * AND SEVEN ORDER WRITERS WERE READING IT AS MONEY.
             * =====================================================================================
             *
             * This line OVERWRITES the numeric value with `currency_format_with_sym()`, whose
             * defaults are a pre-position `$`, so an unconfigured store yields `"$25.00"`. The
             * numeric carriage is published separately, two lines above, as `total_final_price`.
             *
             * `PaymentController::processShipping()` and `PaymentService::getProductStatus()` read
             * `total_final_price` and are correct. SEVEN gateway-return writers read THIS key into
             * `orders.delivery_price` -- `AuthorizeNetPaymnetController`, `PayUPaymentController`,
             * `NMIPayController`, `KhaltiPaymnetController`, `EasebuzzController`,
             * `PaiementProPaymentController`, `CinetPayController` -- and `orders.delivery_price`
             * is cast `'float'`. MEASURED: `(float) "$25.00"` is **0.0**, and
             * `(float) "1,250.50<symbol>"` is **1.0**. Laravel applies no SET-side cast for
             * `'float'`, so the string sits in the attribute bag and the in-request read-back is
             * the coerced number -- which is what `OrderFinancialService::createForOrder()` and
             * `OrderPriceComponents::productPriceFor()` both consume.
             *
             * WHAT IT COST on a 245.00 capture with 25.00 of carriage and 22.00 of tax:
             * `orders.delivery_price` 0.00, `orders.product_price` 223.00 against a real net
             * merchandise of 198.00, `store_order_financials.shipping_amount` 0.00, and
             * `gross_profit` inflated by exactly the freight -- the merchant's finance screen books
             * carriage as product profit. Then
             * `RefundIntegrityService::refundEntitlementLimit()` takes its whole-order shipping
             * component from `orders.delivery_price`, so a full refund returned **0.00 of
             * shipping** on an order that paid 25.00.
             *
             * WHY NO GUARD FIRED. `OrderPriceComponents::amount()` throws on a formatted string --
             * *"A currency-formatted string must never reach an order component"* -- but it is
             * handed `$order->delivery_price` AFTER the get-cast, i.e. a clean `0.0`. The guard was
             * already strict and never saw a string, so the repair is at the READ and not there.
             * And `OrderTotalReconciler::reconcile()` cannot see it by construction, because
             * `product_price` is written as the residual
             * `final_price - tax_price - delivery_price + coupon_price`: a corrupt
             * `delivery_price` is absorbed and the row still reconciles. A test resting on the
             * reconciler passes on a corrupt row, so it must not be the oracle here.
             *
             * NO HISTORICAL ROW IS REWRITTEN. The owner's ruling of 2026-12-03 is explicit --
             * *"Do not rewrite historical financial records, captured amounts, VAT disclosures or
             * refunds automatically. Prepare a read-only impact assessment and a separately
             * authorized remediation proposal."* The writers are corrected going forward; the
             * assessment is `docs/development/phase-4/PHASE-04-SHIPPING-COMPONENT-FIDELITY.md`.
             *
             * THIS KEY IS NOT RENAMED, deliberately. The shipped Flutter client and the storefront
             * sidebar both read `shipping_final_price` expecting the formatted string, so renaming
             * it is a public-contract change the owner reserves. The repair is that money readers
             * read the money key.
             *
             * Pinned by `Tests\Feature\Commerce\ShippingComponentFidelityTest`.
             */
            // $return['shipping_final_price'] = currency_format_with_sym(($response->data->total_final_price ?? 0), $store->id);
            $return['shipping_final_price'] = currency_format_with_sym(($total_shipping_price ?? 0), $store->id);
            $return['final_tax_price_with_currency'] = currency_format_with_sym(($response->data->total_tax_price ?? 0), $store->id);
            $return['sub_total'] = currency_format_with_sym(($response->data->total_final_price ?? 0), $store->id);
            /*
             * `PRICE-006` (owner ruling 2026-12-13) -- THE BREAKDOWN IS RE-RENDERED BY THE SERVER
             * ON EVERY SHIPPING CHANGE, AND THAT IS NOT OPTIONAL.
             *
             * `getshippingdata()` in `public/assets/js/front-theme.js` does NOT re-render
             * `checkout_html_2`: it rewrites `.subtotal`, `.shipping_final_price`,
             * `.shipping_total_price`, `.final_tax_price`, `.discount_amount_currency` and
             * `.final_amount_currency` in place. So a breakdown rendered once when the checkout
             * column was built would keep stating the OLD delivery charge and the OLD total beside
             * a total the shopper has just watched change -- the precise divergence the ruling's
             * *"must reconcile with the actual checkout charge"* forbids, and one that looks like
             * a pricing mistake rather than a stale panel.
             *
             * So this arm hands back the panel built from the figures it is about to publish, and
             * the script swaps the slot. `ShopperPriceExplanation` reconciles the rows against
             * that payable itself: where this method's branches publish a pair the rows cannot
             * account for, the service returns no rows and the slot goes EMPTY -- the shopper
             * keeps the server's total with no breakdown, rather than a breakdown of a different
             * basket. That is why no branch of this method needs to be audited for which of its
             * several `shipping_total_price` expressions applies.
             */
            $return['price_breakdown_html'] = view('front_end.partials.price-breakdown', [
                'ssPriceBreakdown' => \App\Services\Commerce\ShopperPriceExplanation::forBasket(
                    $response->data,
                    $store,
                    (float) ($return['total_final_price'] ?? 0),
                    (float) ($return['total_sub_price'] ?? 0)
                ),
            ])->render();
            $return['message'] = 'Add Shipping success';
            return response()->json($return);
        } else {
            /* P4-F077, the same classification on the no-method arm. See the note on the first
               copy above; both arms are driven by `ShippingQuoteForeignProductTest`. */
            $product_digital_id = $product_digital_not_id = [];
            foreach ($response->data->product_list as $item) {
                $products_datas = \App\Support\Commerce\CartLineProduct::ofStore($item->product_id, $store->id ?? null);
                if ($products_datas === null) {
                    continue;
                }
                if ($products_datas->product_type == 'digital') {
                    $product_digital_id[] = $products_datas->id;
                } else {
                    $product_digital_not_id[] = $products_datas->id;
                }
            }

            if (count($product_digital_id) > 0 && count($product_digital_not_id) == 0) {
                $total_shipping_price = 0;
                $shipping_final_price = 0;
            }
            $return['shipping_final_price'] = $shipping_final_price ?? 0;
            $return['cart_total_product'] = $response->data->cart_total_product ?? null;
            $return['cart_total_qty'] = $response->data->cart_total_qty ?? null;
            $return['original_price'] = $response->data->original_price ?? 0;
            // $return['total_final_price'] = $response->data->total_final_price ?? 0;
            $return['total_final_price'] = $total_shipping_price ?? 0;
            $return['final_price'] = $response->data->final_price ?? 0;
            $return['total_coupon_price'] = $response->data->total_coupon_price ?? 0;
            $return['total_coupon_price_with_currency'] = currency_format_with_sym(($response->data->total_coupon_price ?? 0), $store->id);
            $return['total_sub_price'] = $response->data->total_sub_price ?? 0;
            $return['tax_id_value'] = $response->data->total_tax_id ?? null;
            $return['shipping_total_price'] = currency_format_with_sym(($response->data->total_sub_price ?? 0), $store->id);
            $return['final_tax_price'] = $response->data->total_tax_price ?? 0;
            $return['tax_price'] =($response->data->total_tax_price ?? 0);
            /* `#137` 2026-12-04: `shipping_final_price` is a DISPLAY STRING from here on, and the numeric
               carriage is `total_final_price` two lines above. The full account, the measurement and the
               list of the seven order writers that were reading the wrong one are on the identical pair in
               this method's other arm -- deliberately not restated, because a duplicated figure that
               nothing checks is how eleven docblocks in `app/` came to carry a stale one. */
            // $return['shipping_final_price'] = currency_format_with_sym(($response->data->total_final_price ?? 0), $store->id);
            $return['shipping_final_price'] = currency_format_with_sym(($total_shipping_price ?? 0), $store->id);
            $return['final_tax_price_with_currency'] = currency_format_with_sym(($response->data->total_tax_price ?? 0), $store->id);
            $return['sub_total'] = currency_format_with_sym(($response->data->total_final_price ?? 0), $store->id);
            /*
             * `PRICE-006` (owner ruling 2026-12-13) -- THE BREAKDOWN IS RE-RENDERED BY THE SERVER
             * ON EVERY SHIPPING CHANGE, AND THAT IS NOT OPTIONAL.
             *
             * `getshippingdata()` in `public/assets/js/front-theme.js` does NOT re-render
             * `checkout_html_2`: it rewrites `.subtotal`, `.shipping_final_price`,
             * `.shipping_total_price`, `.final_tax_price`, `.discount_amount_currency` and
             * `.final_amount_currency` in place. So a breakdown rendered once when the checkout
             * column was built would keep stating the OLD delivery charge and the OLD total beside
             * a total the shopper has just watched change -- the precise divergence the ruling's
             * *"must reconcile with the actual checkout charge"* forbids, and one that looks like
             * a pricing mistake rather than a stale panel.
             *
             * So this arm hands back the panel built from the figures it is about to publish, and
             * the script swaps the slot. `ShopperPriceExplanation` reconciles the rows against
             * that payable itself: where this method's branches publish a pair the rows cannot
             * account for, the service returns no rows and the slot goes EMPTY -- the shopper
             * keeps the server's total with no breakdown, rather than a breakdown of a different
             * basket. That is why no branch of this method needs to be audited for which of its
             * several `shipping_total_price` expressions applies.
             */
            $return['price_breakdown_html'] = view('front_end.partials.price-breakdown', [
                'ssPriceBreakdown' => \App\Services\Commerce\ShopperPriceExplanation::forBasket(
                    $response->data,
                    $store,
                    (float) ($return['total_final_price'] ?? 0),
                    (float) ($return['total_sub_price'] ?? 0)
                ),
            ])->render();
            $return['message'] = __('Add Shipping success');
            return response()->json($return);
        }
    }

    public function get_shipping_data(Request $request, $slug)
    {
        $totalCouponAmount = $request['total_coupon_amount'];
        /*
         * P4-F013(c) -- A DEAD UNSCOPED `Product::find($Products)` WAS DELETED HERE, not scoped,
         * AND SO WAS THE `$Products = $request['product_id']` THAT FED IT -- on a second pass,
         * because the first deletion left its own input assigned and unread. A dead read's
         * argument is part of the dead read: removing the call and keeping the variable leaves
         * exactly the shape that was deleted, one line earlier, for the next person to copy.
         * Measured before removing it: one occurrence of `$Products` in this handler, the
         * assignment itself. Found by independent review of the deletion.
         *
         * The row it fetched was never read: `$Product` was assigned on this line and appears
         * nowhere else in the handler. Scoping it would have left a store-predicated query whose
         * result is still discarded; deleting it removes the hazard outright.
         *
         * AND THE HAZARD WAS NEVER THE READ. It is that the next person who needs a product in
         * this handler copies the nearest line, and the nearest line had no predicate -- the
         * reasoning already written against `get_shipping_method()`'s own scoped lookup a few
         * hundred lines above. Found by independent review of the P4-F013 fix, which scoped the
         * live sibling in `get_tax_data()` and left this one standing.
         */

        $store = getStore($slug);

        /*
         * P4-F013(b), THE SIBLINGS. The census in `CartStoreResolutionClusterTest` enumerates
         * every handler in this file that calls `getStore()`, and finds SEVEN. These two were
         * the members nobody had posted an unknown slug to, which is the same way F-SEC-09
         * survived F-SEC-08 in `WishlistController`: the fix goes to the method under review and
         * the siblings that return no HTML are not looked at.
         *
         * IT SAID "FOUR" AND KEYED ON THE PARAMETER SPELLING UNTIL INDEPENDENT REVIEW. Filtering
         * on a `$slug` parameter made it blind to `cart_list_sidebar($storeSlug)`,
         * `change_cart($storeSlug)` and `cart_remove()`, which reads `route('storeSlug')` and
         * has no slug parameter at all -- three handlers in this same file, outside a population
         * whose entire purpose was to be exhaustive. None was an open hole, so the cost was
         * ratchet quality rather than product, but a new handler in either spelling would have
         * joined the family silently. Cite the census, not this figure.
         *
         * Same stack, same group in `routes/customer.php`, same shape: `getStore($slug)` is
         * null for a slug no store carries, and the dereference follows with no guard. The
         * census is a ratchet, so a fifth handler added without a guard fails rather than
         * joining them silently.
         */
        if (empty($store)) {
            return response()->json([
                'status' => 0,
                'message' => __('Something went wrong'),
            ]);
        }

        $CURRENCY = \App\Support\Money\OrderCurrencyStamp::configuredSymbolFor((int) $store->id) ?? \App\Support\Money\OrderCurrencyStamp::DEFAULT_SYMBOL; // GAP-278: was symbolFor(), whose Utility::GetValueByName falls through on a miss to Utility::Setting, which IGNORES its store-id argument when Auth::check() is true -- so a store with no symbol row served the NEIGHBOUR's symbol to a merchant holding that neighbour's panel session. configuredSymbolFor() is the same scoped-raw-query remedy as configuredCodeFor() and DocumentDirection::ownRow(); symbolFor() is untouched because five ORDER writers stamp orders.currency_symbol from it. GAP-143: the name this read has no default in Utility::Setting, so the field was null for every store StoreController did not create. Kept to ONE line: P01-OBSERVABILITY-INVENTORY.md is line-keyed into this file, so reflowing it shifts rows -- run docs/development/phase-1/tools/resync-observability-inventory.py --write after any edit here. (The two line numbers this note used to quote were stale before P4-F013 touched the file and are replaced by the tool reference: cite the METHOD or the tool, never a line.) Full reasoning in Gap143ShippingTaxOrderTotalsTest and Gap278ConfiguredSymbolReaderTest.
        $code = trim($request->coupon_code);
        // P01-SEC-14 C4: portable exact-code match. See Coupon::findByExactCode.
        $coupon = Coupon::findByExactCode($code, fn ($query) => $query->where('store_id', $store->id));
        $user = User::where('id', $store->created_by)->first();
        if ($user) {
            $plan = Plan::find($user->plan_id);
        }
        if ($plan->shipping_method == 'on') {
            if (auth('customers')->user()) {
                $request->merge(['customer_id' => auth('customers')->user()->id, 'store_id' => $store->id, 'slug' => $slug]);
                $api = new ApiController();
                $data = $api->cart_list($request, $slug);
                $response = $data->getData();
                $sub_total = $response->data->sub_total;

                $Delivery_Address = DeliveryAddress::where('customer_id', auth('customers')->user()->id)->where('store_id', $store->id)->first();

                if ($Delivery_Address == "") {
                    $country = $request->countryId;
                    $state_id = $request->stateId;

                    $Shipping_zone = ShippingZone::where('store_id', $store->id)->where('country_id', $country)->where('state_id', $state_id)->first();
                } else {
                    $User_address = $request['address_id'] ?? $request['billing_addres_id'];
                    $Delivery_Address = DeliveryAddress::where('id', $User_address)->where('customer_id', auth('customers')->user()->id)->where('store_id', $store->id)->first();
                    $country = !empty($Delivery_Address->country_id) ? $Delivery_Address->country_id : '';
                    $state_id = !empty($Delivery_Address->state_id) ? $Delivery_Address->state_id : '';

                    /*
                     * GAP-144 / P4-F021 [2026-11-25]: `$Address = DeliveryAddress::find($User_address);`
                     * stood here -- UNSCOPED, on the same id the scoped read two lines above had
                     * already resolved, and assigned to a variable **nothing in this method ever
                     * read**. It is the leftover of the GAP-243 fix: the scoped version was added
                     * and the old statement was not deleted. Harmless as it stood, and removed
                     * rather than scoped because the risk was never the read -- it is that the next
                     * person to need an address here copies the line that has no predicate.
                     */
                    $Shipping_zone = ShippingZone::where('store_id', $store->id)->where('country_id', $country)->where('state_id', $state_id)->first();
                }
                if(empty($Shipping_zone)){
                    $Shipping_zone = ShippingZone::where('store_id', $store->id)->where('country_id', $country)->whereNull('state_id')->first();
                }
                $shipping_requires = ShippingMethod::freeShipping();
                if (!empty($Shipping_zone)) {
                    $methods = ShippingMethod::where('zone_id', $Shipping_zone->id)->where('store_id', $store->id)->get();
                    $shippingMethods = [];
                    $freeShippingMethod = null;
                    foreach ($methods as $method) {
                        if ($method->shipping_requires == '1' || $method->shipping_requires == '3' || $method->shipping_requires == '4') {
                            if ($method->method_name == "Free shipping") {
                                if ($sub_total >= $method->cost) {
                                    $freeShippingMethod = $method;
                                }
                            } else {
                                $shippingMethods[] = $method;
                            }
                        } elseif ($method->shipping_requires == '2' || $method->shipping_requires == '5') {
                            if ($method->method_name == "Free shipping") {
                                if (!empty($coupon)) {
                                    if ($sub_total >= $method->cost) {
                                        $freeShippingMethod = $method;
                                    }
                                }
                            } else {
                                $shippingMethods[] = $method;
                            }
                        } else {
                            $shippingMethods[] = $method;
                        }
                    }
                    if ($freeShippingMethod !== null) {
                        $shippingMethods = [$freeShippingMethod];
                    }
                } else {
                    $Shipping_zone = ShippingZone::where('store_id', $store->id)
                        ->where(function ($query) {
                            $query->where('country_id', '')
                                ->orWhereNull('country_id');
                        })
                        ->where(function ($query) {
                            $query->where('state_id', '')
                                ->orWhereNull('state_id');
                        })
                        ->first();
                    if ($Shipping_zone) {
                        $methods = ShippingMethod::where('zone_id', $Shipping_zone->id)->where('store_id', $store->id)->get();
                        $shippingMethods = [];
                        $freeShippingMethod = null;
                        foreach ($methods as $method) {
                            if ($method->shipping_requires == '1' || $method->shipping_requires == '3' || $method->shipping_requires == '4') {
                                if ($method->method_name == "Free shipping") {
                                    if ($sub_total >= $method->cost) {
                                        $freeShippingMethod = $method;
                                    }
                                } else {
                                    $shippingMethods[] = $method;
                                }
                            } elseif ($method->shipping_requires == '2' || $method->shipping_requires == '5') {
                                if ($method->method_name == "Free shipping") {
                                    if (!empty($coupon)) {
                                        if ($sub_total >= $method->cost) {
                                            $freeShippingMethod = $method;
                                        }
                                    }
                                } else {
                                    $shippingMethods[] = $method;
                                }
                            } else {
                                $shippingMethods[] = $method;
                            }
                        }
                        if ($freeShippingMethod !== null) {
                            $shippingMethods = [$freeShippingMethod];
                        }
                    }
                }
            } else {
                $country = $request->countryId;
                $state_id = $request->stateId;

                $response = Cart::cart_list_cookie($request->all(), $store->id);
                $response = json_decode(json_encode($response));
                $Shipping_zone = ShippingZone::where('store_id', $store->id)->where('country_id', $country)->where('state_id', $state_id)->first();

                $shipping_requires = ShippingMethod::freeShipping();

                $sub_total = $response->data->sub_total;

                if (!empty($Shipping_zone)) {
                    $methods = ShippingMethod::where('zone_id', $Shipping_zone->id)->where('store_id', $store->id)->get();
                    $shippingMethods = [];
                    $freeShippingMethod = null;
                    foreach ($methods as $method) {
                        if ($method->shipping_requires == '1' || $method->shipping_requires == '3' || $method->shipping_requires == '4') {
                            if ($method->method_name == "Free shipping") {
                                if ($sub_total >= $method->cost) {
                                    $freeShippingMethod = $method;
                                }
                            } else {
                                $shippingMethods[] = $method;
                            }
                        } elseif ($method->shipping_requires == '2' || $method->shipping_requires == '5') {
                            if ($method->method_name == "Free shipping") {
                                if (!empty($coupon)) {
                                    if ($sub_total >= $method->cost) {
                                        $freeShippingMethod = $method;
                                    }
                                }
                            } else {
                                $shippingMethods[] = $method;
                            }
                        } else {
                            $shippingMethods[] = $method;
                        }
                    }

                    if ($freeShippingMethod !== null) {
                        $shippingMethods = [$freeShippingMethod];
                    }
                } else {
                    $Shipping_zone = ShippingZone::where('store_id', $store->id)
                        ->where(function ($query) {
                            $query->where('country_id', '')
                                ->orWhereNull('country_id');
                        })
                        ->where(function ($query) {
                            $query->where('state_id', '')
                                ->orWhereNull('state_id');
                        })
                        ->first();
                    if ($Shipping_zone) {
                        $methods = ShippingMethod::where('zone_id', $Shipping_zone->id)->where('store_id', $store->id)->get();

                        $shippingMethods = [];
                        $freeShippingMethod = null;
                        foreach ($methods as $method) {
                            if ($method->shipping_requires == '1' || $method->shipping_requires == '3' || $method->shipping_requires == '4') {
                                if ($method->method_name == "Free shipping") {
                                    if ($sub_total >= $method->cost) {
                                        $freeShippingMethod = $method;
                                    }
                                } else {
                                    $shippingMethods[] = $method;
                                }
                            } elseif ($method->shipping_requires == '2' || $method->shipping_requires == '5') {
                                if ($method->method_name == "Free shipping") {
                                    if (!empty($coupon)) {
                                        if ($sub_total >= $method->cost) {
                                            $freeShippingMethod = $method;
                                        }
                                    }
                                } else {
                                    $shippingMethods[] = $method;
                                }
                            } else {
                                $shippingMethods[] = $method;
                            }
                        }
                        if ($freeShippingMethod !== null) {
                            $shippingMethods = [$freeShippingMethod];
                        }
                    }
                }
            }

            $return['CURRENCY'] = $CURRENCY;
            $return['shipping_method'] = $shippingMethods ?? null;

            return response()->json($return);
        }

        $return['CURRENCY'] = $CURRENCY;
        $return['shipping_method'] = "";

        return response()->json($return);
    }


    /**
     * The store-scoped product lookup `get_tax_data()` makes (P4-F013).
     *
     * Returns null when the id names no product OR names one belonging to another store,
     * which is the branch the handler already had for a missing id. Deliberately NOT a
     * `firstOrFail()`: a 404 here would be a new status on a surface the storefront script
     * reads as JSON.
     */
    public static function productForTaxLookup($productId, int $storeId): ?Product
    {
        if (empty($productId) || $storeId <= 0) {
            return null;
        }

        return Product::where('id', $productId)
            ->where('store_id', $storeId)
            ->first();
    }

    public function get_tax_data(Request $request, $slug)
    {


        $Products = $request['product_id'];

        /*
         * P4-F013(b) -- AN UNKNOWN SLUG IS A REFUSAL. `getStore($slug)` is
         * `Store::where('slug', ...)->first()` and returns NULL for a slug no store carries;
         * `$store->created_by` was read on the very next line. The route's stack is
         * `[web, ActiveTheme, themelanguage]`, so this was an unauthenticated HTTP 500 on a POST
         * anybody could make. Same condition, same refusal shape as `product_cartlist()` above --
         * a JSON envelope the storefront's own script can read. Nothing legitimate reaches it: a
         * quote is requested from a rendered storefront page, which an unknown slug cannot serve.
         */
        $store = getStore($slug);

        if (empty($store)) {
            return response()->json([
                'status' => 0,
                'message' => __('Something went wrong'),
            ]);
        }

        /*
         * P4-F013(a) -- THE PRODUCT MUST BELONG TO THE SLUG'S STORE, and this one is NOT inert.
         *
         * This was a bare `Product::find($request['product_id'])`. `Product` is ABSENT from
         * `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits
         * and adds NO predicate for ANY principal -- and `getGlobalScopes()` answering
         * `[StoreScope]` for this model is the wrong question to ask about it. No middleware,
         * validator or policy on this route constrains the id either.
         *
         * WHAT WAS LIVE, AND IT IS NARROWER THAN IT FIRST LOOKS -- said precisely because the
         * first reading of this finding claimed a `sale_price` disclosure and its reviewer
         * refuted that half. Unconditionally live: the foreign product's `tax_id` came back as
         * `tax_id_value` in both branches, so this was a cross-tenant read of one low-value
         * column plus an existence oracle on any store's catalogue, for an anonymous caller.
         *
         * The `sale_price` echo is NOT reachable on data this application writes, RE-MEASURED
         * here rather than inherited from the register. The branch that multiplies
         * `$tax->tax_rate * $Product->sale_price / 100` needs `count($taxs) > 0`, and `$taxs` is
         * keyed on `$Product->tax_id` AND `store_id = $store->id` -- so the slug store would need
         * a `tax_methods` row pointing at the VICTIM store's `taxes` row.
         * `TaxMethodController::store()` is the only `TaxMethod` writer in the tree and resolves
         * the group as `Tax::where('store_id', getCurrentStore())->find($request->tax_id)`, and
         * `update()` never writes `tax_id` at all, so that row cannot be created through the
         * product. It needs legacy or imported data. The predicate below closes the live read and
         * the latent one together; the distinction is recorded so nobody reports this as a price
         * leak, and so nobody deletes the fix believing the whole finding was refuted.
         *
         * SAME-STORE QUOTES ARE BIT-FOR-BIT UNCHANGED -- the predicate only ever removes rows
         * that are not this store's, and `CartStoreResolutionClusterTest` asserts that direction
         * explicitly as well as the refusal, because a fix that quietly stopped resolving the
         * store's OWN products would send every legitimate quote down the no-product branch and
         * look like a pass.
         *
         * Extracted as a named static seam rather than inlined so the predicate is testable
         * without driving the whole handler, whose shipping leg needs a plan, a cart and an
         * address. Cite `CartController::productForTaxLookup()`, never a line.
         */
        $Product = self::productForTaxLookup($Products, (int) $store->id);

        $user = User::where('id', $store->created_by)->first();

        if ($user) {
            $plan = Plan::find($user->plan_id);
        }

        $code = trim($request->coupon_code);
        // P01-SEC-14 C4: portable exact-code match. See Coupon::findByExactCode.
        $coupon = Coupon::findByExactCode($code, fn ($query) => $query->where('store_id', $store->id));
        $CURRENCY = \App\Support\Money\OrderCurrencyStamp::configuredSymbolFor((int) $store->id) ?? \App\Support\Money\OrderCurrencyStamp::DEFAULT_SYMBOL; // GAP-278: was symbolFor(), whose Utility::GetValueByName falls through on a miss to Utility::Setting, which IGNORES its store-id argument when Auth::check() is true -- so a store with no symbol row served the NEIGHBOUR's symbol to a merchant holding that neighbour's panel session. configuredSymbolFor() is the same scoped-raw-query remedy as configuredCodeFor() and DocumentDirection::ownRow(); symbolFor() is untouched because five ORDER writers stamp orders.currency_symbol from it. GAP-143: the name this read has no default in Utility::Setting, so the field was null for every store StoreController did not create. Kept to ONE line: P01-OBSERVABILITY-INVENTORY.md is line-keyed into this file, so reflowing it shifts rows -- run docs/development/phase-1/tools/resync-observability-inventory.py --write after any edit here. (The two line numbers this note used to quote were stale before P4-F013 touched the file and are replaced by the tool reference: cite the METHOD or the tool, never a line.) Full reasoning in Gap143ShippingTaxOrderTotalsTest and Gap278ConfiguredSymbolReaderTest.
        $tax_option = TaxOption::where('store_id', $store->id)
            ->pluck('value', 'name')->toArray();
        if ($Product == null) {
            $taxs = TaxMethod::where('tax_id', $request['tax_id_value'])->where('store_id', $store->id)->orderBy('priority', 'asc')->get();
            $tax_id = $request['tax_id_value'];
        } else {
            $taxs = TaxMethod::where('tax_id', $Product->tax_id)->where('store_id', $store->id)->orderBy('priority', 'asc')->get();
            $tax_id = $Product->tax_id;
        }
        $return = '';
        if (auth('customers')->user()) {
            $request->merge(['customer_id' => auth('customers')->user()->id, 'store_id' => $store->id, 'slug' => $slug]);
            $address_id = $request->billing_address_id ?? $request->address_id;
            $other_info = $request['billing_info'];

            if ($address_id) {
                /*
                 * GAP-144 / P4-F021 [2026-11-25] -- SCOPED TO THE AUTHENTICATED SHOPPER, and it is
                 * worth saying why this one was NOT a live defect, because the finding's first
                 * reading called it a second instance and its reviewer corrected that.
                 *
                 * `DeliveryAddress::find($address_id)` read any customer's address on a
                 * caller-supplied id -- `DeliveryAddress` carries no `StoreScope` and is not in
                 * `config/tenancy.php`'s `scoped_models`, so every row in the database answered.
                 * But `$country`, `$state_id` and `$city_id` are **unconditionally reassigned**
                 * below from `$request['countryId']` / `$other_info` before anything reads them,
                 * and this method never merges the address into the request -- so the foreign
                 * values could not survive. Measured, not assumed.
                 *
                 * Scoped regardless: an inert read becomes a live one the moment somebody deletes
                 * a reassignment three lines down, and the predicate costs nothing. This is the
                 * same statement that WAS live at `get_shipping_method` (GAP-243) and in
                 * `ApiController::apply_coupon` (GAP-235); this is the last copy.
                 */
                $billing_address  = DeliveryAddress::where('id', $address_id)
                    ->where('customer_id', auth('customers')->user()->id)
                    ->first();
                $country = !empty($billing_address->country_id) ? $billing_address->country_id : $other_info['delivery_country'];
                $state_id = !empty($billing_address->state_id) ? $billing_address->state_id : $other_info['delivery_state'];
                $city_id = !empty($billing_address->city_id) ? $billing_address->city_id : $other_info['delivery_city'];
            }


            $api = new ApiController();
            $data = $api->cart_list($request, $slug);
            $response = $data->getData();

            $sub_total = $response->data->sub_total;

            $country = !empty($request['countryId']) ? $request['countryId'] : ($other_info['delivery_country'] ?? 0);
            $state_id = !empty($request['stateId']) ? $request['stateId'] : ($other_info['delivery_state'] ?? 0);

            $city_id = !empty($request['cityId']) ? $request['cityId'] : ($other_info['delivery_city'] ?? 0);

            $tax_price = 0;

            if (count($taxs) > 0 && $plan->shipping_method != 'on') {
                $tax_price = 0;

                foreach ($taxs as $tax) {
                    $countryMatch = (!$tax->country_id || $country == $tax->country_id);
                    $stateMatch = (!$tax->state_id || $state_id == $tax->state_id);
                    $cityMatch = (!$tax->city_id || $city_id == $tax->city_id);

                    if ($countryMatch && $stateMatch && $cityMatch) {
                        $amount = $tax->tax_rate * $Product->sale_price / 100;
                        $tax_price += $amount;
                    }
                }
                if (isset($tax_option['round_tax']) && $tax_option['round_tax'] == 1) {
                    $tax_price = round($tax_price);
                } else {
                    $tax_price = $tax_price;
                }
                $return = [
                    'sale_price' => SetNumber($Product->sale_price),
                    'tax_price' => SetNumber($tax_price),
                    'tax_id_value' => $tax_id,
                    'final_total_amount' => SetNumber($Product->sale_price + $tax_price),
                    'CURRENCY' => $CURRENCY,
                ];
            } elseif (count($taxs) > 0 && $plan->shipping_method == 'on') {

                $shipping = $request['shipping_final_price'] ? $request['shipping_final_price'] : (!empty($request->data->shipping_original_price) ? $response->data->shipping_original_price : 0);
                $coupon_amount = 0;
                if ($request['total_coupon_amount'] == '') {
                    $total_amount = $sub_total + $shipping;
                } else {
                    $total_amount = ($sub_total - $request['total_coupon_amount']) + $shipping;
                }
                foreach ($taxs as $tax) {

                    $countryMatch = (!$tax->country_id || $country == $tax->country_id);
                    $stateMatch = (!$tax->state_id || $state_id == $tax->state_id);
                    $cityMatch = (!$tax->city_id || $city_id == $tax->city_id);

                    if ($countryMatch && $stateMatch && $cityMatch) {

                        $amount = $tax->tax_rate * $total_amount / 100;
                        $tax_price += $amount;
                    }
                }
                if ($tax_option['round_tax'] ?? '' == 1) {
                    $tax_price = round($tax_price);
                } else {
                    $tax_price = $tax_price;
                }

                $return = [
                    'sale_price' => SetNumber($response->data->sub_total),
                    'tax_price' => SetNumber($tax_price),
                    'tax_id_value' => $tax_id,
                    'final_total_amount' => SetNumber($total_amount + $tax_price),
                    'CURRENCY' => $CURRENCY,
                ];
            }
            return response()->json($return);
        } else {
            $response = Cart::cart_list_cookie($request->all(), $store->id);

            $response = json_decode(json_encode($response));

            if ($Product == null) {
                $tax_id = $request['tax_id_value'];
            } else {
                $tax_id = $Product->tax_id;
            }

            if ($plan->shipping_method != 'on') {
                $return = [
                    'sale_price' => SetNumber($response->data->sub_total),
                    'tax_price' => SetNumber($response->data->total_tax_price),
                    'tax_id_value' => $tax_id,
                    'final_total_amount' => SetNumber($response->data->total_sub_price),
                    'total_coupon_price' => SetNumber($response->data->total_coupon_price),
                    'CURRENCY' => $CURRENCY,
                ];
            } elseif ($plan->shipping_method == 'on') {
                $shipping = $request['shipping_final_price'] ? $request['shipping_final_price'] : (!empty($request->data->shipping_original_price) ? $response->data->shipping_original_price : 0);
                $coupon_amount = 0;
                if ($request['total_coupon_amount'] == '') {
                    $total_amount = $response->data->total_sub_price;
                } else {
                    $total_amount = ($response->data->total_sub_price);
                }

                $return = [
                    'sale_price' => SetNumber($response->data->sub_total),
                    'tax_id_value' => $tax_id,
                    'tax_price' => SetNumber($response->data->total_tax_price),
                    'final_total_amount' => SetNumber($total_amount),
                    'CURRENCY' => $CURRENCY,
                ];
            }
            return response()->json($return);
        }
    }

    public function abandon_carts_handled(AbandonCartDataTable $dataTable, Request $request)
    {
        // GAP-218. `isAbleTo()` alone refuses the platform operator -- Laratrust has no
        // super-admin bypass and no role holds this name on a database built from source. The
        // predicate is the one `couponReadRefusal()` has used since 2026-10-28; it deliberately
        // does NOT admit a tenant owner without the permission (see the class docblock).
        if ($refusal = \App\Services\MarketingScreenAccess::refusal(auth()->user(), 'Manage Cart')) {
            return redirect()->back()->with('error', __($refusal));
        }

        {
            /*
             * MKT-002. The merchant's filter selection survives navigation and reload.
             *
             * INSIDE THE PERMISSION GATE, deliberately: a caller who may not see this list never
             * reads or writes the memory, and never learns from a redirect that one exists.
             *
             * THE RESTORE IS A 302, NOT A CLIENT-SIDE FILL. yajra sets the table's `ajax.url` to
             * `url()->full()` as evaluated when the page RENDERS, so filling the controls -- or
             * rewriting the query with `history.replaceState` -- would leave the table's second leg
             * requesting the UNFILTERED url: the page would look filtered and the rows would not be.
             * A redirect makes a restored request byte-identical to a typed one. This is
             * `ProductController::index`'s reasoning, which applies here for the same reason.
             */
            if ($request->has(\App\Services\TableFilterMemory::CLEAR)) {
                \App\Services\TableFilterMemory::forget('abandon-cart');

                return redirect()->route('abandon.carts.handled');
            }

            if (\App\Services\TableFilterMemory::shouldRestore($request)) {
                $remembered = \App\Services\TableFilterMemory::recall('abandon-cart');

                if ($remembered !== []) {
                    return redirect()->route('abandon.carts.handled', $remembered)
                        ->with('ss_filters_restored', true);
                }
            }

            \App\Services\TableFilterMemory::remember($request, 'abandon-cart');

            return $dataTable->render('cart.index');
        }
    }

    /**
     * The product lines of ONE customer's abandoned cart, for the list's "Show Products" modal.
     *
     * THE PARAMETER IS A CUSTOMER ID, and it is now named one. It was `$cartId`, as was the route
     * placeholder, while the body has always keyed on `customer_id` -- so the view believed the
     * name, sent `MIN(carts.id)` from the grouped DataTable query, and this method answered
     * `redirect()->back()` for every row on the screen. The ajax popup then injected that
     * redirected page into the modal, so the feature showed the sidebar instead of the products
     * and had never once worked. Renaming both halves is the repair that stops it recurring;
     * `AbandonedCartShowIdentifierTest` drives the list's own emitted identifier back through the
     * route so the two halves can no longer disagree silently.
     *
     * THE EXISTENCE PROBE NOW CARRIES THE STORE PREDICATE TOO. It had none, and relied on
     * `Cart`'s global scope -- which does filter, `Cart` being in `config/tenancy.php`'s
     * `scoped_models`, but `null_tenant => 'open'` means the scope adds NO predicate for a
     * principal that resolves no tenant, so the scope was the only thing standing between a
     * storeless caller and a foreign row's existence. The query that selects the lines named
     * `getCurrentStore()` already; the probe disagreeing with it was the kind of asymmetry that
     * reads as deliberate later. One resolved store id is used for both, so they cannot drift.
     *
     * AND THE STORELESS CALLER IS REFUSED BEFORE EITHER QUERY RUNS, rather than by the predicate.
     * This guard replaces an argument I got wrong: `where('store_id', null)` does NOT compile to
     * an unsatisfiable predicate, it compiles to `store_id IS NULL` -- recorded in this codebase
     * already at `ShippingMethodController:138`. So a storeless caller was refused only because no
     * `carts` row happens to carry a NULL `store_id`, and `carts.store_id` IS nullable with no
     * default (2024_01_18_103138). This application writes no such row, but one legacy or imported
     * row would have been readable by any storeless caller holding `Show Cart`, across every
     * tenant that contributed one. An explicit refusal does not depend on the contents of the
     * table, and does not depend on reading `where(null)` correctly either. Found by the
     * tenant-authz review of this very change.
     */
    public function abandon_carts_show($customerId)
    {
        if (auth()->user()->isAbleTo('Show Cart')) {
            /*
             * GAP-077 / GAP-223(b). `empty($storeId)` CANNOT FIRE FOR AN UNSELECTED OPERATOR, which
             * is why this is a separate guard and not a tightening of the one below:
             * `getCurrentStore()` hands that principal the hard-coded literal 1
             * (`app/Helper/helper.php:888-889`), and 1 is not empty -- so this handler served store
             * 1's cart lines to somebody who chose no store. Measured: HTTP 200 with the store-1
             * product's name in the body.
             *
             * The owner's rule is already recorded (`OperatorStoreSelection:17-19`, 2026-11-21) and
             * the LIST leg of this same screen has enforced it since GAP-218, through
             * `MarketingScreenAccess`. This is the refusal half of that predicate and ONLY that
             * half: `MarketingScreenAccess` also ADMITS an operator holding no permission, and
             * whether the operator belongs on this leg is the owner's question, so the
             * `isAbleTo()` check above is left exactly as it was. Every outcome here is narrower.
             */
            if (\App\Support\Tenancy\OperatorStoreSelection::unchosen()) {
                \App\Support\Tenancy\OperatorStoreSelection::logRefusal('CartController::abandon_carts_show');

                return redirect()->back()->with('error', __(\App\Services\MarketingScreenAccess::NO_STORE));
            }

            $storeId = getCurrentStore();

            // No resolved store means no rows this caller may see -- not "every row with a NULL
            // store_id". See the docblock: fail closed here, by construction.
            if (empty($storeId)) {
                return redirect()->back()->with('error', __('Data not found.'));
            }

            $cart = Cart::where('customer_id', $customerId)->where('store_id', $storeId)->first();
            if ($cart) {
                $cart_product = Cart::where('customer_id', $customerId)->where('store_id', $storeId)->get();
                return view('cart.show', compact('cart_product'));
            }
            return redirect()->back()->with('error', __('Data not found.'));
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * Clear ONE customer's abandoned cart. The parameter is a customer id, and is now named one.
     *
     * NO BEHAVIOUR CHANGE HERE -- a rename only. This handler was already correct, because
     * `cart/action.blade.php` passes `$cart->customer_id`, but it carried the SAME misleading
     * names as `abandon_carts_show()`: placeholder `{cartId}`, parameter `$cart_id`, body keyed on
     * `customer_id`. That mismatch is what made the sibling handler's view send a cart id and
     * broke the products modal for the life of the feature, so the name is corrected here too
     * rather than left as the one remaining invitation to repeat it.
     *
     * The method name is deliberately untouched: `DemoModeMiddleware` gates on the string
     * "abandon_carts_destroy" (:77), so renaming the METHOD would silently drop this destructive
     * action out of demo-mode protection. Only the placeholder and the variable change.
     */
    public function abandon_carts_destroy($customerId)
    {
        if (auth()->user()->isAbleTo('Delete Cart')) {
            /*
             * GAP-077 / GAP-223(b), AND THIS IS THE LEG THAT MATTERED MOST: it had no store guard
             * of ANY kind, and it deletes. `Store::find(getCurrentStore())` resolves the literal 1
             * for an operator who chose no store, `$store->id` becomes the predicate, and a real
             * merchant's abandoned carts were destroyed. Measured: store 1's cart rows 1 -> 0.
             *
             * Refusal only -- the `isAbleTo('Delete Cart')` check above is untouched, so this
             * grants nobody anything. See `abandon_carts_show()` for why the operator's ADMISSION
             * to this leg is a separate, owner-level question.
             */
            if (\App\Support\Tenancy\OperatorStoreSelection::unchosen()) {
                \App\Support\Tenancy\OperatorStoreSelection::logRefusal('CartController::abandon_carts_destroy');

                return redirect()->back()->with('error', __(\App\Services\MarketingScreenAccess::NO_STORE));
            }

            /*
             * AND NO STORE AT ALL IS A REFUSAL, NOT A CRASH. This leg was the only one of the four
             * with no store guard, so two principals reached `$store->id` on a null: a merchant who
             * owns no store, and a staff member whose `current_store` is unset -- both resolve null
             * from `getCurrentStore()`, `Store::find(null)` compiles to `stores.id is null`, and the
             * read on null is an HTTP 500. `AbandonedCartSendStoreScopeTest:30` records the same
             * shape on the sibling send leg. It failed CLOSED, so nothing was deleted; it is still a
             * 500 where a refusal belongs, and a 500 is the shape that lets a regression test pass
             * for the wrong reason.
             *
             * `$store?->id` IS THE TRAP AND IS NOT WHAT THIS DOES. `carts.store_id` is nullable, so
             * `where('store_id', null)` compiles to `store_id IS NULL` and would DELETE EVERY
             * ORPHANED NULL-STORE CART ROW IN THE TABLE, across every tenant, for a caller who
             * resolves no store. There is a standing report script for those rows
             * (`report-null-store-orders.php`), so they are not hypothetical, and the read side of
             * this exact trap is already pinned at `AbandonedCartShowIdentifierTest:362-389`.
             * Refusing explicitly does not depend on reading `where(null)` correctly. Raised by the
             * tenant-authz review of this change.
             */
            $storeId = getCurrentStore();

            if (empty($storeId)) {
                return redirect()->back()->with('error', __('Data not found.'));
            }

            $store = Store::find($storeId);

            if (! $store) {
                return redirect()->back()->with('error', __('Data not found.'));
            }

            $carts = Cart::where('customer_id', $customerId)->where('store_id',$store->id)->get();
            foreach ($carts as $cart) {
                $cart->delete();
            }

            return redirect()->back()->with('success', __('Cart delete successfully'));
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }
    public function abandon_carts_emailsend(Request $request)
    {

        if (auth()->user()->isAbleTo('Abandon Cart')) {
            /*
             * P2.5-PKG-C. THE STORE PREDICATE, because the global scope is not one for every caller.
             * The P1-SEC note above is right that `Cart` is allowlisted and that the scope contained
             * this read -- for a caller who RESOLVES a tenant. `null_tenant => 'open'` means the scope
             * adds no predicate at all when none resolves, and `getCurrentStore()` is NULL both for a
             * merchant who has created no store and for any STAFF member with an unset `current_store`
             * (the fallback keys on `created_by = $user->id`, and staff never created their store).
             * Measured for that principal, posting another tenant's `cart_id`: `Cart::find()` FOUND the
             * foreign row, the mail leg 500'd downstream on a null store, and the SMS leg reached
             * `Utility::SendMsgs()` and was refused by the gateway ONLY for want of credentials -- so on
             * a configured store it would have texted another tenant's customer about another tenant's
             * products. Found by the tenant-authz review of the neighbouring identifier repair.
             */
            /*
             * GAP-077 / GAP-223(b). The guard below reads `empty($storeId)` and the literal 1 an
             * unselected operator receives is not empty, so this leg accepted a cart id and would
             * have EMAILED a real merchant's shopper about that merchant's products. Measured:
             * HTTP 200. Refusal only; the `isAbleTo('Abandon Cart')` check above is untouched.
             *
             * The existing no-store shape is reused deliberately rather than inventing a status:
             * the same JSON keys and the same 404, with the message naming the real reason.
             */
            if (\App\Support\Tenancy\OperatorStoreSelection::unchosen()) {
                \App\Support\Tenancy\OperatorStoreSelection::logRefusal('CartController::abandon_carts_emailsend');

                return response()->json([
                    'is_success' => false,
                    'message' => __(\App\Services\MarketingScreenAccess::NO_STORE),
                ], 404);
            }

            $storeId = getCurrentStore();
            if (empty($storeId)) {
                return response()->json(['is_success' => false, 'message' => __('Cart not found.')], 404);
            }

            $cart  = Cart::where('id', $request->cart_id)->where('store_id', $storeId)->first();

            /*
             * P1-SEC-22 (f). `Cart` is allowlisted in config/tenancy.php, so this bare-id read returns
             * null for another tenant's row rather than that row -- which is the containment the task
             * row asked for, and it is P1-PLT-03's doing rather than this handler's. What was left is
             * the null: `$cart->customer_id` on a miss is a 500 where a refusal belongs, and a 500 is
             * also the shape that lets a regression test pass for the wrong reason.
             */
            if (! $cart) {
                return response()->json(['is_success' => false, 'message' => __('Cart not found.')], 404);
            }

            $user_id = $cart->customer_id;
            // Keyed on `customer_id`, and customer ids are reused across tenants in a shared
            // database, so a correctly resolved cart can still collect another store's lines.
            $cart_product = Cart::where('customer_id', $user_id)->where('store_id', $storeId)->get();
            $email = $cart->UserData->email;

            $store = getStoreById(getCurrentStore());
            $owner = User::find($store->created_by);
            $product_id    = Crypt::encrypt($cart->product_id);


            try {
                $dArr = Cart::where('customer_id', $user_id)->where('store_id', $storeId)->get();

                $order_id = 1;

                /*
                 * GAP-219 — RESERVE THE NUDGE BEFORE HANDING IT OVER, so a double-click does not send
                 * twice. This endpoint carries no `throttle` middleware and recorded no sent marker, so
                 * two clicks were two e-mails. Every one is billable.
                 *
                 * The gate asks the cadence rule first (switched off until the owner sets an interval --
                 * how often a shopper may be nudged is a marketing policy, not an engineering choice)
                 * and then reserves the logical action by identity. The key has no clock in it, so
                 * suppressing a double-click invents no frequency.
                 *
                 * A REFUSAL IS AN ANSWER, not a silent no-op: the merchant pressed a button and is told
                 * what happened and when, because a button that does nothing gets clicked again.
                 */
                $nudge = app(\App\Services\Marketing\NudgeGate::class)->reserve(
                    (int) $storeId,
                    'email',
                    'Abandon Cart',
                    $email,
                    'cart',
                    (int) $cart->id
                );

                if (! $nudge->allowed()) {
                    return response()->json(['is_success' => false, 'message' => $nudge->message()]);
                }

                $resp  = Utility::sendEmailTemplate('Abandon Cart', $email, $dArr, $owner, $store, $product_id, $user_id);



                // $return = 'Mail send successfully';
                if ($resp['is_success'] == false) {
                /*
                 * GAP-219 — THE CLAIM IS RELEASED, because nothing went out. `reserve()` writes the
                 * row BEFORE the send so it can stop a second one; leaving it after a failure would
                 * block this nudge for ever, since the key has no clock in it. Found by an
                 * independent review: with SMTP misconfigured the first click claimed the nudge and
                 * failed, and every later click was told it had already been sent.
                 */
                app(\App\Services\Marketing\NudgeGate::class)->release($nudge);

                    return response()->json(
                        [
                            'is_success' => false,
                            'message' => $resp['error'],
                        ]
                    );
                } else {
                    return response()->json(
                        [
                            'is_success' => true,
                            'message' => __('Mail send successfully'),
                        ]
                    );
                }
            } catch (\Exception $e) {
                /*
                 * GAP-219 — RELEASE THE CLAIM, and LOG WHAT ACTUALLY HAPPENED.
                 *
                 * Two things an independent review found here. First, the claim: `reserve()` wrote
                 * the row before the send, so an exception after it would block this nudge for ever
                 * unless it is released. `isset()` because the reserve is inside this `try` -- a
                 * throw before it means there is nothing to release.
                 *
                 * Second, the diagnosis. `NudgeLedger` deliberately RETHROWS any query failure that
                 * is not a unique-key violation, on the stated grounds that swallowing it would turn
                 * a broken ledger into a silent "allow". That rethrow lands here, and this handler
                 * reported it to the merchant as an SMTP problem while logging nothing at all -- so
                 * a broken ledger would have produced a confident wrong diagnosis and no trace. The
                 * message stays generic (it must not leak internals, and SMTP really is the usual
                 * cause) but the exception is now recoverable, as it already was on the WhatsApp leg.
                 */
                if (isset($nudge)) {
                    app(\App\Services\Marketing\NudgeGate::class)->release($nudge);
                }

                \Log::warning('abandoned-cart e-mail nudge failed', [
                    'store_id' => $storeId ?? null,
                    'exception' => $e->getMessage(),
                ]);

                $smtp_error = __('E-Mail has been not sent due to SMTP configuration');
                return response()->json(
                    [
                        'is_success' => false,
                        'message' => $smtp_error,
                    ]
                );
            }
        } else {
            /*
             * P2.5-PKG-C. THIS WAS THE LAST MEMBER OF THE FOUR STILL ANSWERING A REDIRECT TO AN
             * AJAX POST, and the tenant-authz review caught me claiming otherwise in a comment on
             * the wishlist side. `redirect()->back()` is a 302; jQuery follows it and receives the
             * list page's HTML, so this handler's refusal arrived in the SUCCESS branch as a
             * string -- `response.is_success` undefined, and `cart/index.blade.php` then called
             * `show_toastr('Error', undefined, 'error')`. A blank error toast. Adding an `error`
             * leg in the same change did not reach it, because a followed 302 is a 200.
             *
             * Its sibling `abandon_carts_messsend` has answered 403 JSON since P1-SEC; the two
             * disagreed for no reason anyone recorded. The only caller is
             * `cart/index.blade.php:25`, the route is web-only (nothing in `routes/api.php`
             * matches `abandon`), and 403 is not 401, so the Flutter force-logout rule is not
             * engaged on either count.
             */
            return response()->json(['is_success' => false, 'message' => __('Permission denied.')], 403);
        }
    }

    public function abandon_carts_messsend(Request $request)
    {
        /*
         * P1-SEC-22 (f). THE PERMISSION CHECK USED TO COME THIRD. `Cart::find()`, `$cart->customer_id`
         * and `$cart->UserData` all ran before `isAbleTo('Abandon Cart')`, so a merchant's staff member
         * without that permission still drove the lookup and the relation load -- and a missing row made
         * the handler 500 before it ever reached the refusal. The tenant scope contained the READ (Cart is
         * allowlisted), so this was not a cross-tenant disclosure; it was authorization running after the
         * work it is supposed to gate. Order fixed, and a missing row now refuses.
         */
        if (! auth()->user() || ! auth()->user()->isAbleTo('Abandon Cart')) {
            return response()->json(['is_success' => false, 'message' => __('Permission denied.')], 403);
        }

        /*
         * GAP-077 / GAP-223(b). Same as the mail leg beside it: the `empty($storeId)` guard below
         * cannot fire for an operator who chose no store, because the literal 1 they receive is not
         * empty -- and this is the leg that reaches `Utility::SendMsgs()`, so on a configured store
         * it would have TEXTED a real merchant's shopper. Refusal only; the permission check above
         * is untouched.
         */
        if (\App\Support\Tenancy\OperatorStoreSelection::unchosen()) {
            \App\Support\Tenancy\OperatorStoreSelection::logRefusal('CartController::abandon_carts_messsend');

            return response()->json([
                'is_success' => false,
                'message' => __(\App\Services\MarketingScreenAccess::NO_STORE),
            ], 404);
        }

        /*
         * P2.5-PKG-C. THE STORE PREDICATE, because the global scope is not one for every caller.
         * The P1-SEC note above is right that `Cart` is allowlisted and that the scope contained
         * this read -- for a caller who RESOLVES a tenant. `null_tenant => 'open'` means the scope
         * adds no predicate at all when none resolves, and `getCurrentStore()` is NULL both for a
         * merchant who has created no store and for any STAFF member with an unset `current_store`
         * (the fallback keys on `created_by = $user->id`, and staff never created their store).
         * Measured for that principal, posting another tenant's `cart_id`: `Cart::find()` FOUND the
         * foreign row, the mail leg 500'd downstream on a null store, and the SMS leg reached
         * `Utility::SendMsgs()` and was refused by the gateway ONLY for want of credentials -- so on
         * a configured store it would have texted another tenant's customer about another tenant's
         * products. Found by the tenant-authz review of the neighbouring identifier repair.
         */
        $storeId = getCurrentStore();
        if (empty($storeId)) {
            return response()->json(['is_success' => false, 'message' => __('Cart not found.')], 404);
        }

        $cart = Cart::where('id', $request->cart_id)->where('store_id', $storeId)->first();

        if (! $cart) {
            return response()->json(['is_success' => false, 'message' => __('Cart not found.')], 404);
        }

        $customer_id = $cart->customer_id;
        /*
         * P2.5-PKG-K. `UserData` IS THE RELATION, SO `->mobile` IS THE PHONE NUMBER.
         *
         * This line used to read `$mobile = $cart->UserData`, handing the whole Customer MODEL to
         * `Utility::SendMsgs()` where it expects `$mobile_no`. It did not throw:
         * `Eloquent\Model::__toString()` is `toJson()`, so the WhatsApp recipient became
         *
         *     +{"first_name":"Nour","last_name":"Saleh","email":"...","mobile":"963900000001",...}
         *
         * WhatsApp cannot deliver to that, and on a store with real credentials it POSTs the
         * shopper's name, e-mail, mobile, address and postcode to graph.facebook.com in the `to`
         * field. `password`, `remember_token` and `password_otp` are in `$hidden` (P1-SEC-16), so
         * this is personal data rather than credentials -- stated precisely because the difference
         * is the difference between a bug and an incident.
         *
         * AND IT MAKES THE NUDGE DELIVERABLE FOR THE FIRST TIME, which is a behaviour change worth
         * saying out loud rather than filing as a bug fix. WhatsApp rejected a JSON `to` field, so
         * on a configured store this button previously sent nothing to anybody. After this line a
         * merchant or staff member holding `Abandon Cart` can really message their own shopper,
         * and the endpoint has no rate limit of its own. The recipient is a customer of the
         * CALLER'S OWN store -- the unchanged PKG-C predicate above is what keeps it there -- so
         * this is the feature working, not a boundary moving. Raised by the tenant-authz review.
         */
        $mobile = $cart->UserData?->mobile;

        try {
            // See the lookup above: `customer_id` is reused across tenants.
            $dArr = Cart::where('customer_id', $customer_id)->where('store_id', $storeId)
                ->pluck('product_id')->toArray();

            $product = [];
            foreach ($dArr as $item) {
                $product[] = Product::where('id', $item)->pluck('name')->first();
            }
            $product_name = implode(',', $product);
            $store = getStoreById(getCurrentStore());
            $msg = __("We noticed that you recently visited our $store->name site and added some fantastic items to your shopping cart. We are thrilled that you found products you love! However, it seems like you did not finish your purchase.You finish your order process as soon as possible, Added Product name : $product_name");

            /*
             * THE OUTCOME IS DERIVED FROM THE STATE, NOT FROM THE RETURN VALUE, because there is
             * no return value. `Utility::SendMsgs()` has no `return` on any path that does not
             * throw, so `$resp` was ALWAYS `null`, and `null == false` is true in PHP -- this
             * handler reported failure 100% of the time, with the hardcoded words "Invalid Auth
             * access token - Cannot parse access token" whatever the real cause was. Measured: the
             * response was BYTE-IDENTICAL for a store with no WhatsApp configuration at all and
             * for one fully configured with an active template.
             *
             * `SendMsgs()` ITSELF IS NOT CHANGED. It is called from PaymentService,
             * PaymentController, ApiController, PayU and AuthorizeNet on the order and stock paths,
             * and the shared contract is reserved to the owner (direction of 2026-11-08, §3). So
             * this handler asks the three questions `SendMsgs()` asks silently -- is WhatsApp
             * configured, is the template on, is there a number -- and names the one that fails.
             *
             * AND IT DOES NOT CLAIM DELIVERY. `SendMsgs()` discards the gateway's response, so
             * once the preconditions hold the honest report is that the message was HANDED TO
             * WhatsApp. "Sent successfully" would be exactly as untrue as the old failure message,
             * which is the trap this repair exists to avoid rather than re-create.
             */
            $dispatch = app(AbandonedMessageDispatch::class);
            $blocked = $dispatch->blockedReason('Abandon Cart', $mobile, (int) $storeId);

            if ($blocked !== null) {
                return response()->json(['is_success' => false, 'message' => $blocked]);
            }


            /*
             * GAP-219 — RESERVE THE NUDGE BEFORE HANDING IT OVER, so a double-click does not send
             * twice. This endpoint carries no `throttle` middleware and recorded no sent marker, so
             * two clicks were two WhatsApp messages. Every one is billable.
             *
             * The gate asks the cadence rule first (switched off until the owner sets an interval --
             * how often a shopper may be nudged is a marketing policy, not an engineering choice)
             * and then reserves the logical action by identity. The key has no clock in it, so
             * suppressing a double-click invents no frequency.
             *
             * A REFUSAL IS AN ANSWER, not a silent no-op: the merchant pressed a button and is told
             * what happened and when, because a button that does nothing gets clicked again.
             */
            $nudge = app(\App\Services\Marketing\NudgeGate::class)->reserve(
                (int) $storeId,
                'whatsapp',
                'Abandon Cart',
                $mobile,
                'cart',
                (int) $cart->id
            );

            if (! $nudge->allowed()) {
                return response()->json(['is_success' => false, 'message' => $nudge->message()]);
            }

            $dispatch->handOver('Abandon Cart', (string) $mobile, $msg);

            return response()->json(
                [
                    'is_success' => true,
                    'message' => __('Message queued for WhatsApp delivery.'),
                ]
            );
        } catch (\Exception $e) {
            /*
             * THE REASON IS REPORTED, NOT REPLACED. The old handler threw away `$e` and announced
             * a token problem; an SQL error, a null store or a missing template all arrived at the
             * merchant as "Invalid Auth access token". The message is still generic enough not to
             * leak internals, and the exception is logged so the real cause is recoverable.
             */
            /*
             * GAP-219 — release the claim: `handOver()` threw, so nothing went out, and an
             * unreleased reservation would block this nudge permanently.
             */
            if (isset($nudge)) {
                app(\App\Services\Marketing\NudgeGate::class)->release($nudge);
            }

            \Log::warning('abandoned-cart WhatsApp nudge failed', [
                'store_id' => $storeId,
                'cart_id' => $request->cart_id,
                'exception' => $e->getMessage(),
            ]);

            return response()->json(
                [
                    'is_success' => false,
                    'message' => __('The message could not be prepared. Please try again, and check the WhatsApp settings if it keeps failing.'),
                ]
            );
        }
    }
}