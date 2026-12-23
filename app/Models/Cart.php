<?php

namespace App\Models;

use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cookie;
use Session;
use App\Http\Controllers\CartController;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use App\Traits\ApiResponser;
use App\Models\Concerns\BelongsToStore;

class Cart extends Model
{
    use HasFactory, Cachable, BelongsToStore;
    use ApiResponser;
    protected $fillable = [
        'customer_id', 'product_id', 'variant_id', 'qty', 'price', 'cookie_session_id','store_id'
    ];

    /**
     * The rows of ONE guest basket, named by the `cart` cookie (a session id). P1-SEC-24.
     *
     * A LOGGED-IN customer's basket rows carry `cookie_session_id` NULL, and Laravel turns
     * `where('cookie_session_id', null)` into `whereNull` -- so every query that read the cookie with
     * `Cookie::get('cart')` and used it unchecked selected EVERY logged-in customer's rows the moment the
     * cookie was absent, which for a logged-in customer is the normal case. Deleted, reassigned or altered
     * depending on the caller: an order's cart clear, the login-time merge, a guest's cart-clear / remove /
     * quantity change (see NullCookieCartTest). A missing, empty or non-string cookie names NO basket, so
     * it matches nothing.
     *
     * The only place in app/ that may name `cookie_session_id` in a where() -- a census test pins that.
     */
    public function scopeForGuestCookie($query, $cookie)
    {
        if (! is_string($cookie) || $cookie === '') {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('cookie_session_id', $cookie);
    }

    /**
     * The rows of ONE logged-in customer's basket. P1-SEC-24 / P1-SEC-23.
     *
     * `customer_id` is `integer default 0`, and a guest's rows carry 0. Two inputs reach a `where('customer_id', $x)`
     * that a basket-clearing path must never honour: the empty string a guest checkout pins (MySQL in production's
     * non-strict mode reads `'' = 0` as true, so every guest's row for the product matched and was deleted), and a
     * positive id that was merely TYPED (a guest's billing e-mail resolves to a registered Customer, and keying the
     * clear on that id deleted that customer's basket). Pass the AUTHENTICATED principal's id; anything that is not
     * a positive integer names no basket and matches nothing.
     */
    public function scopeForCustomer($query, $customerId)
    {
        $positive = (is_int($customerId) && $customerId > 0)
            || (is_string($customerId) && ctype_digit($customerId) && (int) $customerId > 0);

        if (! $positive) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('customer_id', (int) $customerId);
    }

    public function product_data()
    {
        return $this->hasOne(Product::class, 'id', 'product_id');
    }

    public function variant_data()
    {
        return $this->hasOne(ProductVariant::class, 'id', 'variant_id');
    }

    /**
     * THE DEFAULTS ARE GONE FROM THE FIRST THREE because `$store_id` never had one: PHP already
     * treated all four as required, and warned that it was doing so. Arity-identical, and NOT
     * silenced the other way (`$store_id = 0`) because a cart row with `store_id` 0 belongs to no
     * tenant. `NoOptionalBeforeRequiredParameterTest` holds the measurement and the rule.
     */
    public static function addtocart_cookie($product_id, $variant_id, $qty, $store_id, $chart_data = '')
    {      
        $settings = Utility::Setting($store_id);
        $final_price = 0;
        $cart_count = 0;
        $product = Product::find($product_id);
        if (!empty($variant_id) || $variant_id != 0) {
            $ProductVariant = ProductVariant::where('id', $variant_id)
                ->where('product_id', $product_id)
                ->first();
            $product->setAttribute('variantId', $variant_id);
            $variationOptions = explode(',', $ProductVariant->variation_option);
            $option = in_array('manage_stock', $variationOptions);
            if ($option  == true) {
                $stock = !empty($ProductVariant->stock) ? $ProductVariant->stock : 0;
                if (empty($ProductVariant)) {
                    return Utility::error(['message' => __('Product not found.')]);
                } else {
                    if (isset($settings['out_of_stock_threshold']) && ($stock <= $settings['out_of_stock_threshold']) && $ProductVariant->stock_order_status == 'not_allow') {
                        return Utility::error(['message' => __('Product has out of stock.')]);
                    }
                }
            } else {
                $stock = !empty($ProductVariant->stock) ? $ProductVariant->stock : $product->product_stock;
                if (empty($ProductVariant)) {
                    return Utility::error(['message' => __('Product not found.')]);
                } else {
                    if (isset($settings['out_of_stock_threshold']) && ($stock <= $settings['out_of_stock_threshold']) && $product->stock_order_status == 'not_allow') {
                        return Utility::error(['message' => __('Product has out of stock.')]);
                    }
                }
            }

            $final_price = $ProductVariant->final_price * $qty;
        } else {
            if (!empty($product)) {
                if (module_is_active('SizeGuideline')) {
                    if ($product->variant_product == 1) {
                        $product_stock_datas = ProductVariant::find($variant_id);
                        $product->setAttribute('variantId', $variant_id);
                        $var_stock = !empty($product_stock_datas->stock) ? $product_stock_datas->stock : $product->product_stock;
                        $product_stock_data = ProductVariant::find($variant_id);
                        if(!$chart_data)
                        {
                            if (empty($variant_id) || $variant_id == 0) {
                                return Utility::error(['message' => __('Please Select a variant in a product.')]);
                            } else if (isset($settings['out_of_stock_threshold']) && ($var_stock <= $settings['out_of_stock_threshold']) && $product_stock_datas->stock_order_status == 'not_allow') {
                                return Utility::error(['message' => __('Please Select a diffrent variant in a product.')]);
                            } else {
                                if($product_stock_data)
                                {
                                    if ($product_stock_data->stock_status == 'out_of_stock') {
                                        return Utility::error(['message' => __('Product has out of stock.')]);
                                    }
                                }
                            }
                        }
                    } else {
                        if ((isset($settings['out_of_stock_threshold']) && ($product->product_stock <= $settings['out_of_stock_threshold']) && $product->stock_order_status == 'not_allow') || ($product->track_stock == 0 && $product->stock_status == 'out_of_stock')) {
                            return Utility::error(['message' => __('Product has out of stock.')]);
                        }
                    }
                    if($chart_data)
                    {
                        $store = Store::find($store_id);
                        $request_value =[
                            'qty' => $qty,
                            'varint' => $variant_id ?? '',
                            'product_id' => $product->id,
                            'size_data' => $chart_data ?? '',
                        ];
                        $size_price = \Workdo\SizeGuideline\app\Models\SizeGuideline::Size_Product_price($product, $request_value,$store);
                        $final_price = floatval($size_price['final_price'] ?? $product->final_price) * floatval($qty);
                    }else{
                        $final_price = floatval($product->final_price) * floatval($qty);
                    }
                }else{
                    if ($product->variant_product == 1) {
                        $product_stock_datas = ProductVariant::find($variant_id);
                        $product->setAttribute('variantId', $variant_id);
                        $var_stock = !empty($product_stock_datas->stock) ? $product_stock_datas->stock : $product->product_stock;
                        if (empty($variant_id) || $variant_id == 0) {
                            return Utility::error(['message' => __('Please Select a variant in a product.')]);
                        } else if (isset($settings['out_of_stock_threshold']) && ($var_stock <= $settings['out_of_stock_threshold']) && $product_stock_datas->stock_order_status == 'not_allow') {
                            return Utility::error(['message' => __('Please Select a diffrent variant in a product.')]);
                        } else {
                            $product_stock_data = ProductVariant::find($variant_id);
                            if ($product_stock_data->stock_status == 'out_of_stock') {
                                return Utility::error(['message' => __('Product has out of stock.')]);
                            }
                        }
                    } else {
                        if ((isset($settings['out_of_stock_threshold']) && ($product->product_stock <= $settings['out_of_stock_threshold']) && $product->stock_order_status == 'not_allow') || ($product->track_stock == 0 && $product->stock_status == 'out_of_stock')) {
                            return Utility::error(['message' => __('Product has out of stock.')]);
                        }
                    }
                    $final_price = floatval($product->final_price) * floatval($qty);
                }
            } else {
                return Utility::error(['message' => __('Product not found.')]);
            }
        }

        $qty = $qty;
        if (module_is_active('SizeGuideline')) {
            if($chart_data)
            {
                $key_name = $product_id . '_' . $variant_id . $chart_data ;
                $cart[$key_name]['size_data'] = $chart_data ?? '';
            }else{
                $key_name = $product_id . '_' . $variant_id;
            }
        }else{
            $key_name = $product_id . '_' . $variant_id;
        }
        $cart[$key_name]['product_id'] = $product_id;
        $cart[$key_name]['variant_id'] = $variant_id;
        $cart[$key_name]['qty'] = $qty;
        $cart[$key_name]['created_at'] = now();
        $cart[$key_name]['store_id'] = $store_id;

        $session_id = session()->getId();
        if (is_null($variant_id)) {
            $variant_id = 0;
        }
        $cart_item = [
            'product_id' => $product_id,
            'variant_id' => $variant_id,
            'qty' => $qty,
            'store_id' => $store_id,
            'cookie_session_id' => $session_id, 
            'created_at' => now(),
        ];
        $cart_Cookie = Cart::forGuestCookie($session_id)->where('store_id',$store_id)->get();
        if (!empty($cart_Cookie)) {
            foreach ($cart_Cookie as $cart_data) {
                if ($cart_data->product_id == $product_id && $cart_data->variant_id == $variant_id) {
                    $new_qty = $cart_data->qty + $qty;
    
                    Cart::where('id', $cart_data->id)->update(['qty' => $new_qty]);
                    $cart_count = Cart::forGuestCookie($cart_item['cookie_session_id'])->count();
                    Cookie::queue('cart', $cart_item['cookie_session_id'], 1440); 
                    return Utility::success(['message' => $product->name . ' quantity updated successfully.', 'count' => $cart_count]);
                }
            }
            Cart::create($cart_item);
            $cart_count = Cart::forGuestCookie($cart_item['cookie_session_id'])->count(); 
            Cookie::queue('cart', $cart_item['cookie_session_id'], 1440);
        } else {
            $cart_count = Cart::forGuestCookie($session_id)->count();
            Cart::create($cart_item);
            Cookie::queue('cart', $session_id, 1440);
        }
        if (!empty($cart_count)) {
            return Utility::success(['message' => $product->name . ' add successfully.', 'count' => $cart_count]);
        } else {
            return Utility::error(['message' => __('Cart is empty.'), 'count' => $cart_count]);
        }
    }

    public static function cart_list_cookie($data, $storeid = '')
    {
        $store = Store::find($storeid);

        $store_id = $store->id ?? getCurrentStore(); $store = $store ?? Store::find($store_id); // GAP-292: recover the store the rest of this method is about; see GuestCartUnresolvableStoreTest
        $Carts = $cart_Cookie = Cookie::get('cart');
        $shipping_price_1 = $data['shipping_final_price'] ?? 0;

        /*
         * `#137` AUDIT, 2026-12-04 -- `(int)` TRUNCATED THE CARRIAGE, AND THE GATEWAY WAS CHARGED
         * THE UNTRUNCATED FIGURE.
         * =========================================================================================
         *
         * MEASURED: `(int) 25.5` is **25**. `$final_total` built from it becomes
         * `total_sub_price`, which the gateway-return handlers write to `orders.final_price`, while
         * the amount actually captured came from `PaymentController::payableForGateway()` --
         * `round($merchandise + (float) $delivery_price - $reward, 2)`, never truncated. The two
         * then disagree by up to 0.99, and `PaymentVerificationService::resolveOrderPaymentStatus()`
         * compares them through `OrderTotalReconciler::amountsMatch()`, which is EXACT minor-unit
         * equality with no tolerance, by design.
         *
         * SO A GOOD CAPTURE LANDED `Pending`. On `khalti`, `nmi` and `paymera` -- the enforced
         * types -- a successful 125.50 charge recorded 125.00, failed the comparison, and
         * `OrderObserver::created()` credits the wallet only for an order already Paid, so **the
         * merchant was never credited for money the shopper really paid**. On the other payment
         * types the order was Paid and the 0.50 simply left the ledger.
         *
         * FRACTIONS ARE ORDINARY, NOT A TYPO. `ShippingMethodController` validates `cost` with
         * `'required'` and no numeric rule, and the Delivery Syria arm computes `weight * cost`,
         * so `cost = '8.50'` over 3 kg is 25.50.
         *
         * WHY NO TEST CAUGHT IT: every end-to-end shipping fixture in the suite uses an
         * integer-valued cost -- `Gap143ShippingTaxOrderTotalsTest` and
         * `ShippingAndTaxReconciliationTest` both use 25.00, `ForeignProductShippingQuoteTest`
         * uses '7.00' -- which makes `(int)` a no-op. The only fractional costs in the suite are in
         * `ShippingMethodTenancyTest`, which never places an order.
         * `Tests\Feature\Commerce\ShippingComponentFidelityTest` uses 25.50 for exactly this
         * reason.
         */
        $shipping_price = (float) $shipping_price_1;
        $coupon_amount = 0;
        Session::forget('coupon_price');
        if (empty($Carts)) {
            $na = [];
            $Carts = json_encode($na);
        }
        $Carts = Cart::forGuestCookie($Carts)->where('store_id',$store_id)->get();
        if (!empty($Carts)) {
            foreach ($Carts as $key => $cart_value) {
                if ($cart_value->store_id != $store_id) {
                    unset($Carts->$key);
                }
            }
        }
        $cart_array = [];
        $original_price = 0;
        $discount_price = 0;
        $final_price = 0;
        $after_discount_final_price = 0;
        $cart_total_qty = 0;
        $cart_final_price = 0;
        $shipping_original_price = 0;
        $tax_price = $total_orignal_price = 0;
        $cart_array['product_list'] = [];
        if (!isset($data['billing_info'])) {
            $country = isset($data['countryId']) ? $data['countryId'] : null;
            $state_id = isset($data['stateId']) ? $data['stateId'] : null;
            $city_id = isset($data['cityId']) ? $data['cityId'] : null;
        } else {
            $other_info = is_string($data['billing_info']) ? (array)json_decode($data['billing_info']) : ($data['billing_info'] ?? []);
            $country = !empty($other_info['delivery_country']) ? $other_info['delivery_country'] : null;
            $state_id = !empty($other_info['delivery_state']) ? $other_info['delivery_state'] : null;
            $city_id = !empty($other_info['delivery_city']) ? $other_info['delivery_city'] : null;
        }

        $coupon_price = 0;
        $tax_id = null;
        $totalQtyDiscount = 0;
        // One entry per cart line, filled by the loop and consumed by the coupon/tax pass after
        // it. See the note at the `$coupon_lines[]` push below (P4-F001 / P4-F062).
        $coupon_lines = [];
        /*
         * THE GUEST TWIN OF GAP-241 / GAP-245. A COOKIE BASKET LINE WHOSE PRODUCT OR VARIANT HAS
         * BEEN DELETED IS DROPPED HERE AND NAMED BACK TO THE SHOPPER, instead of answering 500.
         *
         * RAISED FROM THE CODE WHILE CLOSING THE SIGNED-IN ARM: neither GAP-241 nor GAP-245 names
         * this method -- both describe `ApiController::cart_list()` -- so this is a finding of its
         * own rather than a row being worked. Four unguarded dereferences in the NON-MODULE arm,
         * the one that runs whenever no WorkDo module is loaded: `$cart_product_data->id` and
         * `->variant_id` (the plain branch), `$ProductVariant->variant` and
         * `$ProductVariant->discount_price * $cart_value->qty` (the variant branch), and
         * `$cart_product_data->product_type` on the image block, which runs for BOTH.
         *
         * REACHABLE BY THE SAME MECHANISM, and DRIVEN rather than inferred: `scopeForGuestCookie`
         * keys on `carts.cookie_session_id`, so a guest's basket is real `carts` ROWS, not
         * cookie-encoded data; `carts` has no foreign key onto `products` or `product_variants`
         * and neither model uses `SoftDeletes`. `POST {storeSlug}/cart-list-sidebar` answered
         * HTTP 500 for a guest whose basket held a deleted product -- measured, and the shopper
         * sees it on the cart screen.
         *
         * THE DECISION IS THE SAME ONE, DELIBERATELY: drop the line, name it, recompute. A shopper
         * must not get a different answer to the same problem depending on whether they are signed
         * in, and a divergence between the two arms is the hazard GAP-245 names. Nothing measured
         * argued for a third behaviour here.
         *
         * WHAT THE PREDICATE IS ON THIS ARM, because it is NOT `customer_id` and the global scope
         * is NOT doing it: `Cart` IS in `config/tenancy.php`'s `scoped_models`, but a guest
         * resolves no tenant and `null_tenant => 'open'` makes the scope add NOTHING -- so the
         * explicit `forGuestCookie($cookie)->where('store_id', $store_id)` above is the whole of
         * it. The loop below reads only those rows and adds no new identifier, and two cases in
         * `StorefrontGuestStaleCartLineTest` drive that boundary (another guest's cookie, and a
         * cookie whose basket is in another store) rather than assuming it was left alone.
         *
         * The `continue` goes BEFORE `$cart_product_data` is assigned. Nothing after this loop
         * reads it today -- unlike the signed-in arm, whose tax block does -- but writing a null
         * into it for a dropped line would make that silently false the day something does.
         */
        $unavailable_lines = [];
        /* `INV-006`: READ ONCE, OUTSIDE THE LOOP. A store that does not manage stock refuses
           nothing at checkout, so "In Stock" is the only truthful answer for every one of its
           lines — and asking the `settings` table per line would be a query per basket row. */
        $ssStoreCountsStock = $store !== null
            && \App\Support\Commerce\SaleAvailability::storeCountsStock($store);
        /* `INV-002`: THE BINDING FIGURES FOR THE WHOLE BASKET IN ONE QUERY, read here for the same
           reason the line above is -- one aggregate per basket rather than one per row. Empty for a
           store with no holds, for a store whose policy binds nothing, and for an installation
           where the ledger table does not exist, so every such basket reads exactly as it did
           before the ruling of 2026-12-06. {@see \App\Services\StockHolds::bindingHeldAcross()} */
        $ssBindingHeld = $store === null
            ? []
            : \App\Services\StockHolds::bindingHeldAcross($store->id);
        /* `INV-006`: THE STORE'S PROMISED RESTOCK DATES FOR THE WHOLE BASKET IN ONE QUERY, read
           here for the same reason the two reads above are -- one `settings` read per basket, never
           one per row. Keyed by product id and future-only (`BackorderPromises::promises()` drops a
           lapsed/malformed promise on read), so a line with no promise carries no date. The store is
           the one already resolved for this basket, and feeds both keys set below. */
        $ssPromisedDates = $store === null
            ? []
            : \App\Services\Commerce\BackorderPromises::promises($store->id);
        // GAP-292: `$store` can be null here, and 12 `$store->slug` sites below dereference it.
        if (!empty($Carts) && $store !== null) {
            foreach ($Carts as $key => $cart_value) {
                $variant_name = '';
                $ssLineProduct = Product::find($cart_value->product_id);
                $ssLineVariantId = (int) ($cart_value->variant_id ?? 0);
                $ssLineVariant = $ssLineVariantId > 0 ? ProductVariant::find($ssLineVariantId) : null;

                /*
                 * GAP-280, THE GUEST TWIN -- and the register calls this the WIDER half, because it
                 * is the arm a shopper actually browses.
                 *
                 * Identical rule, identical outcome, one shared predicate: the `Product::find()`
                 * above is unscoped (`Product` carries `StoreScope` and is NOT in
                 * `config/tenancy.php`'s `scoped_models`, so the scope is inert for every
                 * principal), and a guest `carts` row can name a foreign product exactly as a
                 * signed-in one can. Such a line's price was folded into this store's total and the
                 * basket was then refused at checkout -- the dead end GAP-280 records.
                 *
                 * THE STORE IS `$store_id`, WHICH IS THIS ARM'S ROUTE-DERIVED TENANT and the same
                 * value `Cart::forGuestCookie($Carts)->where('store_id', $store_id)` already filtered
                 * the ROWS by. It is `$store->id ?? getCurrentStore()`, and `getCurrentStore()` reads
                 * the DEFAULT (`web`) guard, so for a guest on a `Store::find('')` miss it is null --
                 * `provablyForeign()` then answers FALSE for every line, which is the pre-existing
                 * behaviour unchanged rather than a new refusal. Fail-open here is correct and not
                 * convenient: with no store resolved the row filter above has already matched
                 * nothing, so there is no basket for this question to be asked of.
                 *
                 * `CartLineProduct::provablyForeign()` rather than a fourth inline copy of the rule;
                 * its docblock states the three outcomes and why it copies the checkout gate's
                 * spelling.
                 */
                $ssLineIsForeign = $ssLineProduct !== null
                    && \App\Support\Commerce\CartLineProduct::provablyForeign($ssLineProduct->store_id, $store_id);

                if ($ssLineIsForeign || empty($ssLineProduct) || ($ssLineVariantId > 0 && empty($ssLineVariant))) {
                    /*
                     * THE NAME IS CARRIED ONLY WHEN IT IS THIS STORE'S TO GIVE, and the test is a
                     * PROVABLE MISMATCH rather than equality.
                     *
                     * `Product::find()` here is unscoped -- `Product` carries `StoreScope` through
                     * `BelongsToStore` but is NOT in `scoped_models`, so the scope is inert for
                     * every principal -- and a guest `carts` row can hold a foreign `product_id`
                     * exactly as a signed-in one can (the API writer refuses one; the vendored
                     * module writers do not). Such a line used to answer 500, so naming it
                     * unguarded would trade a crash for a disclosure of another merchant's product
                     * name. That hole was opened and closed on the signed-in arm in the previous
                     * change; it is not repeated here.
                     *
                     * IT COVERS THE DROPPED LINE'S NAME AND NOTHING WIDER. The SURVIVING-line arm
                     * of this same loop still hands a foreign product's `name` (`:578`), `image`
                     * (`:570`/`:573`/`:576`) and price over with no gate, because
                     * `$cart_product_data` is that same unscoped `Product::find()` and
                     * `Product::ProductPrice()` does its own (`Product.php:320`) -- the exact twin
                     * of the signed-in arm's `:917`/`:919`. PRE-EXISTING, wider than what is fixed
                     * here, reported for its own register row, and this comment must not be read
                     * as claiming it.
                     *
                     * Mismatch and not equality because `products.store_id` is NULLABLE
                     * (2023_12_26_092822_create_products_table.php:49) and
                     * `Api\ApiController::productOfCartLineStore()` already accepts a NULL and
                     * refuses only a provable mismatch (GAP-237). Equality would withhold only the
                     * NAME -- the shopper would still get the generic "Some items are no longer
                     * available" message, and no pricing and no flow would change -- so the choice
                     * between them is a message-quality trade and not a safety one.
                     *
                     * SAME ACCEPTED RESIDUAL AS THE SIGNED-IN ARM: a `store_id IS NULL` product
                     * still yields its name, and such products are producible
                     * (`ProductController:912` is `$Product->store_id = getCurrentStore();`, null
                     * for a storeless user). Deliberate, for the reason recorded there.
                     *
                     * BUT THIS ARM IS WEAKER THAN ITS TWIN, AND IN THE FAIL-CLOSED DIRECTION --
                     * worth saying rather than letting it read as the same gate. `$store_id` here
                     * is `$store->id ?? getCurrentStore()`, and `getCurrentStore()` reads the
                     * DEFAULT (`web`) guard, so for a guest on a `Store::find('')` miss it is
                     * null. `(int) null === 0` then matches no real product, so EVERY non-NULL
                     * product's name is withheld. Safe; just a worse message than the signed-in
                     * arm would give in the same state.
                     *
                     * `cart_id` HERE IS THE REAL `carts.id`, which is the same meaning the
                     * signed-in arm's `unavailable_products` carries -- deliberately NOT the loop
                     * index that `product_list.cart_id` uses on this arm (`:559` below). That
                     * asymmetry is recorded at PaymentController.php:2101-2129, where reading the
                     * loop index as a row id released an idempotency claim for every guest;
                     * changing the OLD key is a storefront contract change that comment defers, so
                     * it is left exactly as it was and only the new structure is consistent.
                     */
                    $ssNameIsOurs = ! empty($ssLineProduct)
                        && ($ssLineProduct->store_id === null
                            || (int) $ssLineProduct->store_id === (int) $store_id);

                    /*
                     * `J8` / `GAP-288` — THE GUEST TWIN OF THE SNAPSHOT READ.
                     *
                     * Identical rule to `Api\ApiController::cart_list()`, and present here for the
                     * reason `GAP-281` exists: `CartController::cart_list_sidebar()` picks the arm on
                     * `auth('customers')->guest()`, so naming a delisted product on one arm and not
                     * the other would make ONE route answer two different ways for the same basket.
                     * That read/write disagreement was *created* by the first GAP-241 fix and is not
                     * repeated.
                     *
                     * Read only when the product row is GONE; a deleted variant is still named from
                     * the live row through the gate above. `CartProductSnapshot::forWrite()` is the
                     * only writer and it required an exact store match, so this needs no second
                     * predicate — and this arm's own gate is fail-closed anyway (`$store_id` is
                     * null on a `Store::find('')` miss, so `(int) null === 0` withholds every live
                     * name), which the snapshot does not loosen: a line whose product is gone has no
                     * live name to withhold.
                     */
                    $ssSnapshotName = empty($ssLineProduct)
                        ? \App\Support\Commerce\CartProductSnapshot::nameOn($cart_value)
                        : '';

                    $unavailable_lines[] = [
                        'cart_id' => (int) $cart_value->id,
                        'product_id' => (int) $cart_value->product_id,
                        'variant_id' => $ssLineVariantId,
                        'name' => $ssNameIsOurs ? (string) ($ssLineProduct->name ?? '') : $ssSnapshotName,
                        /* GAP-280's reason is FIRST, for the accuracy argument at the gate above.
                           The existing two values are untouched. */
                        'reason' => $ssLineIsForeign
                            ? 'not_sold_by_this_store'
                            : (empty($ssLineProduct) ? 'product_unavailable' : 'variant_unavailable'),
                    ];

                    continue;
                }

                $cart_product_data = $ssLineProduct;
                if (module_is_active('WholesaleProduct')) {
                    if (!module_is_active('SizeGuideline')) {
                        if (module_is_active('WholesaleProduct')) {
                            $ProductVariant = ProductVariant::find($cart_value->variant_id);
                            $request_value =[
                                'qty' => $cart_value->qty,
                                'varint' => $ProductVariant->variant ?? '',
                                'product_id' => $cart_value->product_id,
                            ];
                            $whole_sale_pricing = \App\Support\Commerce\WholesaleLinePrice::line($cart_product_data, $request_value,$store);
                            if (empty($cart_value->variant_id) && $cart_value->variant_id == 0) {
                                $per_product_discount_price = !empty($cart_product_data->discount_price) ? $cart_product_data->discount_price : 0;
                                $product_discount_price = $per_product_discount_price * $cart_value->qty;

                                $pricing = $whole_sale_pricing['final_price'] ?? $cart_product_data->sale_price;
                                $final_price = $pricing;

                                $product_orignal_price = !empty($whole_sale_pricing['original_price']) ? $whole_sale_pricing['original_price'] : $cart_product_data->price;
                                $total_product_orignal_price = $whole_sale_pricing['original_price'];
                            } else {
                                $ProductVariant = ProductVariant::find($cart_value->variant_id);
                                $variant_name = $ProductVariant->variant;

                                $per_product_discount_price = !empty($ProductVariant->discount_price) ? $ProductVariant->discount_price : 0;
                                $product_discount_price = $ProductVariant->discount_price;

                                $pricing = $whole_sale_pricing['final_price'] ?? $ProductVariant->final_price;
                                
                                $final_price = $pricing;

                                $product_orignal_price = !empty($ProductVariant->original_price) ? $ProductVariant->original_price : 0;
                                $total_product_orignal_price = $whole_sale_pricing['original_price'] ?? $product_orignal_price;
                            }
                        }else{
                            if (empty($cart_value->variant_id) && $cart_value->variant_id == 0) {

                                $per_product_discount_price = !empty($cart_product_data->discount_price) ? $cart_product_data->discount_price : 0;
                                $product_discount_price = $per_product_discount_price * $cart_value->qty;

                                // $final_price = !empty($cart_product_data->sale_price) ? $cart_product_data->sale_price : 0;
                                $final_price = Product::ProductPrice($store->slug, $cart_product_data->id,$cart_product_data->variant_id);
                                $final_price = $final_price * $cart_value->qty;

                                $product_orignal_price = !empty($cart_product_data->price) ? $cart_product_data->price : 0;
                                $total_product_orignal_price = $product_orignal_price * $cart_value->qty;
                            } else {
                                $ProductVariant = ProductVariant::find($cart_value->variant_id);
                                $variant_name = $ProductVariant->variant;

                                $per_product_discount_price = !empty($ProductVariant->discount_price) ? $ProductVariant->discount_price : 0;
                                $product_discount_price = $ProductVariant->discount_price * $cart_value->qty;

                                // $final_price = !empty($ProductVariant->final_price) ? $ProductVariant->final_price : 0;
                                $final_price = Product::ProductPrice($store->slug, $cart_product_data->id,$ProductVariant->id);
                                $final_price = $final_price * $cart_value->qty;

                                $product_orignal_price = !empty($ProductVariant->original_price) ? $ProductVariant->original_price : 0;
                                $total_product_orignal_price = $product_orignal_price * $cart_value->qty;
                            }
                        }
                    } else {
                        if (module_is_active('WholesaleProduct')) {
                            $ProductVariant = ProductVariant::find($cart_value->variant_id);
                            $request_value =[
                                'qty' => $cart_value->qty,
                                'varint' => $ProductVariant->variant ?? '',
                                'product_id' => $cart_value->product_id,
                            ];
                            $whole_sale_pricing = \App\Support\Commerce\WholesaleLinePrice::line($cart_product_data, $request_value,$store);
                            if (empty($cart_value->variant_id) && $cart_value->variant_id == 0) {
                                $per_product_discount_price = !empty($cart_product_data->discount_price) ? $cart_product_data->discount_price : 0;
                                $product_discount_price = $per_product_discount_price;

                                $pricing = $whole_sale_pricing['final_price'] ?? $cart_product_data->sale_price;
                                $pricing = Product::ProductPrice($store->slug, $cart_product_data->id,0);
                                $final_price = $pricing;

                                $product_orignal_price = !empty($whole_sale_pricing['original_price']) ? $whole_sale_pricing['original_price'] : $cart_product_data->price;
                                $total_product_orignal_price = $whole_sale_pricing['original_price'] ?? $product_orignal_price;
                            } else {
                                $ProductVariant = ProductVariant::find($cart_value->variant_id);
                                $variant_name = $ProductVariant->variant;

                                $per_product_discount_price = !empty($ProductVariant->discount_price) ? $ProductVariant->discount_price : 0;
                                $product_discount_price = $ProductVariant->discount_price;

                                // $pricing = $whole_sale_pricing['final_price'] ?? $ProductVariant->final_price;
                                $pricing = Product::ProductPrice($store->slug, $cart_product_data->id,$ProductVariant->id);
                                $final_price = $pricing;

                                $product_orignal_price = !empty($ProductVariant->original_price) ? $ProductVariant->original_price : 0;
                                $total_product_orignal_price = $whole_sale_pricing['original_price'];
                            }
                        }
                        if (module_is_active('SizeGuideline')) {
                            $request_value =[
                                'qty' => $cart_value->qty,
                                'varint' => $ProductVariant->variant ?? '',
                                'product_id' => $cart_value->product_id,
                                'size_data' => $cart_value->size_data ?? '',
                            ];
                            if(isset($cart_value->size_data))
                                {
                                $size_price = \Workdo\SizeGuideline\app\Models\SizeGuideline::Size_Product_price($cart_product_data, $request_value,$store);
                                if (empty($cart_value->variant_id) && $cart_value->variant_id == 0) {
                                    $per_product_discount_price = !empty($cart_product_data->discount_price) ? $cart_product_data->discount_price : 0;
                                    $product_discount_price = $per_product_discount_price;

                                    $pricing = $size_price['final_price'] ?? $cart_product_data->sale_price;
                                    $final_price = $pricing;

                                    $product_orignal_price = !empty($size_price['original_price']) ? $size_price['original_price'] : $cart_product_data->price;
                                    $total_product_orignal_price = $size_price['original_price'];
                                } else {
                                    $ProductVariant = ProductVariant::find($cart_value->variant_id);
                                    $variant_name = $ProductVariant->variant;

                                    $per_product_discount_price = !empty($ProductVariant->discount_price) ? $ProductVariant->discount_price : 0;
                                    $product_discount_price = $ProductVariant->discount_price;

                                    $pricing = $size_price['final_price'] ?? $ProductVariant->final_price;
                                    $final_price = $pricing;

                                    $product_orignal_price = !empty($ProductVariant->original_price) ? $ProductVariant->original_price : 0;
                                    $total_product_orignal_price = $size_price['original_price'];
                                }
                            }else{
                                if (empty($cart_value->variant_id) && $cart_value->variant_id == 0) {

                                    $per_product_discount_price = !empty($cart_product_data->discount_price) ? $cart_product_data->discount_price : 0;
                                    $product_discount_price = $per_product_discount_price * $cart_value->qty;

                                    // $final_price = !empty($cart_product_data->sale_price) ? $cart_product_data->sale_price : 0;
                                    $final_price = Product::ProductPrice($store->slug, $cart_product_data->id,0);
                                    $final_price = $final_price * $cart_value->qty;

                                    $product_orignal_price = !empty($cart_product_data->price) ? $cart_product_data->price : 0;
                                    $total_product_orignal_price = $product_orignal_price * $cart_value->qty;
                                } else {
                                    $ProductVariant = ProductVariant::find($cart_value->variant_id);
                                    $variant_name = $ProductVariant->variant;

                                    $per_product_discount_price = !empty($ProductVariant->discount_price) ? $ProductVariant->discount_price : 0;
                                    $product_discount_price = $ProductVariant->discount_price * $cart_value->qty;

                                    // $final_price = !empty($ProductVariant->final_price) ? $ProductVariant->final_price : 0;
                                    $final_price = Product::ProductPrice($store->slug, $cart_product_data->id,$ProductVariant->id);
                                    $final_price = $final_price * $cart_value->qty;

                                    $product_orignal_price = !empty($ProductVariant->original_price) ? $ProductVariant->original_price : 0;
                                    $total_product_orignal_price = $product_orignal_price * $cart_value->qty;
                                }
                            }
                        }
                    }
                } elseif (module_is_active('SizeGuideline')) {
                    if (module_is_active('SizeGuideline')) {
                        $request_value =[
                            'qty' => $cart_value->qty,
                            'varint' => $ProductVariant->variant ?? '',
                            'product_id' => $cart_value->product_id,
                            'size_data' => $cart_value->size_data ?? '',
                        ];
                        if(isset($cart_value->size_data))
                            {
                            $size_price = \Workdo\SizeGuideline\app\Models\SizeGuideline::Size_Product_price($cart_product_data, $request_value,$store);
                            if (empty($cart_value->variant_id) && $cart_value->variant_id == 0) {
                                $per_product_discount_price = !empty($cart_product_data->discount_price) ? $cart_product_data->discount_price : 0;
                                $product_discount_price = $per_product_discount_price;

                                $pricing = $size_price['final_price'] ?? $cart_product_data->sale_price;
                                $final_price = $pricing;

                                $product_orignal_price = !empty($size_price['original_price']) ? $size_price['original_price'] : $cart_product_data->price;
                                $total_product_orignal_price = $size_price['original_price'];
                            } else {
                                $ProductVariant = ProductVariant::find($cart_value->variant_id);
                                $variant_name = $ProductVariant->variant;

                                $per_product_discount_price = !empty($ProductVariant->discount_price) ? $ProductVariant->discount_price : 0;
                                $product_discount_price = $ProductVariant->discount_price;

                                $pricing = $size_price['final_price'] ?? $ProductVariant->final_price;
                                $final_price = $pricing;

                                $product_orignal_price = !empty($ProductVariant->original_price) ? $ProductVariant->original_price : 0;
                                $total_product_orignal_price = $size_price['original_price'];
                            }
                        }else{
                            if (empty($cart_value->variant_id) && $cart_value->variant_id == 0) {

                                $per_product_discount_price = !empty($cart_product_data->discount_price) ? $cart_product_data->discount_price : 0;
                                $product_discount_price = $per_product_discount_price * $cart_value->qty;

                                // $final_price = !empty($cart_product_data->sale_price) ? $cart_product_data->sale_price : 0;
                                $final_price = Product::ProductPrice($store->slug, $cart_product_data->id,0);
                                $final_price = $final_price * $cart_value->qty;

                                $product_orignal_price = !empty($cart_product_data->price) ? $cart_product_data->price : 0;
                                $total_product_orignal_price = $product_orignal_price * $cart_value->qty;
                            } else {
                                $ProductVariant = ProductVariant::find($cart_value->variant_id);
                                $variant_name = $ProductVariant->variant;

                                $per_product_discount_price = !empty($ProductVariant->discount_price) ? $ProductVariant->discount_price : 0;
                                $product_discount_price = $ProductVariant->discount_price * $cart_value->qty;

                                // $final_price = !empty($ProductVariant->final_price) ? $ProductVariant->final_price : 0;
                                $final_price = Product::ProductPrice($store->slug, $cart_product_data->id,$ProductVariant->id);
                                $final_price = $final_price * $cart_value->qty;

                                $product_orignal_price = !empty($ProductVariant->original_price) ? $ProductVariant->original_price : 0;
                                $total_product_orignal_price = $product_orignal_price * $cart_value->qty;
                            }
                        }
                    }else{
                        if (empty($cart_value->variant_id) && $cart_value->variant_id == 0) {

                            $per_product_discount_price = !empty($cart_product_data->discount_price) ? $cart_product_data->discount_price : 0;
                            $product_discount_price = $per_product_discount_price * $cart_value->qty;
                            $final_price = Product::ProductPrice($store->slug, $cart_product_data->id,$cart_product_data->variant_id);
                            $final_price = $final_price * $cart_value->qty;

                            $product_orignal_price = !empty($cart_product_data->price) ? $cart_product_data->price : 0;
                            $total_product_orignal_price = $product_orignal_price * $cart_value->qty;
                        } else {
                            $ProductVariant = ProductVariant::find($cart_value->variant_id);
                            $variant_name = $ProductVariant->variant;

                            $per_product_discount_price = !empty($ProductVariant->discount_price) ? $ProductVariant->discount_price : 0;
                            $product_discount_price = $ProductVariant->discount_price * $cart_value->qty;
                            $final_price = Product::ProductPrice($store->slug, $cart_product_data->id,$cart_product_data->variant_id);
                            $final_price = $final_price * $cart_value->qty;

                            $product_orignal_price = !empty($ProductVariant->original_price) ? $ProductVariant->original_price : 0;
                            $total_product_orignal_price = $product_orignal_price * $cart_value->qty;
                        }
                    }
                } else {
                    if (empty($cart_value->variant_id) && $cart_value->variant_id == 0) {

                        $per_product_discount_price = !empty($cart_product_data->discount_price) ? $cart_product_data->discount_price : 0;
                        $product_discount_price = $per_product_discount_price * $cart_value->qty;
                        $final_price = Product::ProductPrice($store->slug, $cart_product_data->id,$cart_product_data->variant_id);
                        $final_price = $final_price * $cart_value->qty;

                        $product_orignal_price = !empty($cart_product_data->price) ? $cart_product_data->price : 0;
                        $total_product_orignal_price = $product_orignal_price * $cart_value->qty;
                    } else {
                        $ProductVariant = ProductVariant::find($cart_value->variant_id);
                        $variant_name = $ProductVariant->variant;

                        $per_product_discount_price = !empty($ProductVariant->discount_price) ? $ProductVariant->discount_price : 0;
                        $product_discount_price = $ProductVariant->discount_price * $cart_value->qty;
                        $final_price = Product::ProductPrice($store->slug, $cart_product_data->id,$ProductVariant->id);
                        $final_price = $final_price * $cart_value->qty;

                        $product_orignal_price = !empty($ProductVariant->original_price) ? $ProductVariant->original_price : 0;
                        $total_product_orignal_price = $product_orignal_price * $cart_value->qty;
                    }
                }
                $cart_array['product_list'][$key]['cart_id'] = $key;
                $cart_array['product_list'][$key]['cart_created'] = $cart_value->created_at;
                $cart_array['product_list'][$key]['product_id'] = $cart_value->product_id;
                
                // Handle digital product images
                if ($cart_product_data->product_type === 'digital') {
                    if (class_exists('\Workdo\DigitalProduct\app\Models\DigitalProductImage')) {
                        $digitalImage = \Workdo\DigitalProduct\app\Models\DigitalProductImage::where('product_id', $cart_product_data->id)->first();
                        if ($digitalImage && !empty($digitalImage->image_path)) {
                            $cart_array['product_list'][$key]['image'] = $digitalImage->image_path;
                        } else {
                            $cart_array['product_list'][$key]['image'] = !empty($cart_product_data->cover_image_path) ? $cart_product_data->cover_image_path : ' ';
                        }
                    } else {
                        $cart_array['product_list'][$key]['image'] = !empty($cart_product_data->cover_image_path) ? $cart_product_data->cover_image_path : ' ';
                    }
                } else {
                    $cart_array['product_list'][$key]['image'] = !empty($cart_product_data->cover_image_path) ? $cart_product_data->cover_image_path : ' ';
                }
                $cart_array['product_list'][$key]['name'] = !empty($cart_product_data->name) ? $cart_product_data->name : ' ';
                $cart_array['product_list'][$key]['orignal_price'] = SetNumber((float) $product_orignal_price);
                $cart_array['product_list'][$key]['total_orignal_price'] = SetNumber((float) $total_product_orignal_price);
                // $cart_array['product_list'][$key]['per_product_discount_price'] = SetNumber($per_product_discount_price);
                // $cart_array['product_list'][$key]['discount_price'] = SetNumber($product_discount_price);
                $cart_array['product_list'][$key]['final_price'] = SetNumber($final_price);
                $cart_array['product_list'][$key]['qty'] = $cart_value->qty;
                $cart_array['product_list'][$key]['variant_id'] = $cart_value->variant_id;
                $cart_array['product_list'][$key]['variant_name'] = $variant_name;
                $cart_array['product_list'][$key]['return'] = 0;
                $cart_array['product_list'][$key]['shipping_price'] = $shipping_price;

                /*
                 * `INV-006` / `INV-004` — WHAT THE SHOPPER IS BUYING, SAID AGAIN WHERE THEY PAY.
                 *
                 * TWO ADDITIVE KEYS. No existing key moves, which is the rule every addition to
                 * this payload has followed (`unavailable_products` and `net_product_price` are the
                 * precedents) — the storefront views read these by name and nothing else does.
                 *
                 * THE SAME PREDICATE AS THE PRODUCT PAGE, from the one class that owns it, so the
                 * basket cannot disagree with the page the shopper came from. A second condition
                 * here is how `product-detail.blade.php` came to print "In Stock" at minus three.
                 *
                 * AND THE GUEST ARM IS NOT THE ONLY ARM. `CartController::cart_list_sidebar()`
                 * reads THIS method for a guest and `Api\ApiController::cart_list()` for a signed-in
                 * shopper, and both feed the same three views — so the identical pair of keys is
                 * written there too. Changing one would leave half the shoppers untold, which is
                 * the measured shape of GAP-241's own first fix.
                 */
                $ssLineAvailability = \App\Support\Commerce\SaleAvailability::forCartLine(
                    $ssLineProduct,
                    $ssLineVariant,
                    $ssStoreCountsStock,
                    /* THE BASKET IS WHERE A SHOPPER IS ABOUT TO COMMIT, so it asks. A catalogue
                       listing passes nothing and stays one query per page. */
                    (int) ($ssBindingHeld[\App\Services\StockHolds::lineKey(
                        (int) $cart_value->product_id,
                        $ssLineVariantId
                    )] ?? \App\Support\Commerce\InventoryQuantities::NO_HOLDS),
                    /* `INV-006` (i): the PARENT product's promised date — the promise is keyed on the
                       product, so a variant line carries its parent's. `SaleAvailability` surfaces it
                       only when the line is actually a backorder. */
                    $ssPromisedDates[(int) $cart_value->product_id] ?? null
                );
                $cart_array['product_list'][$key]['availability'] = $ssLineAvailability['state'];
                $cart_array['product_list'][$key]['availability_note'] =
                    \App\Support\Commerce\SaleAvailability::note($ssLineAvailability['state']);
                /*
                 * `INV-006` DISPLAY KEY (wave-3) — the promised date, keyed by PRODUCT id because
                 * `BackorderPromises` records no variant-level promise; a variant backorder shows the
                 * product's restock date. `''` for every other state. The date VALUE never grants a
                 * sale -- `SaleAvailability::promisedArrivalNote()` is the display gate and the
                 * engine's permission stays `BackorderPolicy::permitsOversell()`. Read by the
                 * storefront cart/checkout partials.
                 */
                $cart_array['product_list'][$key]['availability_promised_date'] =
                    $ssLineAvailability['state'] === \App\Support\Commerce\SaleAvailability::BACKORDER
                        ? (string) ($ssPromisedDates[(int) $cart_value->product_id] ?? '')
                        : '';
                /* `INV-006` (i) FREEZE KEY (wave-4 wiring): one more additive key, written ONLY when
                   the line is a backorder with a promise. Set-only-when-present so an ordinary line
                   and a pre-feature basket are byte-identical, and the key flows into
                   `orders.product_json` verbatim for the order record to read back. */
                if ($ssLineAvailability['promised'] !== null) {
                    $cart_array['product_list'][$key][\App\Support\Commerce\SaleAvailability::PROMISED_KEY] =
                        $ssLineAvailability['promised'];
                }

                /*
                 * `J62` / `PRD-005` CLAUSE (ii) — WHICH BUNDLE THIS LINE CAME FROM, AND WHAT WAS CHOSEN.
                 *
                 * ONE ADDITIVE KEY, and it is how the directive's *"order integration"* is delivered
                 * with no change to any order writer: `orders.product_json` is `json_encode()` of this
                 * very `product_list`, in `PaymentController`, `Api\ApiController::place_order()` and
                 * the seven gateway return handlers — so a key added here is on every line of every
                 * order placed afterwards. There are nine near-copies of that checkout block and a
                 * change to one of them would have to be a change to all nine; this is none of them.
                 * `App\Support\Commerce\BundleOrderLine` is what reads it back on the two order
                 * screens, and `availability` / `availability_note` are the precedent for exactly this
                 * (`INV-006`: *"`place_order()` writes product_json from the cart list verbatim"*).
                 *
                 * `[]` FOR AN ORDINARY LINE, and `[]` when `carts.bundle_selection` has not been
                 * created — `CartBundleSelection::on()` asks the live schema first — so no client's
                 * reading of an existing key moves and a pre-feature basket is unchanged.
                 *
                 * AND THE GUEST ARM IS NOT THE ONLY ARM. `CartController::cart_list_sidebar()` reads
                 * `Cart::cart_list_cookie()` for a guest and THIS method for a signed-in shopper, and
                 * both feed the same three basket views — so the identical key is written there too.
                 * Changing one would leave half the shoppers' baskets unable to show a bundle, which is
                 * the measured shape of `GAP-241`'s own first fix.
                 */
                $cart_array['product_list'][$key]['bundle'] =
                    \App\Support\Commerce\CartBundleSelection::on($cart_value);

                /*
                 * `PRD-004` CHOICE HALF — WHAT THE SHOPPER ASKED FOR, RECORDED WITH THE LINE.
                 *
                 * ONE ADDITIVE KEY, written by BOTH cart readers, which is how
                 * *«حفظ خيارات التخصيص … في سجل الطلب»* reaches `orders.product_json` with no
                 * change to any of the nine near-copies of the checkout block.
                 * `App\Support\Catalogue\CartCustomisationLine` carries the whole argument,
                 * including why the price is not here and why the tenant comes off the row.
                 *
                 * A SNAPSHOT AND NOT A LATER QUERY, for a reason this feature created: two
                 * differently-engraved copies of one product are now two basket lines, and
                 * `ProductCustomisations::attachCartToOrder()` nulls `cart_id` as it stamps
                 * `order_id`, so after checkout the rows no longer say which LINE each answer came
                 * from. `App\Support\Catalogue\CustomisationOrderLine` reads this back.
                 *
                 * `[]` for an ordinary line and `[]` with the tables absent, so no existing key
                 * moves — `availability` and `bundle` above are the precedent.
                 */
                $cart_array['product_list'][$key]['customisation'] =
                    \App\Support\Catalogue\CartCustomisationLine::forLine($cart_value);

                if (is_string($total_product_orignal_price)) {
                    if (is_string($total_product_orignal_price)) {
                        preg_match('/\d+/', $total_product_orignal_price, $matches);
                        $total_product_orignal_price = (int)$matches[0];
                    }
                }
                if (module_is_active('ProductPricing')) {
                    $admin  = User::find($store->created_by ?? null) ?? null;
                    $plan   = Plan::find($admin->plan_id ?? null) ?? null;
                    $productPricingRules    = \Workdo\ProductPricing\app\Models\ProductPricingRule::where('store_id',$store->id)->get();
                    if (isset($plan->modules) && strpos($plan->modules, 'ProductPricing') !== false && count($productPricingRules) != 0 && empty($cart_value->variant_id) && $cart_value->variant_id == 0){
                        $product_list_values = [
                            'product_discount_price'        => $product_discount_price,
                            'final_price'                   => $final_price,
                            'product_orignal_price'         => $product_orignal_price,
                            'total_product_orignal_price'   => $total_product_orignal_price,
                        ];
                        $productPricing = \Workdo\ProductPricing\app\Models\ProductPricingRule::productPricingApply($Carts,$cart_value,$store,$cart_product_data,$product_list_values,$totalQtyDiscount);
                        $product_discount_price = $productPricing['product_discount_price'];
                        $final_price            = $productPricing['final_price'];
                        if ($productPricing['product_json_check'] == true && $productPricing['condition_json_check'] == true) {
                            $cart_array['product_list'][$key]['sale_price'] = $final_price ?? 0;
                            $cart_array['product_list'][$key]['apply_conditions'] = $productPricing['apply_conditions'] ?? [];
                            if(isset($productPricing['qty_json'])){
                                $cart_array['product_list'][$key]['qty_json'] = $productPricing['qty_json'] ?? [];
                            }
                            if(isset($productPricing['totalQtyDiscount'])){
                                $totalQtyDiscount += $productPricing['totalQtyDiscount'];
                            }
                        }
                    }
                }

                $discount_price += $product_discount_price;
                $cart_total_qty += $cart_value->qty;

                /*
                 * `PRICE-003` / `PRD-004` — THE SURCHARGE JOINS THE LINE, HERE AND IN THE TWIN.
                 * =========================================================================
                 *
                 * The recorded per-UNIT amounts on this line, summed and multiplied by the line's
                 * quantity by {@see \App\Support\Catalogue\CustomisationSurcharge}, which is the
                 * one place that arithmetic lives. `'0.00'` for an ordinary line, for a line whose
                 * fields carry no charge, and for every basket on a tree where the column does not
                 * exist -- so a basket that carried no surcharge charges exactly what it charged
                 * before this slice, which is the guarantee the migration's header makes.
                 *
                 * ---------------------------------------------------------------------------
                 * WHY HERE, AFTER THE PRODUCT-PRICING BLOCK AND IMMEDIATELY BEFORE THE ACCUMULATOR
                 * ---------------------------------------------------------------------------
                 *
                 * A SURCHARGE IS NOT A DISCOUNT LAYER. `DiscountStackPolicy::LAYERS` holds five
                 * DISCOUNTS that COMPETE -- exactly one decides the unit price -- and this is an
                 * ADDITION that applies after whichever won. Putting it above the ProductPricing
                 * block would let that module's `productPricingApply()` REPLACE `$final_price` and
                 * silently discard the extra; putting it below is what makes "engraving costs the
                 * same on a sale item as on a full-price one" true -- a sale decides the unit price and the
                 * extra is added to whatever that price turned out to be.
                 *
                 * A COUPON IS NOT A SALE HERE, AND THIS COMMENT CLAIMED OTHERWISE UNTIL 2026-12-16. The
                 * coupon is allocated across the basket AFTER this loop, over
                 * `$coupon_lines[]['final_price']`, which carries the extra -- so a personalisation IS
                 * inside the discountable subtotal and inside the `minimum_spend` gate. That is the
                 * conventional reading, and it is also the one the ORDER path already takes:
                 * `PaymentController::processCoupon()` is handed `$cart_array['final_price']`, which this
                 * loop builds. The claim that the extra "cannot be gamed by stacking a coupon onto a
                 * made-to-order extra" was aspirational prose about code that did the opposite, found by
                 * the independent review of this slice. It is CORRECTED here, and in
                 * {@see \App\Support\Catalogue\CustomisationSurcharge}'s header, rather than
                 * implemented: excluding it would need a second definition of the basket and would leave
                 * the order path disagreeing with the basket it priced.
                 *
                 * ---------------------------------------------------------------------------
                 * TWO WRITES, AND THE LINE KEY IS INCREMENTED RATHER THAN RECOMPUTED
                 * ---------------------------------------------------------------------------
                 *
                 * The accumulator gets the amount, and so does the line's own `final_price` key --
                 * otherwise the basket total and the row a shopper reads would disagree by exactly the
                 * surcharge. INCREMENTED, because that key was written EARLIER in this loop and
                 * `productPricingApply()` may have changed `$final_price` since without updating
                 * it. That divergence is pre-existing and is NOT this slice's to resolve; adding to
                 * both leaves it exactly as it was and puts the surcharge in both.
                 *
                 * `number_format()` AND NOT `SetNumber()`, WHICH IS A MEASURED TRAP RATHER THAN A
                 * PREFERENCE. `SetNumber()`'s string branch is `preg_match('/\d+/', $number)`, so
                 * handed the 2-dp STRING this key already holds it reads `"57.50"` as `57` and
                 * returns `"57.00"` -- it would eat the cents of every line it re-formatted. The
                 * float cast here is safe because the key holds a plain `number_format(x, 2)`
                 * string with its separators already stripped.
                 */
                $ssLineSurcharge = \App\Support\Catalogue\CustomisationSurcharge::forEntries(
                    $cart_array['product_list'][$key]['customisation'] ?? [],
                    (int) $cart_value->qty
                );

                if (\App\Support\Catalogue\CustomisationSurcharge::isCharged($ssLineSurcharge)) {
                    $final_price += (float) $ssLineSurcharge;
                    $cart_array['product_list'][$key]['final_price'] = number_format(
                        (float) ($cart_array['product_list'][$key]['final_price'] ?? 0) + (float) $ssLineSurcharge,
                        2,
                        '.',
                        ''
                    );
                }

                $cart_final_price += $final_price;
                $original_price += $total_product_orignal_price;
                $shipping_original_price += $shipping_price;

                /*
                 * THE COUPON AND THE TAX ARE DECIDED AFTER THIS LOOP, NOT INSIDE IT.  P4-F001 /
                 * P4-F062. Both used to run here, per line, and a `flat` coupon was therefore
                 * subtracted once PER LINE -- see App\Services\Commerce\CouponBasketAllocator for
                 * the measurement (a 120.00 basket wrote a COD order of 0.00).
                 *
                 * A basket-wide bound cannot be computed from one line, and neither can the
                 * `minimum_spend` / `maximum_spend` gate, so the line is recorded and both are
                 * applied below once `$cart_final_price` holds the whole pre-coupon subtotal.
                 *
                 * TAX MOVES WITH IT DELIBERATELY: tax was, and still is, computed on the line price
                 * AFTER its share of the coupon. Leaving tax here would have taxed the undiscounted
                 * line and changed every taxed basket's total.
                 */
                $coupon_lines[] = [
                    'final_price' => $final_price,
                    /*
                     * `PRICE-003`: the extra is recorded SEPARATELY as well, because the decomposition
                     * below needs this line's figure WITHOUT it. `final_price` above carries it, which
                     * is what the shopper is charged; see the note at the tax pass for the measured
                     * reason the two figures are not the same one.
                     */
                    'surcharge' => (float) $ssLineSurcharge,
                    'product_id' => $cart_product_data->id,
                    'category_id' => $cart_product_data->category_id,
                    'tax_id' => $cart_product_data->tax_id ?? null,
                    // GAP-143 (a) / S21.4: the decomposition asks the shipped engine what IT
                    // answers for this line and compares, so it needs the variant and the quantity
                    // the line was priced with. See SingleTaxApplication::lineComponents().
                    'variant_id' => $cart_value->variant_id,
                    'qty' => $cart_value->qty,
                ];
            }
        }

        /*
         * THE GUEST TWIN, SECOND HALF: THE PAYLOAD KEEPS THE SHAPE ITS CONSUMERS READ.
         *
         * `product_list` is keyed by the cart collection's index, so the `continue` above leaves a
         * GAP and `json_encode` then emits a JSON OBJECT instead of an array. On this arm there is
         * a second invariant on top of that: `:559` sets `['cart_id'] = $key`, so `cart_id` IS the
         * position today, and four storefront views render it into `data-id` / `cart-id`. Dropping
         * a line without renumbering would break that silently.
         *
         * RENUMBERING IS SAFE, AND THAT IS MEASURED RATHER THAN ASSUMED. On the GUEST branch
         * `CartController::change_cart:188-200` ignores the posted `cart_id` entirely and keys on
         * `product_id`/`variant_id` (which the same views also render), so the quantity and remove
         * paths cannot be affected by it. Renumbering therefore PRESERVES what `cart_id` means on
         * this arm -- the loop index of the list it labels -- rather than changing it; making it a
         * real `carts.id` is the storefront contract change PaymentController.php:2126-2129
         * explicitly defers, and it is NOT done here.
         *
         * `cart_total_product` moves with the list for the same reason as on the signed-in arm:
         * it was `$Carts->count()`, the raw rows, and `CartController::cart_list_sidebar:111`
         * hands it to the sidebar heading that sits directly above a `@foreach` over this list.
         * Identical for a basket with nothing stale in it.
         */
        $cart_array['product_list'] = array_values($cart_array['product_list']);

        foreach ($cart_array['product_list'] as $ssPosition => $ssLine) {
            $cart_array['product_list'][$ssPosition]['cart_id'] = $ssPosition;
        }

        $cart_array['unavailable_products'] = $unavailable_lines;
        $cart_array['unavailable_message'] = '';

        if (! empty($unavailable_lines)) {
            $cart_array['unavailable_message'] =
                \App\Support\Commerce\UnavailableCartLines::message($unavailable_lines);
        }

        /*
         * SECOND PASS: ONE COUPON ACROSS THE BASKET, THEN TAX ON WHAT IS LEFT.  P4-F001 / P4-F062.
         *
         * `$cart_final_price` is the pre-coupon subtotal -- the loop above accumulated it BEFORE the
         * coupon block used to run -- so it is the right baseline for both the spend gate and the
         * `flat` allowance.
         *
         * The lookup is the same store-scoped predicate as before -- `$store_id`, the same variable,
         * verified against the diff -- hoisted out of the loop it used to be re-run in
         * (P01-SEC-14 D2, preserved exactly).
         *
         * THE REASON THIS USED TO GIVE FOR READING `$store_id` WAS WRONG, and it is corrected here
         * rather than carried forward: it said `Store::find($storeid)` above can return null "and a
         * predicate on a null store matches nothing". `$store_id` is not null in that case --
         * `:242` is `$store->id ?? getCurrentStore()`, so a null `$store` means the AMBIENT tenant,
         * not no tenant. The predicate is nonetheless self-consistent, because the cart rows at
         * `:253` are selected with the same `$store_id`: basket and coupon come from one store.
         * A null `$store` is reachable -- `PaymentController.php:3130`,
         * `PayUPaymentController.php:352` and `PaiementProPaymentController.php:557` all call this
         * with `$store->id ?? ''`, and `Store::find('')` is null. Found by independent review.
         */
        /*
         * `MKT-003` -- BOGO RESOLVES FIRST, AND THE COUPON THEN APPLIES TO WHAT REMAINS PAYABLE.
         *
         * Owner ruling of 2026-12-06. The order is not a preference: `$cart_final_price` below is
         * the coupon's spend gate AND the base of its `flat` allowance, so a coupon resolved first
         * would be measured against a subtotal the shopper is not going to pay. Reducing the line
         * figures here means every consumer downstream -- the coupon allocator, the tax
         * decomposition, `place_order`, which prices through this very method -- sees the basket as
         * it will be charged, with no second discount engine and no new concept to read.
         *
         * THE VARIANT LINES ARE INCLUDED, WHICH IS THE WHOLE POINT OF THE ROW. The vendored
         * `ProductPricing` engine is skipped for them (it contains the string `variant` zero times
         * in 9,051 lines and would price them off the product row), so `MKT-003` recorded for a year
         * that BOGO does not apply to variant products at all. {@see \App\Support\Promotions\BogoRule}
         * carries the measurement and the one-authority boundary.
         */
        $ssBogoRule = \App\Support\Promotions\BogoRule::forStore((int) $store_id);

        $ssBogo = \App\Support\Promotions\BogoRule::standsDownFor((int) $store_id)
            ? \App\Services\Commerce\BogoBasketAllocator::none()
            : \App\Services\Commerce\BogoBasketAllocator::forBasket($ssBogoRule, $coupon_lines);

        foreach ($coupon_lines as $ssIndex => $ssBogoLine) {
            $ssFree = $ssBogo->discountForLine($ssIndex);

            if ($ssFree <= 0.0) {
                continue;
            }

            $coupon_lines[$ssIndex]['final_price'] = max(0.0, (float) $ssBogoLine['final_price'] - $ssFree);
            /*
             * THE LINE IS CARRIED AS A DISCOUNT, NOT AS A LOWER PRICE, AND THE DIFFERENCE IS REAL
             * MONEY. Measured 2026-12-06 on a 10% exclusive band.
             *
             * `SingleTaxApplication::lineComponents()` decides whether a line carries an embedded
             * band by ASKING `Product::ProductPrice()` for the line and comparing its answer with
             * the `pre_discount` it was handed -- the self-check that keeps it from inverting a
             * price another engine produced. Reducing `final_price` alone therefore makes the
             * comparison FAIL: the engine answers 330.00, the cart hands it 220.00, the line is
             * reported as carrying no band, and the band is ADDED on top instead of extracted --
             * 22.00 of tax where 20.00 is owed, on a basket whose Total row says 220.00. A
             * promotion silently became a tax rise and an incoherent totals column.
             *
             * So the per-line figure is ALSO kept, and the tax call below adds it back into
             * `pre_discount` while adding it to `discount` -- exactly how the coupon's share is
             * already carried. `grossAfterDiscount` is unchanged, the self-check matches the engine
             * again, and the band is extracted from what the shopper actually pays.
             * `BogoBasketPricingTest::test_the_promotion_reduces_what_is_taxed_and_not_only_the_total`
             * pins both figures.
             */
            $coupon_lines[$ssIndex]['bogo_discount'] = $ssFree;

            if (isset($cart_array['product_list'][$ssIndex])) {
                $cart_array['product_list'][$ssIndex]['bogo_discount'] = SetNumber($ssFree);
            }
        }

        $ssBogoPrice = $ssBogo->total();
        $cart_final_price = max(0.0, (float) $cart_final_price - $ssBogoPrice);

        $coupon = null;

        if (isset($data['coupon_code'])) {
            // P01-SEC-14 C4: portable exact-code match. See Coupon::findByExactCode.
            $coupon = Coupon::findByExactCode(
                $data['coupon_code'],
                fn ($query) => $query->where('store_id', $store_id)
                    ->whereDate('coupon_expiry_date', '>=', now()->toDateString())
            );
        }

        /*
         * `P4-F151`: the eligible mass, so a `flat` coupon that excludes sale items is spread over
         * the lines it may discount rather than over the whole basket. `FlashSaleExemption` answers
         * the full subtotal when the flag is off, which is every basket until a merchant sets it,
         * so this changes no existing figure. The mapping is this reader's own line shape; the
         * arithmetic is the shared helper's.
         */
        $ssEligiblePairs = [];
        $ssUnitTriples = [];

        foreach ($coupon_lines as $ssLine) {
            $ssEligiblePairs[] = [$ssLine['product_id'] ?? null, $ssLine['final_price'] ?? 0];
            $ssUnitTriples[] = [
                $ssLine['product_id'] ?? null,
                $ssLine['qty'] ?? 0,
                $ssLine['category_id'] ?? null,
            ];
        }

        $allocator = \App\Services\Commerce\CouponBasketAllocator::forBasket(
            $coupon,
            (float) $cart_final_price,
            \App\Support\Commerce\FlashSaleExemption::eligibleSubtotal($coupon, $ssEligiblePairs),
            /*
             * `P4-F153`: `coupon_limit_x_item` was enforced by the preview and IGNORED here, where
             * the money is -- this file held ZERO occurrences of the column before this line. The
             * units are counted by the shared predicate over the lines the coupon may discount, so
             * an unrelated product in the basket cannot move the merchant's limit.
             */
            \App\Support\Commerce\FixedProductDiscountScope::qualifyingUnits(
                $coupon,
                $ssUnitTriples
            )
        );

        /*
         * GAP-143 (a) / work-queue S21.4 -- THE BAND IS EXTRACTED, NOT ADDED. The guest twin of the
         * change in `ApiController::cart_list()`, landed under the owner's ruling of 2026-12-03
         * (`docs/development/OWNER-RULINGS-2026-12-03.md` §1, Q1 APPROVED).
         *
         * `Product::ProductPrice()` has already applied the merchant's band to `$linePrice`, so
         * handing that figure to `getProductTaxAmount()` took the band a SECOND time and
         * `$final_total` below added the answer. `SingleTaxApplication::lineComponents()` answers
         * what this line's merchandise is CHARGED and how much APPLICABLE tax is inside it, by
         * inverting the shipped engine's own expression -- and reports NO embedded band, so that the
         * tax stays additive exactly as before, for any line another engine priced
         * (`WholesaleProduct`, `ProductPricing`).
         *
         * THIS ARM ALSO CLOSES THE GUEST / SIGNED-IN ASYMMETRY. The total below carried
         * `($is_inclusive_tax ? 0 : $tax_price)` while the signed-in cart carried no exemption at
         * all, so a shopper who signed in was charged the contained share on top and the same
         * shopper who did not was charged correctly. Neither reader adds the band now, inclusive or
         * exclusive, so the exemption is unconditional and the asymmetry cannot come back.
         */
        $merchandise_charge = 0.0;

        foreach ($coupon_lines as $line) {
            $linePrice = (float) $line['final_price'];
            $discount = $allocator->discountForLine($linePrice, $line['product_id'], $line['category_id'], $line['qty'] ?? null);
            $coupon_price += $discount;

            if (!empty($line['tax_id'])) {
                $tax_id = $line['tax_id'];
            }

            /* MKT-003: the promotion is this line's FIRST discount -- see the note at the
               allocation block above for the measured reason it is carried this way. */
            $ssLineBogo = max(0.0, (float) ($line['bogo_discount'] ?? 0));

            /*
             * `PRICE-003` -- THE EXTRA LEAVES THE FIGURE THE DECOMPOSITION CHECKS, AND GOES BACK
             * ONTO THE CHARGE ONCE THE BAND HAS BEEN TAKEN OUT. Found by the independent review of
             * this slice on 2026-12-16 and pinned by
             * `PersonalisedPurchaseJourneyTest::test_the_surcharge_does_not_turn_an_embedded_band_into_an_added_one`.
             *
             * `SingleTaxApplication::lineComponents()` decides whether this line already contains
             * the merchant's band by ASKING `Product::ProductPrice()` what IT answers for the line
             * and comparing that with the `pre_discount` it was handed -- the self-check that keeps
             * it from inverting a price another engine produced. A surcharge inside that figure
             * makes the comparison fail by EXACTLY the surcharge, so the line is reported as
             * carrying no band at all and the applicable tax is ADDED on top of a base that already
             * includes the extra. MEASURED on this codebase's own journey, 2026-12-16, by
             * `PersonalisedPurchaseJourneyTest`: a 40.00 mug, one universal 10% band, a 5.00
             * engraving. `Product::ProductPrice()` answers 44.00 -- THE BAND IS ALREADY IN THE
             * PRICE THE ENGINE RETURNS, which is why this class extracts rather than adds -- so the
             * honest bill is 44.00 + 5.00 = 49.00 with 4.00 of tax inside it. The cart handed 49.00,
             * the engine answered 44.00, 10% of 49.00 was added on top, and the shopper was billed
             * 53.90 with 4.90 recorded as tax. A 5.00 extra raising the bill by 9.90.
             *
             * It is GAP-143 (a) arriving through a new door: the same defect MKT-003's BOGO
             * allocation hit from the other side, and the note above that allocation carries its
             * own measurement. BOGO's remedy was to keep the engine-comparable figure and add the
             * promotion back into `pre_discount` while adding it to `discount`. A surcharge is an
             * ADDITION rather than a discount, so the mirror of that is to take it OUT of
             * `pre_discount` and add it to the charge after the split.
             *
             * THE COUPON IS APPORTIONED BETWEEN THE TWO PARTS, WHICH IS NOT DECORATION: a flat
             * coupon can exceed the merchandise. 40.00 of mug, 5.00 of engraving and a flat 42.00
             * coupon -- the shopper pays 3.00, and taking the whole 42.00 off the merchandise alone
             * clamps `grossAfterDiscount` at zero and charges 5.00. Splitting it in proportion to
             * the two parts makes the line's charge exactly `final_price - discount` whatever the
             * coupon's shape, which is the figure the shopper was shown.
             *
             * THE EXTRA IS CHARGED UNTAXED, deliberately and conservatively. No basket's tax can
             * rise because of a personalisation, and taxing it would mean deciding whether the
             * merchant's typed amount is band-inclusive -- a question their screen does not ask,
             * so either answer would be a guess that moves money.
             */
            $ssLineSurcharge = max(0.0, (float) ($line['surcharge'] ?? 0));
            $ssLineGross = $linePrice + $ssLineBogo;
            $ssSurchargeShare = $ssLineGross > 0.0
                ? min($ssLineSurcharge, $discount * ($ssLineSurcharge / $ssLineGross))
                : 0.0;

            $taxSplit = \App\Support\Commerce\SingleTaxApplication::lineComponents([
                'pre_discount' => max(0.0, $ssLineGross - $ssLineSurcharge),
                'discount' => max(0.0, $discount - $ssSurchargeShare) + $ssLineBogo,
                'product_id' => $line['product_id'],
                'variant_id' => $line['variant_id'] ?? 0,
                'qty' => $line['qty'] ?? 0,
                'tax_id' => $line['tax_id'] ?? null,
            ], $store->slug, $store->id, $country, $state_id, $city_id);

            /* The extra, net of its apportioned share of the coupon, is added to the line's
               charge AFTER the band has been decomposed out of the merchandise. See above. */
            $merchandise_charge += $taxSplit['charge']
                + max(0.0, $ssLineSurcharge - $ssSurchargeShare);
            $tax_price += $taxSplit['tax'];
        }

        $after_discount_final_price = $cart_final_price;

        $product_discount_price = (float)number_format((float)$discount_price, 2);
        $cart_array['product_discount_price'] = $product_discount_price;
        $after_discount_final_price = (float)$after_discount_final_price;

        $cart_array['sub_total'] = $after_discount_final_price + $shipping_price;

        $tax_option = TaxOption::where('store_id', $store_id)
            ->pluck('value', 'name')->toArray();

        if (isset($tax_option['round_tax']) && $tax_option['round_tax'] == 1) {
            $tax_price = round($tax_price);
        }

        /*
         * GAP-143 (a): the second `tax_options` read and the `is_inclusive_tax` flag it filled are
         * GONE WITH THE EXPRESSION THEY GATED. The flag's only reader was the total below, which no
         * longer adds the band in either configuration, and
         * `SingleTaxApplication::pricingIsInclusive()` is now the one definition of the inclusive
         * PAIR -- ten sites in `app/` test `price_type` and `shop_price` together and a second copy
         * of that reading is how they drift. A dead flag beside a money total reads like a control
         * and is worse than no flag.
         */
        /*
         * GAP-143 (a) -- THE TAX IS NEVER ADDED, INCLUSIVE OR EXCLUSIVE. `$merchandise_charge`
         * carries the band already (see the tax pass above) and `$tax_price` stays in the payload as
         * the DISCLOSED applicable tax. The `$is_inclusive_tax ? 0 :` exemption that used to stand
         * here is now unconditional and lives in the decomposition, which is why the guest and
         * signed-in carts can no longer disagree about it. The two arms differed only in subtracting
         * the coupon, which `$merchandise_charge` carries line by line, so they collapse into one.
         */
        $final_total = $merchandise_charge + $shipping_price;

        // The guest twin of GAP-241/GAP-245: the lines actually handed back, not the raw cart
        // rows. See the note above the re-index.
        $cart_array['cart_total_product'] = count($cart_array['product_list']);
        $cart_array['cart_total_qty'] = $cart_total_qty;
        $cart_array['original_price'] = SetNumber($original_price);
        $cart_array['final_price'] = SetNumber($cart_final_price);
        $cart_array['total_final_price'] = SetNumber($cart_final_price);
        $cart_array['total_tax_price'] = SetNumber($tax_price);
        $cart_array['tax_price'] = SetNumber($tax_price);
        $cart_array['tax_id'] = $tax_id ?? null;
        $cart_array['total_coupon_price'] = SetNumber($coupon_price);
        /*
         * `MKT-003` -- TWO ADDITIVE KEYS, so the shopper can see why the figure moved and a
         * merchant can reconcile it. No existing key's meaning changes: `total_coupon_price` is
         * still the COUPON alone, and `total_final_price` is still the subtotal the shopper pays
         * -- now with the promotion already taken off, which is what makes it the figure they are
         * charged.
         */
        $cart_array['total_bogo_price'] = SetNumber($ssBogoPrice);
        $cart_array['bogo_free_units'] = $ssBogo->freeUnits();
        $cart_array['bogo_sentence'] = $ssBogo->discountsAnything() ? $ssBogoRule->sentence() : '';
        $cart_array['total_sub_price'] = SetNumber($final_total);
        /*
         * GAP-143 (a) / owner ruling §1 Q2 -- THE NET MERCHANDISE, ADDITIVE WITH `total_tax_price`.
         * An ADDED key; the guest twin of the one in `ApiController::cart_list()`, and the same
         * reasoning. No existing key's meaning moves.
         */
        $cart_array['net_product_price'] = SetNumber(max(0.0, $merchandise_charge - $tax_price));
        $cart_array['coupon_code'] =  $data['coupon_code'] ?? null;
        $cart_array['shipping_original_price'] = $shipping_price;
            
        if (!empty($cart_array)) {
            return Utility::success($cart_array);
        } else {
            return Utility::error(['message' => 'Cart is empty.']);
        }
    }

    public static function CartCount($slug = '')
    {
        $return = 0;
        $store = getStore($slug);
        $theme_id = GetCurrenctTheme($store->slug);
        if (auth('customers')->user()) {
            $return = Cart::where('customer_id', auth('customers')->user()->id)
                ->count();
        } else {
            $cart_Cookie = Cookie::get('cart');
            // $store_id = \Auth::user()->current_store;
            // $store = Store::where('id',$store_id)->first();

            if (!empty($cart_Cookie)) {
                $cart_array = json_decode($cart_Cookie, true);
                if ($cart_array !== null) {
                    foreach ($cart_array as $key => $cart_value) {
                        if ($cart_value['store_id'] != $store->id) {
                            unset($cart_array[$key]);
                        }
                    }
                    $return = count($cart_array);
                }
            }
        }
        return $return;
    }

    public static function cart_qty_cookie($request)
    {
        $rules = [
            'product_id' => 'required',
            'quantity_type' => 'required|in:increase,decrease,remove',
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return Utility::error([
                'message' => $messages->first()
            ]);
        }
        $product = Product::find($request->product_id);
        $final_price = 0;
        $cart_id = $request->cart_id;
        /*
         * `P4-F006`. `$ProductVariant->final_price` ON A LOOKUP THAT CAN RETURN NULL, before this
         * method had looked at anything else -- the GUEST twin of the signed-in defect `GAP-235(b)`
         * closed in `Api\ApiController::cart_qty()`, and the half that an ANONYMOUS caller reaches.
         * A guest whose basket holds a variant the merchant has since deleted got HTTP 500 from the
         * quantity control and could neither change nor clear the line; `carts` carries no foreign
         * key onto `product_variants` and neither model soft-deletes, so the stale row is ordinary.
         *
         * It was also a DISCLOSURE, because the crash came before the basket lookup: an unknown id
         * answered 500 and an id belonging to another store's variant answered 200, so an
         * unauthenticated caller with no basket could enumerate `product_variants` ids across every
         * store on the platform one request at a time. `ProductVariant` is not in
         * `config/tenancy.php`'s `scoped_models`, so `find()` adds no tenant predicate for anyone.
         *
         * Initialised to null so the guard below the basket lookup can ask whether it resolved; the
         * null-safe read keeps `$final_price` at 0 for a `remove`, which never uses it.
         */
        $ProductVariant = null;
        /* `GAP-413` sibling: see the deferral below. False unless the plain arm finds a variant
           product with no variant chosen. */
        $ssNeedsVariantChoice = false;
        if (!empty($request->variant_id) || $request->variant_id != 0) {
            $ProductVariant = ProductVariant::find($request->variant_id);
            $final_price = $ProductVariant?->final_price ?? 0;
        } else {
            $product = Product::find($request->product_id);
            if (!empty($product)) {
                if ($product->variant_product == 1) {
                    if (empty($request->variant_id) || $request->variant_id == 0) {
                        /*
                         * `GAP-413` SIBLING. THIS `return` WAS THE SAME ORACLE AS `P4-F006`'s, OVER
                         * `products` INSTEAD OF `product_variants`, THREE STATEMENTS AWAY -- found
                         * by the independent review of that fix.
                         *
                         * `Product::find()` is unscoped (`Product` carries `StoreScope` via
                         * `BelongsToStore` but is NOT in `config/tenancy.php`'s `scoped_models`, so
                         * the scope is inert for every principal), and this refusal ran BEFORE the
                         * basket lookup. So an anonymous caller with no basket distinguished
                         * *"Please Select a variant in a product."* -- the id exists SOMEWHERE on
                         * the platform and is a variant product -- from *"Product not found."*,
                         * both HTTP 200, one id at a time.
                         *
                         * **IT IS A UX MESSAGE AND NOT A CONTROL**, which is why the remedy is to
                         * MOVE it rather than to equalise the text: deferred to below the basket
                         * lookup, so a real shopper -- who has the row -- still gets told what to
                         * do, and a caller who has no row gets the same answer as for any other id.
                         *
                         * **ONE THING ABOUT WHAT IS PERMITTED DOES CHANGE, IN THE RIGHT DIRECTION,
                         * AND AN EARLIER VERSION OF THIS NOTE DENIED IT** -- corrected by the
                         * independent review, because an over-claimed safety costs the next reader
                         * exactly what an over-claimed hazard does. Before the move this `return`
                         * was above everything, so a `remove` on a variant-product line carrying
                         * `variant_id = 0` **could never clear that line at all**: the shopper was
                         * told to choose a variant and had no way to delete the row instead. Now
                         * `remove` reaches the delete, which is the same rule the sibling
                         * `P4-F006` guard already applies for the same reason -- a shopper must be
                         * able to clear a line that cannot be priced.
                         */
                        $ssNeedsVariantChoice = true;
                    }
                }
                $final_price = $product->final_price;
            }
        }

        $cart = Cookie::get('cart');
        // $cart_array1 = json_decode($cart, true);
        // $cart_count = count($cart_array1);

        // $cart_array = json_decode($cart);
        $Carts = Cookie::get('cart');
        $cart_array = Cart::forGuestCookie($Carts)->where('product_id',$request->product_id)->where('variant_id',$request->variant_id)->first();
        $cart_count = 1;

        if (empty($cart_array)) {
            return Utility::error(['message' => 'Product not found.'], 'fail', 200, 0, $cart_count);
        } else {
            // P1-SEC-24. Read AFTER the check above: the row was dereferenced (`$cart_array->store_id`) before
            // it, so a missing basket was a null-property 500 instead of the "Product not found." written for it.
            $settings = Setting::where('store_id', $cart_array->store_id)->pluck('value', 'name')->toArray();

            /*
             * `P4-F006`. A LINE WHOSE PRODUCT OR VARIANT IS GONE CANNOT BE RE-PRICED, SO
             * `increase` AND `decrease` ARE REFUSED -- AND `remove` IS DELIBERATELY NOT.
             *
             * The guard covers every dereference below, not just the variant read above. The
             * increase arm reads `$ProductVariant->variation_option` (before its own
             * `!empty($ProductVariant)` test, which is therefore dead) and `$product->stock_status`
             * / `$product->product_stock` a few branches further on, so a deleted PRODUCT on a
             * PLAIN line crashed too -- measured, which is why guarding only the variant would have
             * moved the 500 rather than removed it.
             *
             * `remove` MUST STILL WORK, and that is the requirement a blanket refusal fails. A
             * shopper holding a stale line has to be able to clear it; refusing the whole method
             * would leave the line in the basket for ever and `cart_check()` would then refuse the
             * whole checkout. The remove path touches neither `$product` nor `$ProductVariant`, and
             * `$cart_array` is already this cookie's own row, which is how it was found.
             *
             * The decision, the message and the shape are copied from the signed-in arm on purpose:
             * a shopper must not get a different answer to the same problem depending on whether
             * they are signed in, and a divergence between the two arms is the hazard `GAP-245`
             * names.
             */
            if ($request->quantity_type != 'remove'
                && (empty($product)
                    || ((!empty($request->variant_id) || $request->variant_id != 0) && empty($ProductVariant)))) {
                return Utility::error(['message' => 'Product not found.'], 'fail', 200, 0, $cart_count);
            }

            /*
             * `GAP-413` sibling -- THE DEFERRED VARIANT-CHOICE MESSAGE, now that the basket row has
             * been confirmed to be this cookie's own. Reached only by a caller who really holds the
             * line, so it is no longer an oracle; `remove` is let through for the same reason the
             * guard above does, since a shopper must be able to clear a line that cannot be priced.
             */
            if ($ssNeedsVariantChoice && $request->quantity_type != 'remove') {
                return Utility::error(
                    ['message' => 'Please Select a variant in a product.'],
                    'fail', 200, 0, $cart_count
                );
            }

            if ($request->quantity_type == 'increase') {
                if (!empty($request->variant_id) || $request->variant_id != 0) {

                    if (module_is_active('CartQuantityControl')) {
                        $cartData = $cart_array;
                        if (isset($settings['cart_quantity_control_enable']) && $settings['cart_quantity_control_enable'] == 'on') {
                            $response = \Workdo\CartQuantityControl\app\Models\CartQuantityControl::checkoutValidation($request, $ProductVariant, $cartData, $settings);

                            if ($response && $response->getData()->status === 'error') {
                                return Utility::error(['message' => $response->getData()->message], 'fail', 200);
                            }
                        }
                    }

                    if (($settings['stock_management'] ?? null) === 'on') {
                        $variationOptions = explode(',', $ProductVariant->variation_option);
                        $option = in_array('manage_stock', $variationOptions);
                        if (!empty($ProductVariant)) {
                            if ($option == true) {
                                if ($cart_array->qty >= $ProductVariant->stock) {
                                    return Utility::error(['message' => 'can not increase product quantity.'], 'fail', 200, 0, $cart_count);
                                } else {
                                    $cart_array->qty += 1;
                                }
                            } else {
                                if ($ProductVariant->stock_status == 'in_stock' || $ProductVariant->stock_status == 'on_backorder') {
                                    $cart_array->qty += 1;
                                } elseif ($ProductVariant->stock_status == null && $option == false) {
                                    if (($product->stock_status == 'in_stock' || $product->stock_status == 'on_backorder')) {
                                        if ($product->track_stock == 1 && $cart_array->qty < $product->product_stock) {
                                            $cart_array->qty += 1;
                                        } else {

                                            $cart_array->qty += 1;
                                        }
                                    } elseif ($product->track_stock == 1 && $product->stock_order_status != 'not_allow') {
                                        $cart_array->qty += 1;
                                    } elseif ($product->track_stock == 0 && $product->stock_order_status == null &&   $product->stock_status == null) {
                                        return Utility::error(['message' => 'This product is out of stock.'], 'fail', 200, 0, $cart_count);
                                    } elseif ($cart_array->qty >= $product->product_stock) {
                                        return Utility::error(['message' => 'can not increase product quantity.'], 'fail', 200, 0, $cart_count);
                                    } else {
                                        $cart_array->qty += 1;
                                    }
                                } else {
                                    return Utility::error(['message' => 'can not increase product quantity.'], 'fail', 200, 0, $cart_count);
                                }
                            }
                        }
                    } else {
                        if ($ProductVariant->stock_status == 'in_stock' || $ProductVariant->stock_status == 'on_backorder') {
                            $cart_array->qty += 1;
                        } elseif ($ProductVariant->stock_status == null && $ProductVariant->stock != 0) {
                            $cart_array->qty += 1;
                        } elseif ($product->track_stock == 0 && $product->stock_order_status == null &&   $product->stock_status == 0) {
                            return Utility::error(['message' => 'This product is out of stock.'], 'fail', 200, 0, $cart_count);
                        } else {
                            return Utility::error(['message' => 'can not increase product quantity.'], 'fail', 200, 0, $cart_count);
                        }
                    }
                    // if ($cart_array->$cart_id->qty >= $ProductVariant->stock) {
                    //     return Utility::error(['message' => 'can not increase product quantity.'], 'fail', 200, 0, $cart_count);
                    // } else {
                    //     $cart_array->$cart_id->qty += 1;
                    // }
                } else {

                    if (module_is_active('CartQuantityControl')) {
                        $cartData = $cart_array;
                        if (isset($settings['cart_quantity_control_enable']) && $settings['cart_quantity_control_enable'] == 'on') {
                            $response = \Workdo\CartQuantityControl\app\Models\CartQuantityControl::checkoutValidation($request, $product, $cartData, $settings);

                            if ($response && $response->getData()->status === 'error') {
                                return Utility::error(['message' => $response->getData()->message], 'fail', 200);
                            }
                        }
                    }
                    if (($product->stock_status == 'in_stock' || $product->stock_status == 'on_backorder')) {
                        if ($product->track_stock == 1 && $cart_array->qty < $product->product_stock) {
                            $cart_array->qty += 1;
                        } else {
                            $cart_array->qty += 1;
                        }
                    } elseif ($cart_array->qty >= $product->product_stock) {
                        return Utility::error(['message' => 'can not increase product quantity.'], 'fail', 200, 0, $cart_count);
                    } else {
                        $cart_array->qty += 1;
                    }
                }
            }
            if ($request->quantity_type == 'decrease') {
                if ($cart_array->qty == 1) {
                    return Utility::error(['message' => 'can not decrease product quantity.'], 'fail', 200, 0, $cart_count);
                }
                if ($cart_array->qty > 0) {
                    $cart_array->qty -= 1;
                    $cart_array->save();
                }
            }

            /*
             * P4-F005. THE THIRD QUANTITY TYPE NOW DOES WHAT THE VALIDATOR ADVERTISES.
             *
             * The validator above accepts `increase,decrease,remove`. This arm implemented two of
             * them: `remove` ran `unset($cart_array->$cart_id)`, and `$cart_array` is the basket
             * ROW -- one Eloquent model -- not an array of rows, so that removed a dynamic
             * PROPERTY named by the request's own `cart_id` value from an object that has no such
             * attribute. Nothing was marked dirty, the unconditional `save()` below was gated on
             * `isDirty()` and never reached `performUpdate`, and the handler answered `status: 1`
             * with `Cart successfully updated.` -- which the storefront toasts as a Success -- while
             * the line stayed in the basket and the returned count still counted it. Measured
             * through the real route: `{"count":1,"status":1,...}` with the row and its quantity
             * untouched.
             *
             * THE SAVE MUST NOT RUN AFTER THE DELETE, which is why this is an `else` and not a
             * second statement: `Model::delete()` leaves `$exists` false, so a following `save()`
             * takes the INSERT path and would write the row back with its own id -- a resurrection
             * that looks exactly like the no-op it replaces. `ApiController::cart_qty`'s remove
             * branch returns from inside itself for the same reason; that is the shape copied here.
             *
             * THE ROW IS THE ONE THIS COOKIE'S BASKET HOLDS, not the one `cart_id` names. It was
             * found above through `forGuestCookie($Carts)` plus product and variant, so a caller
             * cannot delete across baskets by guessing a sequential id -- `cart_id` takes no part
             * in the lookup, and this deliberately keeps it that way.
             */
            if ($request->quantity_type == 'remove') {
                $cart_array->delete();
            } else {
                $cart_array->save();
            }

            // P1-SEC-24. The count of THIS guest's basket. It was `Cart::where('customer_id', $request->user_id)`: a
            // request-chosen customer's line count (an oracle for any customer id), or, with no user_id, the NULL-customer rows.
            // P4-F004 follow-up. SCOPED TO THE STORE THE CHANGED LINE BELONGS TO, for the reason
            // given at `CartController::product_cartlist`'s own count: `null_tenant => 'open'`
            // means the global scope adds no predicate for a guest, so this counted the shopper's
            // lines in every store sharing the `cart` cookie and reported them as this store's
            // basket. `$cart_array` is non-null here -- the `empty()` arm returned above.
            $cart_count = Cart::forGuestCookie($Carts)->where('store_id', $cart_array->store_id)->count();
            return Utility::success(['message' => 'Cart successfully updated.'], "successfull", 200, $cart_count);
        }
    }

    public static function cookie_to_cart($user_id = 0, $store_id = '' )
    {
        if ($user_id != 0) {
            $store = getStoreById($store_id);
            $cart_Cookie = Cookie::get('cart');
            if (!empty($cart_Cookie)) {
                $products = json_decode($cart_Cookie);
                foreach ($products as $key => $product) {
                    $cart = Cart::where('customer_id', $user_id)->where('product_id', $product->product_id)->where('variant_id', $product->variant_id)->first();
                    if (!empty($cart)) {
                        $cart->qty = $cart->qty + $product->qty;
                        $cart->save();
                    } else {
                        $price = 0;

                        $cart = new Cart();
                        $cart->customer_id = $user_id;
                        $cart->product_id = $product->product_id;
                        $cart->variant_id = $product->variant_id;
                        $cart->qty = $product->qty;

                        if ($product->variant_id == 0) {
                            $productss = Product::find($product->product_id);
                            $price = !empty($productss) ? ($productss->sale_price ?? $productss->price) : 0;
                        } else {
                            $ProductVariant = ProductVariant::find($product->variant_id);
                            $price = !empty($ProductVariant) ? ($ProductVariant->variation_price ?? $ProductVariant->price) : 0;
                        }
                        $cart->price = $price;
                        $cart->store_id = $store_id;
                        $cart->save();
                    }
                }
                $empty_cart = [];
                $cart_json = json_encode($empty_cart);
                Cookie::queue('cart', $cart_json, 1440);
            }
        }
    }

    public static function CartPageBestseller($slug = '')
    {
        $Category = Category::where('store_id', getCurrentStore())->get()->pluck('name', 'id');
        $Category->prepend('All Products', '0');
        $homeproducts = Product::where('store_id', getCurrentStore())->get();
        $currency_icon = Utility::GetValueByName('CURRENCY', getCurrentStore());

        return view('bestseller_cart', compact('slug', 'homeproducts', 'Category', 'currency_icon'))->render();
    }

    public function UserData()
    {
        return $this->hasOne(Customer::class, 'id', 'customer_id');
    }

    /**
     * `$taxId` LOST ITS DEFAULT, NOT ITS MEANING. The six parameters after it never had one, so PHP
     * already required all seven; measured required=7 total=7 before and after, and the eight-
     * argument callers GAP-211 records still have their last argument dropped exactly as before.
     * `NoOptionalBeforeRequiredParameterTest` holds the measurement and the rule.
     */
    public static function getProductTaxAmount($taxId, $sub_total, $storeId, $city_id, $state_id, $country, $flag)
    {
        $tax_price = 0;

        $taxs = TaxMethod::where('store_id', $storeId)->where('tax_id', $taxId)->orderBy('priority', 'asc')->get();

        $settings = TaxOption::where('store_id', $storeId)->pluck('value','name')->toArray();
        if(isset($settings['price_type']) && $settings['price_type'] == 'inclusive' && isset($settings['shop_price']) && $settings['shop_price'] == 'including')
        {
            // For inclusive tax, calculate the tax amount that's already included in the price
            foreach ($taxs as $tax) {
                if ($flag) {
                    if ($tax->country_id && $tax->state_id && $tax->city_id && ($country == $tax->country_id) && ($state_id == $tax->state_id) && ($city_id == $tax->city_id)) {
                        $tax_price += ($sub_total * $tax->tax_rate) / (100 + $tax->tax_rate);
                        continue;
                    }
                    if ($tax->country_id && $tax->state_id && !$tax->city_id && ($country == $tax->country_id) && ($state_id == $tax->state_id)) {
                        $tax_price += ($sub_total * $tax->tax_rate) / (100 + $tax->tax_rate);
                        continue;
                    }
                    if ($tax->country_id && !$tax->state_id && !$tax->city_id && ($country == $tax->country_id)) {
                        $tax_price += ($sub_total * $tax->tax_rate) / (100 + $tax->tax_rate);
                        continue;
                    }
                    if (!$tax->country_id && !$tax->state_id && !$tax->city_id) {
                        $tax_price += ($sub_total * $tax->tax_rate) / (100 + $tax->tax_rate);
                        continue;
                    }
                } else {
                    $tax_price += ($sub_total * $tax->tax_rate) / (100 + $tax->tax_rate);
                }
            }
            /*
             * P4-F070 -- THE "IF NOTHING MATCHED, CHARGE EVERYTHING" SWEEP IS GONE.
             *
             * It re-walked every method whenever no jurisdiction matched, which is the inclusive
             * spelling of the fallback removed from the exclusive branch below. Measured on a
             * Damascus shopper against [Aleppo 3%, Homs 5%]: 7.67 charged where 0.00 is owed.
             *
             * A method carrying country/state/city columns is one the MERCHANT restricted. A
             * shopper outside it owes nothing, and a shopper whose address is not known yet is
             * outside every one of them -- which is the first view of every basket, since
             * `country_id`, `state_id` and `city_id` are null until an address is entered. A tax
             * that applies to everyone leaves those columns null and is taken by the universal
             * branch above, which still applies to everyone.
             *
             * WHAT THIS CHANGES DEPENDS ON WHICH CART READS THE FIGURE, and the sentence that stood
             * here said only "THIS CHANGES WHAT SHOPPERS ARE CHARGED ... DOWNWARD". That is true for
             * one caller and false for the other:
             *
             *   * BOTH CART READERS, AS OF `GAP-143` (a) AND THE OWNER'S RULING OF 2026-12-03:
             *     NEITHER ADDS THIS FIGURE TO THE TOTAL ANY MORE. The band is inside the line price
             *     the engine produced and the correction EXTRACTS it rather than adding it, so a
             *     figure this method answers moves what the order RECORDS and DISPLAYS --
             *     `orders.tax_price`, `order_tax_details.tax_final_amount` -- and reaches the charge
             *     only through a line no host-engine price explains (see
             *     `SingleTaxApplication::lineComponents()`, which keeps the additive treatment for
             *     exactly those). A shopper matching no jurisdiction now shows 0.00 where it showed
             *     the sum of every method's embedded share (the 7.67 measured above).
             *
             *     WHAT THIS PARAGRAPH SAID UNTIL THEN, kept because the asymmetry is a finding in
             *     its own right (`GAP-1392`): the guest reader exempted inclusive pricing and the
             *     signed-in reader did not, so a shopper who signed in was charged the contained
             *     share on top of a price that already held it and the same shopper who did not was
             *     charged correctly -- 243.18 against 225.00 on the reference basket. The exemption
             *     is now unconditional and lives in one place, so the two readers cannot disagree.
             *
             * THE OTHER CALLERS, read one by one rather than assumed (paths under `packages/workdo/`
             * are vendored and are NOT edited here):
             *
             *   * `AuctionProduct` `Console/Auction.php` prices the winning bid with seven arguments in
             *     order and ADDS the figure to the amount it charges (`$maxBidAmount + $tax_price + ...`),
             *     so it follows the signed-in cart's shape: the charge falls with the figure.
             *   * `BoostSales` (the view composer and the controller) and the auction detail view pass the
             *     same seven arguments and only DISPLAY the figure.
             *   * `FrequentlyProduct` (view composer and controller) passes EIGHT: `$store->theme_id` lands
             *     in `$city_id`, every address id moves one slot, and `$flag` receives the shopper's
             *     country id. The `LotteryPrizes` detail view does the same and also passes a sub-total of
             *     0, so it can only show 0.00. `Product::productTaxIncludeAmount` passes eight as well and
             *     has no caller (Phase 04's tax-shipping finding). All of these are pre-existing, display
             *     only, and reported rather than repaired -- see GAP-211 in the gap register.
             *
             * Both directions are toward what the merchant's own configuration says, and both reach
             * only stores that have saved tax options. Nothing seeds `tax_options`, so a store that
             * has never opened the tax settings form is unaffected in either direction -- pinned by
             * `CartTaxJurisdictionTest::test_a_store_with_no_tax_options_still_restricts_by_jurisdiction`.
             * Whether anyone reports from the old recorded figure is the owner's to confirm.
             */
            return $tax_price;
        }
        /*
         * P4-F070. THE `$taxValue` FLAG IS GONE WITH THE FALLBACK IT GATED.
         *
         * It was initialised once HERE, outside the loop, and never reset -- which is why the
         * fallback fired only for non-matching methods sorting BEFORE the first matching one,
         * and for all of them when nothing matched. Measured on a Damascus shopper against
         * [Aleppo 3% priority 1, Damascus 5% priority 2]: 8.00 charged where 5.00 is owed.
         * Reverse the two priorities and the same shopper is charged correctly, which is what
         * kept this invisible.
         */
        foreach ($taxs as $tax) {
            if ($flag) {
                if ($tax->country_id && $tax->state_id && $tax->city_id && ($country == $tax->country_id) && ($state_id == $tax->state_id) && ($city_id == $tax->city_id)) {
                    $amount = $tax->tax_rate * $sub_total / 100;
                    $tax_price += $amount;
                    continue;
                }
                if ($tax->country_id && $tax->state_id && !$tax->city_id && ($country == $tax->country_id) && ($state_id == $tax->state_id)) {
                    $amount = $tax->tax_rate * $sub_total / 100;
                    $tax_price += $amount;
                    continue;
                }
                if ($tax->country_id && !$tax->state_id && !$tax->city_id && ($country == $tax->country_id)) {
                    $amount = $tax->tax_rate * $sub_total / 100;
                    $tax_price += $amount;
                    continue;
                }
                if (!$tax->country_id && !$tax->state_id && !$tax->city_id) {
                    $amount = $tax->tax_rate * $sub_total / 100;
                    $tax_price += $amount;

                    continue;
                }
                /*
                 * P4-F070. THE FALLBACK THAT STOOD HERE CHARGED A NON-MATCHING METHOD ANYWAY,
                 * whenever `price_type` was anything other than `inclusive`: it tested the
                 * never-reset flag, and on false added this method's full rate.
                 *
                 * Falling past all four branches above means this method's own
                 * country/state/city do not describe this shopper, and there is nothing further
                 * to decide: the merchant restricted it and the shopper is outside it.
                 *
                 * `price_type` is validated only as `required`, with no `in:` rule, so this also
                 * fired for any unrecognised string a form sends -- pinned by
                 * `CartTaxJurisdictionTest::test_an_unrecognised_price_type_does_not_reopen_the_fallback`.
                 */
            } else {
                $amount = $tax->tax_rate * $sub_total / 100;
                $tax_price += $amount;
            }
        }
        return $tax_price;
    }

    /**
     * The line price AFTER the coupon, or the line price UNCHANGED when the coupon does not apply.
     *
     * =============================================================================================
     *  A REFUSED COUPON MADE THE LINE FREE.  OWNER DIRECTIVE: "do not defer any confirmed
     *  payment-total integrity defect, unauthorized discount, or incorrect gateway charge."
     * =============================================================================================
     *
     * THE DEFECT. This method answered **0** on three refusal paths -- per-user limit exceeded
     * (:1049), expiry or usage limit not satisfied (:1053), and a `fixed product discount` whose
     * applied/excluded arms match nothing, which simply fell through to the `$coupon_price = 0`
     * initialiser. Both callers read the answer as the DISCOUNTED LINE PRICE:
     *
     *     $coupon_apply_price = Cart::getCouponTotalAmount($coupon, $final_price, ...);
     *     $coupon_price += $final_price - $coupon_apply_price;   // the WHOLE line becomes the discount
     *     $final_price   = $coupon_apply_price;                  // ... and the line becomes FREE
     *
     * (`Api\ApiController::cart_list` :749-752 for a signed-in shopper, `Cart::cart_list_cookie`
     * :631-633 for a guest.) So a coupon the store had ALREADY EXHAUSTED, or one the shopper had
     * already used to their limit, or one restricted to products that are not in the basket, did
     * not refuse -- it zeroed the line.
     *
     * WHY IT IS MONEY AND NOT A DISPLAY BUG. `$final_price` feeds `total_sub_price`, which
     * `PaymentService::getProductStatus()` writes into `orders.final_price` for `cod` and
     * `bank_transfer`. For a `cod` order that column is THE CASH THE DRIVER COLLECTS. A crafted
     * checkout carrying an exhausted coupon code therefore reduced the cash collected, in the limit
     * to tax and delivery alone.
     *
     * THE FIX IS THE RETURN VALUE'S MEANING. "This coupon does not apply" and "this coupon makes
     * the line free" were the same answer, and they must not be: a legitimate 100%-off percentage
     * coupon computes 0 here, so the CALLER cannot tell the two apart and the correction has to be
     * made where the refusal is known. A refusal now returns `$subTotal` -- the line, undiscounted
     * -- so `$final_price - $coupon_apply_price` is zero and nothing is taken off.
     *
     * AND THE RESULT IS FLOORED AT ZERO. `flat` computes `$subTotal - $coupon->discount_amount`
     * with no floor, so a flat coupon larger than the line produced a NEGATIVE line price, which
     * the caller then added into the basket total as a credit. A coupon may reduce a line to
     * nothing; it may not pay the shopper.
     *
     * @param  mixed  $coupon    The resolved Coupon, already store-scoped by the caller.
     * @param  float|int|string  $subTotal  The line price before the coupon.
     * @return float|int  The line price after the coupon, never negative, never less than the
     *                    caller asked for when the coupon does not apply.
     */
    public static function getCouponTotalAmount($coupon, $subTotal, $productId, $categoryId)
    {
        // NOT 0. The initialiser is also the `fixed product discount` fall-through answer, and
        // "no arm matched" means no discount, not a free line.
        $coupon_price = $subTotal;

        if (!empty($coupon)) {
            /*
             * P4-F061 / GAP-132 -- THE SECOND ARITHMETIC'S OWN STATUS CHECK, and it needs one.
             *
             * `Coupon::findByExactCode()` now refuses an inactive coupon, which closes all eight
             * storefront lookups by CODE. This method is handed an ALREADY-RESOLVED model, so a
             * fix made only at the lookup does not reach it -- and this is the path the
             * `coupon_limit` family went wrong on in exactly that way (see
             * `test_the_cart_and_apply_coupon_agree_about_a_default_usage_limit`: the two
             * arithmetics disagreed, so the shopper was told "applied successfully" with a
             * discount of 0.00). Measured before the gate: `api/{slug}/cart-list` reported
             * `total_coupon_price` 50.00 for a coupon whose `status` was 0.
             *
             * `$subTotal`, NOT 0. The docblock above records why at length: a refusal that answers
             * 0 means "this line is free" to both callers, which is the zeroed-line defect
             * `RefusedCouponLinePriceTest` pins. Same answer as the three refusals below it.
             */
            if ((int) $coupon->status !== 1) {
                return $subTotal;
            }

            $coupon_count = $coupon->UsesCouponCount();
            $couponQuery = Coupon::query();
            $coupon_expiry_date = (clone $couponQuery)->where('id', $coupon->id)
                ->whereDate('coupon_expiry_date', '>=', date('Y-m-d'))
                // THE THIRD CALL SITE OF THIS GATE, and the one a census keyed on "the two sites
                // I had already read" missed. P1-ORD-01: `coupon_limit` defaults to 0, so
                // `0 > 0` read a brand-new coupon as exhausted. Fixing only ApiController's two
                // sites made the two coupon arithmetics DISAGREE -- apply_coupon accepted while
                // this path still refused, and because the free-shipping arm reports the CART's
                // figure the shopper was told "applied successfully" with a discount of 0.00.
                // Keyed on Coupon::applyUsageLimit so all three sites share one definition.
                ->tap(fn ($q) => Coupon::applyUsageLimit($q, $coupon_count))
                ->first();
            // USAGE LIMIT PER USER, counted on the principal. Same change and same reason as
            // ApiController::apply_coupon: the two coupon arithmetics must agree about the per-user
            // cap as well as the total one, or the preview and the charge disagree. The count was
            // keyed on `order_billing_details.email`, which the shopper posts. See
            // Coupon::usesByCustomer().
            $i = 0;

            if (auth('customers')->user()) {
                $i = Coupon::usesByCustomer($coupon, auth('customers')->user());
            }
            if (!empty($coupon->coupon_limit_user)) {
                if ($i  >= $coupon->coupon_limit_user) {
                    // THE SHOPPER HAS USED THIS COUPON TO THEIR LIMIT: no discount, not a free line.
                    return $subTotal;
                }
            }
            if (empty($coupon_expiry_date)) {
                // EXPIRED, OR THE STORE'S TOTAL USAGE LIMIT IS SPENT: same answer, same reason.
                return $subTotal;
            }

            /*
             * `P4-F151`, OWNER RULING 2026-12-06 -- THE CHARGE NOW HONOURS `coupons.sale_items`,
             * WHICH IT HAD NEVER READ.
             *
             * MEASURED before this line existed: with comments stripped, `sale_items` occurred in
             * `app/` in exactly two files -- the preview endpoint and the merchant form's writers
             * -- and this method, which is the whole of the charge arithmetic for every order
             * writer, never mentioned it. So a coupon the merchant had marked *"not on sale items"*
             * was REFUSED to the shopper by the preview (*"This coupon has expired."*) and then
             * taken off the basket anyway: 30.00 on a flat coupon, 10.00 on a fixed-product one,
             * measured on a basket whose every line was in an active flash sale. The merchant paid
             * a discount their own coupon excluded.
             *
             * THE RULING: *"`sale_items` narrows the applicable line set. It does not refuse the
             * coupon ... A basket with one sale line and one ordinary line gets the discount on the
             * ordinary line."* This method answers for ONE line, so narrowing is exactly a refusal
             * HERE -- and the refusal answer is `$subTotal`, this method's established *"the coupon
             * does not apply to this line"*, not 0, for the reason its docblock gives at length.
             *
             * ONE EXPRESSION, SHARED: `App\Support\Commerce\FlashSaleExemption::excludesLine()`
             * is what the preview asks too, so the flag has one meaning. Its docblock carries the
             * ruling, the three unguarded `array_merge` copies it replaced (`P4-F152`), the
             * string-versus-integer id comparison, and why there is no static memo.
             *
             * The store comes from the COUPON, which the caller has already resolved with a
             * `store_id` predicate -- not from a request, and not from the product, which would be
             * a second tenant's answer on a cross-store id.
             */
            if (\App\Support\Commerce\FlashSaleExemption::excludesLine($coupon, $productId)) {
                return $subTotal;
            }
        }

        //if ( $coupon->free_shipping_coupon == 0 ) {
        if ($coupon->coupon_type == 'percentage') {
            $coupon_price =  ($subTotal - (($coupon->discount_amount * $subTotal) / 100));
        } elseif ($coupon->coupon_type == 'flat') {
            $coupon_price = $subTotal - $coupon->discount_amount;
        } elseif ($coupon->coupon_type == 'fixed product discount') {
            /*
             * `P4-F118`, OWNER DECISION 2026-12-06: *"a `fixed product discount` coupon applies to
             * the products it NAMES, minus any the merchant has excluded"*.
             *
             * WHAT STOOD HERE WAS A FIVE-BRANCH NEST OF WHICH ONE BRANCH COULD FIRE, AND IT ASKED
             * THE QUESTION BACKWARDS. The live limb was `! in_array($productId, $coupon_applied)`,
             * so the discount went to the products the coupon did NOT name -- measured on a basket
             * of three with the coupon naming one: the OTHER TWO were discounted. The four sibling
             * branches each needed some `count(explode(',', $column)) == 0`, and
             * `count(explode(',', ''))` is 1, so they were unreachable; the dead fifth one reads
             * `if (in_array($productId, $coupon_applied))`, which is the direction now decided --
             * the author's own intent, written in this method and contradicted by it. And the
             * category limb `! in_array($categoryId, $exclude_categories)` against an EMPTY column
             * is `in_array(null, [''])`, true in PHP 8, so a coupon with no exclusions discounted
             * nothing at all.
             *
             * ONE PREDICATE, SHARED WITH THE PREVIEW. `Api\ApiController::apply_coupon()` carried
             * an independent copy of this rule with the opposite sign, so the preview a shopper saw
             * disagreed with what they were charged. Both now ask
             * `App\Support\Commerce\FixedProductDiscountScope::appliesTo()` and cannot diverge;
             * `FixedProductDiscountTwoAnswersTest` fails if they ever do again.
             *
             * THE ARITHMETIC IS UNCHANGED BY THAT RULING -- per matching line,
             * `$subTotal - discount_amount`, floored at zero by this method's own
             * `return max(0, ...)`. Only WHICH lines match changed.
             *
             * AND THE AMOUNT IS NOW SHARED TOO, under the SECOND owner ruling of 2026-12-06: *"the
             * CHARGE is correct and the PREVIEW is wrong. Fix the preview."* The expression moved
             * into `FixedProductDiscountScope::lineTotalAfter()` unchanged -- same subtraction, same
             * floor, once per line -- so this side is the one that did not move and the preview's
             * `* qty` is gone. Keeping the expression HERE and having the preview copy it is exactly
             * how the scope rule came to have two signs, so there is one of each now: one scope,
             * one amount.
             */
            if (\App\Support\Commerce\FixedProductDiscountScope::appliesTo($coupon, $productId, $categoryId)) {
                $coupon_price = \App\Support\Commerce\FixedProductDiscountScope::lineTotalAfter(
                    $coupon,
                    $subTotal
                );
            }
        }
        //}

        // A COUPON MAY REDUCE A LINE TO NOTHING; IT MAY NOT PAY THE SHOPPER. `flat` subtracts a
        // fixed amount with no floor, so a 50.00 coupon on a 20.00 line returned -30.00 and the
        // caller added that into the basket as a credit.
        return max(0, $coupon_price);
    }

    /**
     * This store's product, or null — the payable-path twin of
     * `Api\ApiController::productOfCartLineStore()`.
     *
     * The NULL rule is the cart writers' rule, not a new one: a product whose own `store_id` is
     * NULL (or 0, which `config/tenancy.php` records as a real legacy value) is ACCEPTED, and only
     * a PROVABLE mismatch is refused. Refusing legacy rows would stop pricing a merchant's own
     * catalogue on the checkout path, which is worse than the defect being closed.
     *
     * `$storeId` null means the caller has not been updated; behaviour is then exactly as before.
     */
    private static function productOfStoreForShipping($productId, $storeId)
    {
        if (empty($productId)) {
            return null;
        }

        $product = Product::find($productId);

        if ($product === null || empty($storeId)) {
            return $product;
        }

        if (! empty($product->store_id) && (int) $product->store_id !== (int) $storeId) {
            Log::warning('flat-rate shipping refused a cart line naming another store\'s product', [
                'store_id' => $storeId,
                'product_store_id' => $product->store_id,
                'product_id' => $productId,
            ]);

            return null;
        }

        return $product;
    }

    /**
     * A shipping class within this store. THREE OUTCOMES, for the reason the quote twin records:
     *
     *   null   no class set, or no such class anywhere -> caller charges `product_no_cost`
     *   false  the class exists but is not this store's -> caller charges NOTHING (+0)
     *   model  the class, which this store owns        -> caller charges its bucket
     *
     * Collapsing `false` into `null` turns a cross-tenant under-charge into a deterministic
     * OVER-charge, which is the regression the review caught in the quote twin's first fix. The
     * existence probe reads no columns.
     */
    private static function shippingClassOfStoreForShipping($shippingId, $storeId)
    {
        if (empty($shippingId)) {
            return null;
        }

        if (empty($storeId)) {
            return Shipping::find($shippingId);   // caller not updated: legacy behaviour
        }

        $class = Shipping::where('id', $shippingId)
            ->where(function ($q) use ($storeId) {
                $q->where('store_id', $storeId)->orWhereNull('store_id');
            })
            ->first();

        if ($class !== null) {
            return $class;
        }

        return Shipping::where('id', $shippingId)->exists() ? false : null;
    }

    /**
     * F283 FOLLOW-UP — THIS IS THE TWIN THAT CHARGES MONEY, AND IT WAS LEFT UNSCOPED.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════
     * WHY THIS CHANGED, AND WHY IT MATTERS MORE THAN THE ONE F283 ORIGINALLY FIXED
     * ═════════════════════════════════════════════════════════════════════════════════════════
     *
     * F283 scoped `Api\ApiController::calculateFlaterate()` — the QUOTE path behind
     * `POST api/{slug}/delivery-charge`. **The order writers do not call that method.** They call
     * this one, through `CartController::get_shipping_method()` (`:631`, `:635`), and its result
     * becomes `$order_array['delivery_charge']` and from there **`orders.delivery_price` and
     * `orders.final_price`** — a persisted payable, not a displayed quote.
     *
     * Found by the mandated independent review of the F283 change, which put it plainly: the
     * diff's own reachability argument read as though `delivery_charge` were the surface, and it
     * is not the surface that charges money.
     *
     * Four unscoped reads, the same shape as the quote twin: `Product::find($productId)` with no
     * null check at all, and three `Shipping::find()`. `Product` carries `StoreScope` but is
     * ABSENT from `config/tenancy.php`'s `scoped_models`, so no predicate is added for any
     * principal; `Shipping` is excluded outright.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════
     * WHAT IT LEAKS, STATED EXACTLY — IT IS NOT THE SAME AS THE QUOTE
     * ═════════════════════════════════════════════════════════════════════════════════════════
     *
     * This method never reads `sale_price`, so **no catalogue price crosses the boundary here**.
     * What it reproduces is the OTHER half of F283's measurement: the shipping mis-bucketing. A
     * foreign product's class matches no key in this store's `product_cost` table, so the
     * per-class sum stays zero and the line is charged nothing — and here that wrong figure is
     * PERSISTED on the order rather than returned as a quote.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════
     * THE STORE ARRIVES AS A PARAMETER, because `$productList` cannot supply it
     * ═════════════════════════════════════════════════════════════════════════════════════════
     *
     * `$productList` is `$response->data->product_list` from `ApiController::cart_list` — a
     * decoded payload of per-line display fields, not `Cart` models, and it carries no
     * `store_id`. So the tenant is threaded in from the caller, where it is already
     * slug-resolved (`getStore($slug)`), never taken from a request field.
     *
     * The parameter is OPTIONAL so no caller breaks. When it is absent the behaviour is exactly
     * what it was before this change — unscoped — and that is deliberate rather than an oversight:
     * silently refusing every line for a caller that has not been updated would turn a tenancy
     * hardening into an outage on a payable path. Both first-party callers pass it, and
     * `ForeignProductShippingQuoteTest` pins that they do.
     *
     * @param  int|string|null  $storeId  the slug-resolved store, or null to preserve legacy behaviour
     */
    public static function calculateFlatRateShippingAmount($shippingMethods, $shippingCost, $productList, $storeId = null)
    {
        $cost_totle =  $shippingCost;
        $price = 0;
        foreach ($productList as $key => $Product) {
            $productId = $Product->product_id;
            $product_data = self::productOfStoreForShipping($productId, $storeId);

            /*
             * A LINE THAT IS NOT THIS STORE'S CONTRIBUTES NOTHING. Note this also fixes a
             * pre-existing crash: the old code did `Product::find($productId)` and dereferenced
             * `$product_data->variant_product` with NO null check, so a cart line naming a DELETED
             * product was a 500 on the checkout path.
             */
            if ($product_data === null) {
                continue;
            }

            if ($product_data->variant_product == 0) {
                if ($shippingMethods['product_cost'] != null) {
                    $shippingClass = self::shippingClassOfStoreForShipping($product_data->shipping_id, $storeId);
                    $value = $shippingMethods['product_cost'];
                    $product_cost = json_decode($value, true);
                    $most_expensive_shipping_price = max($product_cost['product_cost']);
                    $most_expensive_shipping_price_id = array_search($most_expensive_shipping_price, $product_cost['product_cost']);
                    
                    /* `=== null` is "no class"; `false` is "not this store's" and adds nothing. */
                    if ($shippingClass === null) {
                        $price  += $product_cost['product_no_cost'] ?? 0;
                    } elseif ($shippingClass === false) {
                        $price  += 0;
                    } else {
                        if ($shippingMethods->calculation_type == 2) {
                            foreach ($product_cost['product_cost'] as $key => $value) {
                                if ($key == $shippingClass->id && $most_expensive_shipping_price_id == $shippingClass->id) {
                                    $price  += $most_expensive_shipping_price;
                                } else {
                                    $price  += 0;
                                }
                            }
                        } else {
                            foreach ($product_cost['product_cost'] as $key => $value) {
                                if ($key == $shippingClass->id) {
                                    $price  += $value;
                                } else {
                                    $price  += 0;
                                }
                            }
                        }
                    }
                } else {
                    $cost_totle = $shippingMethods->cost;
                }
            } else {
                if ($shippingMethods['product_cost'] != null) {
                    $productVariants = [];

                    foreach ($productList as $item) {
                        $productId = $item->product_id;
                        $variantId = $item->variant_id;

                        if (!isset($productVariants[$productId])) {
                            $productVariants[$productId] = [];
                        }
                        $productVariants[$productId][] = $variantId;
                    }
                    $uniqueVariantIds = [];
                    foreach ($productVariants as $variants) {
                        $uniqueVariantIds = array_merge($uniqueVariantIds, $variants);
                    }

                    $uniqueVariantIds = array_values(array_unique($uniqueVariantIds));
                    $product_stock = ProductVariant::whereIn('id', $uniqueVariantIds)->where('product_id', $Product->product_id)->get();
                    $value = $shippingMethods['product_cost'];
                    $product_cost = json_decode($value, true);

                    $most_expensive_shipping_price = max($product_cost['product_cost']);
                    $most_expensive_shipping_price_id = array_search($most_expensive_shipping_price, $product_cost['product_cost']);

                    foreach ($product_stock as $stock) {
                        $shippingClass = self::shippingClassOfStoreForShipping($stock->shipping, $storeId);

                        if ($stock->shipping == 'same_as_parent') {
                            $shipping = self::shippingClassOfStoreForShipping($product_data->shipping_id, $storeId);
                            if ($shipping === null) {
                                $price  += $product_cost['product_no_cost'] ?? 0;
                            }
                            if ($shippingMethods->calculation_type == 2) {
                                foreach ($product_cost['product_cost'] as $key => $value) {
                                    if ($shipping) {
                                        if ($key == $shipping->id && $most_expensive_shipping_price_id == $shipping->id) {
                                            $price  += $most_expensive_shipping_price;
                                        } else {
                                            $price  += 0;
                                        }
                                    }
                                }
                            } else {
                                foreach ($product_cost['product_cost'] as $key => $value) {
                                    if ($shipping) {
                                        if ($key == $shipping->id) {
                                            $price  += $value;
                                        } else {
                                            $price  += 0;
                                        }
                                    }
                                }
                            }
                        } else {
                            if ($shippingMethods->calculation_type == 2) {
                                foreach ($product_cost['product_cost'] as $key => $value) {
                                    if ($shippingClass) {
                                        if ($key == $shippingClass->id && $most_expensive_shipping_price_id == $shippingClass->id) {
                                            $price  += $most_expensive_shipping_price;
                                        } else {
                                            $price  += 0;
                                        }
                                    }
                                }
                            } else {
                                foreach ($product_cost['product_cost'] as $key => $value) {
                                    if ($shippingClass) {
                                        if ($key == $shippingClass->id) {
                                            $price  += $value;
                                        } else {
                                            $price  += 0;
                                        }
                                    }
                                }
                            }
                        }
                    }
                } else {
                    $cost_totle = $shippingMethods->cost;
                }
            }
        }
        return $cost_totle + $price;
    }
}
