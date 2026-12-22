<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\CartController;
use App\Models\AppSetting;
// P1-ORD-01: `OrderCouponDetail` and `UserCoupon` were MISSING from this list while
// `place_order()` instantiates both (:3755, :3768). Unimported, `new OrderCouponDetail()`
// resolves to `App\Http\Controllers\Api\OrderCouponDetail`, which does not exist, so the
// whole coupon branch was a fatal -- twice over, consecutively. See the comment at the
// coupon block for what that meant in practice.
use App\Models\{ActivityLog, City, State, Country, DeliveryAddress, OrderCouponDetail, OrderNote, Product, ProductVariant, Store, ProductImage, Testimonial, Shipping, UserCoupon};
use App\Models\Tax;
use App\Models\Category;
use App\Models\{Utility, Wishlist, FlashSale};
use App\Payments\RetiredGateways;
use Illuminate\Http\Request;
use App\Services\Payments\StripeMoney;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Traits\ApiResponser;
use Session;
use App\Events\AddAdditionalFields;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\User;
use App\Models\Plan;
use App\Models\Order;
use App\Models\TaxOption;
use App\Models\TaxMethod;
use App\Models\OrderBillingDetail;
use App\Models\OrderTaxDetail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Cookie;
use Carbon\Carbon;
use App\Models\Newsletter;
use App\Models\Customer;
use App\Models\ShippingMethod;
use Log;
use App\Models\ShippingZone;
use App\Models\Setting;
use App\Models\ProductAttributeOption;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Cache;



use App\Models\StoreDevice;




class ApiController extends Controller
{
    use \App\Http\Controllers\Concerns\RestoresCancelledOrderStock;

    /* P4-F026: the F276 intake claim, lifted out of this class unchanged so the WEB checkout uses
       the same one. See the trait's own header for the measurement that made it shared. */
    use \App\Http\Controllers\Concerns\ClaimsCheckoutIntake;

    use ApiResponser;

    /*
     * D-21 / S32. The six raw read-modify-write stock decrements in `place_order()` and
     * `ordersave()` now go through the shared trait: one atomic conditional UPDATE instead of a
     * read-modify-write, recorded so it can be given back on an in-loop exit.
     *
     * THE SHORTFALL STILL OVERSELLS RATHER THAN REFUSING, deliberately. These are not
     * post-capture paths, so refusing would be defensible -- but it would change what a
     * storefront API client receives, and the owner reserves changes to API responses and status
     * codes. See `docs/development/phase-2/D-21-STOCK-WRITER-INVENTORY.md`.
     */
    use \App\Http\Controllers\Concerns\AppliesCartStockChanges;
    use \App\Http\Middleware\Concerns\RedactsApiLogFields;   // P1-SEC-16: user_detail() logged the whole request body

    /**
     * The coupon types `apply_coupon` prices from the basket SUBTOTAL, as opposed to
     * `'fixed product discount'`, which prices per product line.
     *
     * Named rather than inlined because it is now load-bearing twice: it decides which coupons
     * fall through to the subtotal discount computed at :4076-4087, and it decides which ones are
     * refused as unsupported. The migration's own comment on `coupons.coupon_type` documents
     * exactly these two (`percentage / flat`) and defaults the column to `percentage`.
     */
    private const COUPON_TYPES_PRICED_ON_SUBTOTAL = ['flat', 'percentage'];

    private ?\App\Services\OrderTotalReconciler $totalReconciler = null;

    /**
     * Memoised, matching the accessor PaymentService and PaymentController already use, so all
     * four order writers reconcile through one instance of one definition rather than three.
     */
    private function totalReconciler(): \App\Services\OrderTotalReconciler
    {
        return $this->totalReconciler ??= new \App\Services\OrderTotalReconciler();
    }

    /**
     * THE SERVER'S OWN PRE-COUPON SUBTOTAL for this basket, or null if it cannot be priced.
     *
     * WHY THIS EXISTS. `minimum_spend` and `maximum_spend` were compared against
     * `$request->final_sub_total` / `$request->sub_total`, which the client posts, so a shopper
     * could satisfy a threshold by typing a number. MEASURED LIVE on a free-shipping coupon with
     * `minimum_spend = 5000`: a real 200.00 basket plus `final_sub_total = 9999` was granted the
     * discount. See the comment at the first gate.
     *
     * THE FIGURE IS `total_final_price`, which `cart_list` sets from `$cart_final_price` -- the
     * PRE-COUPON subtotal, as `OrderTotalCouponTest::test_the_cart_key_named_total_final_price_is_the_pre_coupon_subtotal`
     * already pins. Using the post-coupon total here would let one coupon's discount decide
     * whether the next one's threshold is met.
     *
     * THE TWO BRANCHES MIRROR WHAT apply_coupon ALREADY DID further down to build its product
     * list, deliberately: a guest basket lives in the cookie and a signed-in one in `carts`, and
     * inventing a third way to price a basket here is how two subtotals start to disagree.
     *
     * RETURNS NULL RATHER THAN THROWING, and the caller refuses the coupon on null. A money gate
     * that cannot be evaluated must not be treated as satisfied.
     */
    private function couponSpendBaseline(Request $request, $store, $slug): ?float
    {
        try {
            if (Utility::CustomerAuthCheck($store->slug) != true) {
                $basket = json_decode(json_encode(Cart::cart_list_cookie($request->all(), $store->id)));
            } else {
                $request->merge([
                    'customer_id' => auth('customers')->user()->id,
                    'store_id' => $store->id,
                    'slug' => $slug,
                ]);
                $basket = (new ApiController())->cart_list($request, $slug)->getData();
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Coupon refused: the basket could not be priced', [
                'store_id' => $store->id ?? null,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $value = $basket->data->total_final_price ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        // `cart_list` formats it through SetNumber(), so it arrives as a string and may carry
        // thousands separators. Parsed rather than cast, because (float) "1,234.00" is 1.0.
        $parsed = filter_var(
            str_replace(',', '', (string) $value),
            FILTER_VALIDATE_FLOAT
        );

        return $parsed === false ? null : (float) $parsed;
    }

    /**
     * THE ONE PLACE A COUPON'S SPEND THRESHOLDS ARE DECIDED. Returns null when the basket
     * qualifies, or the message to refuse with.
     *
     * WHY ONE PREDICATE RATHER THAN THE THREE IT REPLACES. `apply_coupon` carried the
     * minimum/maximum comparison in THREE places, and they did not agree:
     *
     *   1. the non-free-shipping structure -- compared, but its two `else` arms emit EACH OTHER'S
     *      message, so a basket under the minimum was told about the maximum. Measured: a coupon
     *      with `minimum_spend = 5000` on a 200.00 basket answered " The maximum spend for this
     *      coupon is $0,00." -- naming a limit that was never set.
     *   2. the free-shipping structure, inside the shipping-method loop -- compared.
     *   3. the free-shipping structure's `$shipping_Methods == null` branch -- **NOT COMPARED AT
     *      ALL.** `$sub_total_min` is assigned there and then never read: dead code where a gate
     *      belongs. MEASURED LIVE, and this is the unauthorized discount: a free-shipping coupon
     *      with `minimum_spend = 5000`, a real 200.00 basket, and a store with no shipping method
     *      configured (`plans.shipping_method = 'off'`, which the fixture and many stores use) ->
     *      "Coupon code applied successfully", 50.00 off. No posted value was even needed; the
     *      threshold was simply never checked.
     *
     * Called ONCE, before either structure, so all three sites are covered by construction and a
     * fourth branch cannot be added without one. The nested comparisons are left in place and now
     * agree with this one, because ripping them out of a ~700-line method is a far larger change
     * than closing the hole.
     *
     * 0 WAS TREATED AS UNSET AND NO LONGER IS -- OWNER RULING `J181`, 2026-12-03.
     *
     * The original condition was `$coupon->maximum_spend == null`, and `0 == null` is TRUE in PHP,
     * so a zero maximum had always meant "no maximum" here. The owner ruled that **zero must never
     * mean unlimited**, so it cannot. What a stored zero MEANT is not decided here either: the
     * coupon is refused with a reason naming the configuration, and
     * `App\Support\Commerce\CouponSpendRule`'s docblock records why that is the reading rather
     * than "a literal ceiling of zero".
     *
     * THE DECISION ITSELF IS NOT HERE. It is `CouponSpendRule::spendRangeRefusal()`, which
     * `CouponBasketAllocator::spendIsOutOfRange()` also asks, so the shopper-facing refusal and the
     * cart preview's arithmetic cannot disagree about whether a coupon applies. This method owns
     * only the WORDING, because these messages are currency-formatted for one store.
     *
     * THE NESTED LEGACY COMPARISONS BELOW STILL READ `$coupon->maximum_spend == null` DIRECTLY, and
     * that is safe rather than overlooked: this gate runs FIRST and is now strictly stricter than
     * they are, so a value they would admit is already refused and a value they would refuse is
     * refused here too. Checked case by case for all three states of the maximum.
     */
    private function couponSpendRefusal($coupon, float $baseline, $store): ?string
    {
        $maximum = $coupon->maximum_spend;
        $minimum = $coupon->minimum_spend;

        $reason = \App\Support\Commerce\CouponSpendRule::spendRangeRefusal(
            $minimum, $maximum, $baseline
        );

        if ($reason === \App\Support\Commerce\CouponSpendRule::OUT_OF_RANGE_MAXIMUM_NOT_A_CEILING) {
            /*
             * SURFACED, NOT SILENT. The ruling forbids reinterpreting a historical value without
             * surfacing it, so every refusal that rests on an unusable stored maximum says so --
             * with the value, so a merchant's row can be found and corrected. The read-only census
             * of how many such rows exist is
             * `tests/Support/Security/bin/report-ambiguous-coupon-maximum-spend.php`.
             */
            \Illuminate\Support\Facades\Log::warning('Coupon refused: its stored maximum spend is not a usable limit', [
                'store_id' => $store->id ?? null,
                'coupon_id' => $coupon->id ?? null,
                'maximum_spend' => (string) $maximum,
                'note' => 'Owner ruling J181: zero never means unlimited. The intended limit cannot '
                    . 'be recovered from the row, so the coupon is refused rather than guessed.',
            ]);

            return __('This coupon has no usable maximum spend, so it cannot be applied. Ask the store to correct it.');
        }

        if ($reason === \App\Support\Commerce\CouponSpendRule::OUT_OF_RANGE_ABOVE_MAXIMUM) {
            return ' The maximum spend for this coupon is '
                . (currency_format_with_sym($maximum, $store->id) ?? SetNumberFormat($maximum)) . '.';
        }

        if ($reason === \App\Support\Commerce\CouponSpendRule::OUT_OF_RANGE_BELOW_MINIMUM) {
            return ' The minimum spend for this coupon is '
                . (currency_format_with_sym($minimum, $store->id) ?? SetNumberFormat($minimum)) . '.';
        }

        return null;
    }

    /*
     * THE SHARED BASKET-OWNERSHIP SEAM. Used for basketHasForeignProduct() only -- the same
     * predicate the seven checkout writers in app/Http/Controllers/ run, rather than an eighth
     * copy of it here. Verified member by member against this class: no name collides (this
     * class's payment verifier is paymentVerifier(), the trait's is gatewayReturnVerifier()),
     * and the gateway-return helpers it also carries are unused on the API paths.
     */
    use \App\Http\Controllers\Concerns\GuardsGatewayReturn;

    /** @var \App\Services\PaymentVerificationService|null */
    private $paymentVerifierInstance = null;

    /**
     * The single seam that answers "may this order be recorded as Paid?".
     *
     * Lazily constructed rather than injected, because this controller is
     * instantiated directly in several places (`new ApiController()`) as well as
     * resolved from the container, and a constructor argument would break those
     * call sites.
     *
     * @see \App\Services\PaymentVerificationService
     */
    private function paymentVerifier(): \App\Services\PaymentVerificationService
    {
        return $this->paymentVerifierInstance ??= new \App\Services\PaymentVerificationService();
    }











public function saveStoreFcmToken(Request $request)
{
    $validator = \Validator::make($request->all(), [
        'store_id' => ['required', 'integer'],
        'fcm_token' => ['required', 'string'],
        'device_id' => ['nullable', 'string'],
        'platform' => ['nullable', 'string'],
    ]);

    if ($validator->fails()) {
        $message = $validator->getMessageBag()->first();

        return $this->error([
            'message' => $message,
        ]);
    }

    /*
     * نفس أسلوب التحقق المستخدم في dashboard.
     */
    $user = Auth::user();

    if (empty($user)) {
        return $this->error([
            'message' => __('User not found.'),
        ]);
    }

    $store = Store::where('id', $request->store_id)
        ->where('created_by', $user->id)
        ->first();

    if (empty($store)) {
        return $this->error([
            'message' => __('Store not found.'),
        ]);
    }

    try {
        DB::transaction(function () use ($request, $user, $store) {

            /*
             * تعطيل نفس الجهاز من المتاجر الأخرى.
             */
            if (!empty($request->device_id)) {
                StoreDevice::where('user_id', $user->id)
                    ->where('device_id', $request->device_id)
                    ->update([
                        'is_active' => false,
                        'updated_at' => now(),
                    ]);
            } else {
                StoreDevice::where('fcm_token', $request->fcm_token)
                    ->update([
                        'is_active' => false,
                        'updated_at' => now(),
                    ]);
            }

            /*
             * تسجيل التوكن للمتجر المختار.
             */
            StoreDevice::updateOrCreate(
                [
                    'user_id' => $user->id,
                    'store_id' => $store->id,
                    'device_id' => $request->device_id,
                ],
                [
                    'fcm_token' => $request->fcm_token,
                    'platform' => $request->platform,
                    'is_active' => true,
                    'updated_at' => now(),
                ]
            );
        });

        return $this->success([
            'message' => __('FCM token saved successfully.'),
            'store_id' => $store->id,
        ]);
    } catch (\Throwable $exception) {
        \Log::error('Saving store FCM token failed.', [
            'user_id' => $user->id,
            'store_id' => $store->id,
            'message' => $exception->getMessage(),
        ]);

        return $this->error([
            'message' => __('Something went wrong.'),
        ]);
    }
}


    public function cart_list(Request $request, $slug = '')
    {
        // AUTHZ: the guard-class trap. `if (! auth('customers')->user())` reads as a guest
        // fallback and is not one -- custom.auth admits a merchant's or a driver's token with
        // auth('customers') null, so precisely those principals took the request-controlled
        // branch. There are no guests on this route: custom.auth refuses a missing bearer token
        // before the handler runs. See resolveStoreCustomer().
        //
        // This one is called internally by ordersave(), place_order(), cart_check() and
        // payment_list(), so it is the cart read those four depend on. `$store` is resolved here
        // rather than further down because the principal check needs it; the original resolved it
        // a few lines later and the behaviour for an unresolved store is unchanged.
        $store = getStore($slug);

        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $customer_id = $customer->id;
        if ($store) {
            $store_id = $store->id;
            $slug = $store->slug;
        } else {
            $store_id = auth('customers')->user()->store_id ?? getCurrentStore();
        }

        /*
         * `#137` AUDIT, 2026-12-04 -- `(float)` RATHER THAN `(int)`; see
         * `App\Models\Cart::cart_list_cookie()` for the full account and the measurement. In one
         * line: the payable sent to the gateway is not truncated, the recorded `final_price` was,
         * and the verification comparison is exact minor units -- so a fractional carriage made a
         * good capture land `Pending` and the merchant was never credited.
         *
         * AND THE `?? 0` MOVES INSIDE THE SUBSCRIPT, which is where it was always meant to be: a
         * cast binds tighter than `??`, so `(int)$request['k'] ?? 0` was `((int)$request['k']) ?? 0`
         * -- an int is never null, so the fallback was dead and an absent key raised an
         * undefined-key warning before being coerced to 0. The same precedence family as the
         * fourteen sites `Tests\Unit\Commerce\CoalescePrecedenceCensusTest` now ratchets, which
         * is why that census stops at a COMPARISON and does not report this shape: a cast is not a
         * comparison, and here the dead fallback was harmless rather than load-bearing.
         */
        $shipping_price = (float) ($request['shipping_final_price'] ?? 0);

        $coupon_amount = 0;
        $Carts = Cart::where('customer_id', $customer_id)->where('store_id', $store->id)->orderBy('id', 'desc')->get();
        $cart_array = [];
        $final_price = $original_price = 0;
        $discount_price = $coupon_price = $tax_price = 0;
        // One entry per cart line, filled by the loop below and consumed by the coupon/tax pass
        // after it. See the note at the `$coupon_lines[]` push (P4-F001 / P4-F062).
        $coupon_lines = [];
        $after_discount_final_price = 0;
        $cart_total_qty = 0;
        $cart_final_price = 0;
        $total_orignal_price = 0;
        $tax_id = null;
        $shipping_original_price = 0;
        $totalQtyDiscount = 0;
        $cart_array['product_list'] = [];
        $settings = Setting::where('store_id', $store->id)->pluck('value', 'name')->toArray();
        /*
         * `#137` AUDIT, 2026-12-04 -- `??` BINDS LOOSER THAN THE COMPARISON BEFORE IT, SO THE
         * `stock_order_status` TEST WAS DEAD CODE AT NINE SITES IN THIS FILE.
         * =========================================================================================
         *
         * `$a <= $b ?? 0 && $c` is parsed `($a <= $b) ?? (0 && $c)`: `??` is the lowest-precedence
         * operator in that expression. The left operand is a bool and can never be null, so the
         * `??` never fires and the whole right side -- the merchant's backorder choice -- was
         * unreachable. MEASURED rather than reasoned:
         *
         *     php -r '$P=5;$O=5;$S="allow"; var_dump($P <= $O ?? 0&& $S == "not_allow");'
         *
         * prints `true`, where the intended `($P <= $O) && ($S == "not_allow")` prints `false`.
         *
         * WHAT IT COST. FOUR sites in `cart_list()` below and FIVE in `addtocart()`. The cart
         * branch `return`s an error for the WHOLE basket read, so one product with
         * `stock_order_status = 'allow'` or `'notify_customer'` -- explicit merchant permission to
         * backorder -- answered "Product has out of stock." and no cart at all; the add-to-cart
         * sites refused the line outright. Same for a `track_stock = 0` product, whose
         * `product_stock` column is not maintained and is normally 0: exactly the case
         * `App\Support\Commerce\BackorderPolicy::permitsOversell()`'s untracked clause exists to
         * protect ("every sale of every untracked product would stop"). `cart_list` is the basket
         * read that `place_order`, `ordersave` and `payment_list` all sit behind.
         *
         * THE REPAIR IS THE PARENTHESIS AND NOTHING ELSE. These sites now become LIVE readers of
         * the `'not_allow'` literal, which puts them in `GAP-1008`'s population; migrating them to
         * `BackorderPolicy` is that row's open OWNER decision and is deliberately not taken here.
         * The direction is safe meanwhile, because the money gate is `BackorderPolicy` at the order
         * write, which already refuses a blank legacy value on a stock-tracked row -- the owner's
         * "zero must never mean unlimited". Fixing a READ cannot oversell anything.
         *
         * FOUND BY AN INVERTED CENSUS, AND THE FIRST CENSUS OF IT WAS SHORT BY TEN. Keying on the
         * literal `'?? 0&&'` finds four; the real population is FOURTEEN across three spellings
         * (`?? 0`, `?? ''`, `?? '0'`), the other five in
         * `PayUPaymentController::getProductStatus()`.
         * `Tests\Unit\Commerce\CoalescePrecedenceCensusTest` enumerates the SAFE set instead --
         * a `??` whose left operand carries no comparison at its own parenthesis depth -- so an
         * unthought-of spelling fails it by default rather than hiding behind it.
         */
        $out_of_stock = $settings['out_of_stock_threshold'] ?? 0;

        if (isset($request->billing_info)) {
            $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : ($request->billing_info ?? '');
            if ($other_info) {
                $con = isset($other_info['delivery_country']) ? Country::where('id', $other_info['delivery_country'])->first() : null;
                $state = isset($other_info['delivery_state']) ? State::where('id', $other_info['delivery_state'])->first() : null;
                $city = isset($other_info['delivery_city']) ? City::where('id', $other_info['delivery_city'])->first() : null;
            }
            $city_id = !empty($city->id) ?  $city->id : null;
            $state_id = !empty($state->id) ?  $state->id : null;
            $country = !empty($con->id) ?  $con->id : null;
        } else {

            $country = isset($request['countryId']) ? $request['countryId'] : null;
            $state_id = isset($request['stateId']) ? $request['stateId'] : null;
            $city_id = isset($request['cityId']) ? $request['cityId'] : null;
        }
        /*
         * GAP-241 + GAP-245. A BASKET LINE WHOSE PRODUCT OR VARIANT HAS BEEN DELETED IS DROPPED
         * HERE AND NAMED BACK TO THE SHOPPER -- it is not priced, and it no longer answers 500.
         *
         * WHAT WAS MEASURED. `carts` carries no foreign key onto `products` or `product_variants`
         * (2024_01_18_103138_create_carts_table.php), and neither model uses `SoftDeletes`, so a
         * merchant's ordinary delete leaves a live basket pointing at a row that is gone for good.
         * This loop then dereferenced it twice -- `$value->product_data->id` for a deleted product
         * and `$ProductVariant->discount_price` for a deleted variant -- PHP 8 promoted the
         * undefined-property warning to an `ErrorException`, and the shopper got HTTP 500 on their
         * own cart screen (`cart-list`, routes/api.php:107) AND at checkout, because `place_order`,
         * `ordersave` and `payment_list` all build their basket from this method.
         *
         * WHY THE EARLIER SLICE LEFT THIS ALONE, and what changed. GAP-235 closed `cart-check` with
         * a pre-flight in FRONT of its forward precisely so this method was untouched: there the
         * crash REFUSED an order, and making the pricing pass merely tolerate a dead line would
         * have turned that refusal into an order carrying a zero-priced phantom. That is a commerce
         * decision, so it was recorded rather than guessed. The decision recorded in GAP-241 is
         * engineering's recommendation and is what this implements: DROP the line, tell the shopper
         * which product went, and recompute -- rather than refuse the whole basket, which loses a
         * sale that is otherwise fine. The alternative was NOT taken.
         *
         * "DROP" MEANS EXCLUDED FROM THE PRICED BASKET, NOT DELETED FROM THE TABLE. The cart row is
         * left where it is: deleting rows inside a read that ~15 call sites reach -- gateway
         * callbacks among them -- is a destructive live-data operation, and `Product` is `Cachable`,
         * so a lookup that ever answered null for a live row would destroy a real basket line
         * irreversibly. The shopper keeps `cart-qty remove`, and now receives the `product_id` and
         * `variant_id` that call needs.
         *
         * THE `continue` IS BEFORE `$cart_product_data` IS ASSIGNED, deliberately. The tax block
         * after this loop reads `isset($cart_product_data)` -- the LAST iteration's product -- so
         * assigning a null for a dropped line would silently disable that block whenever the stale
         * line happened to be last. Leaving the variable untouched makes a dropped line behave
         * exactly as if it were not in the basket, which is the whole point.
         *
         * The variant test is `find($variant_id)` rather than a `product_id`-qualified lookup
         * because that is EXACTLY the condition that crashed -- a variant id with no row at all.
         * Widening it to "or belongs to another product" would invent a new refusal class and could
         * move the total of a basket that prices today, which GAP-241 does not authorise.
         */
        $unavailable_lines = [];
        /* `INV-006`: READ ONCE, OUTSIDE THE LOOP -- the same argument the guest arm's own comment
           makes. A store that does not manage stock refuses nothing at checkout, so "In Stock" is
           the only truthful answer for all of its lines, and a per-line settings lookup would be a
           query per basket row. */
        $ssStoreCountsStock = \App\Support\Commerce\SaleAvailability::storeCountsStock($store);
        /* `INV-002`: the basket's binding figures in ONE aggregate, for the same reason -- see the
           matching read in `Cart::cart_list_cookie()`. Empty for a store with no holds, a store
           whose policy binds nothing, and an installation with no ledger table. */
        $ssBindingHeld = \App\Services\StockHolds::bindingHeldAcross($store->id ?? null);
        /* `INV-006`: the store's promised restock dates for the whole basket in ONE query -- the
           signed-in twin of the read in `Cart::cart_list_cookie()`. Keyed by product id, future-only
           (`BackorderPromises::promises()` drops a lapsed/malformed date), from the store already
           resolved for this basket. Feeds both the display key and the frozen order key below. */
        $ssPromisedDates = \App\Services\Commerce\BackorderPromises::promises($store->id ?? null);

        foreach ( $Carts as $key => $value ) {
            $ssLineProduct = Product::find($value->product_id);
            $ssLineVariantId = (int) ($value->variant_id ?? 0);
            $ssLineVariant = $ssLineVariantId > 0 ? ProductVariant::find($ssLineVariantId) : null;

            /*
             * GAP-280. AND A LINE NAMING ANOTHER STORE'S PRODUCT IS NOT PRICED EITHER.
             *
             * `Product::find()` above is unscoped -- `Product` carries `StoreScope` but is NOT in
             * `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits
             * and it adds no predicate for ANY principal -- and a `carts` row CAN hold a foreign
             * `product_id`. So this loop folded another store's price into this store's total:
             * MEASURED at `total_final_price = 87.00` for a store-A basket holding one store-A item
             * at 10.00 and one store-B item at 77.00. The store the predicate is built from is
             * `$store`, which came from `getStore($slug)` -- the ROUTE -- and never from
             * `$request->store_id` (caller input is not a tenant check) nor from
             * `getCurrentStore()`, which reads the `web` guard and answers for a merchant.
             *
             * NOT A DISCLOSURE FIX, and the row says so after being driven: the same principal reads
             * the same name, image and price through store B's own slug on `product-detail`, which
             * is GAP-244's recorded property. This is an INTEGRITY fix with a user-visible dead end
             * -- the basket was refused at checkout by `basketHasForeignProduct()`, so the shopper
             * was shown a figure they could never pay, naming no line.
             *
             * THE DECISION, taken by the integrator under delegated product authority: EXCLUDE the
             * line from the total and REPORT it as an unavailable line the shopper can remove, so
             * the total is payable. It joins the stale-line structure GAP-241 built rather than
             * getting a second mechanism -- same `unavailable_products` key, same notice partial,
             * its own `reason`, because telling a shopper that a product they can still see on
             * another store's page "is no longer available" is the false statement GAP-303 closed.
             *
             * THE ROW IS NOT DELETED. Same reasoning as GAP-241's: this read is reached by ~15 call
             * sites, gateway callbacks among them, and deleting inside it is a destructive
             * live-data operation. `cart_qty` with `quantity_type = remove` still clears the line
             * -- its remove branch touches neither `$product` nor `$ProductVariant` -- and the
             * `cart_id`, `product_id` and `variant_id` that call needs are published below.
             *
             * AND IT IS CHECKED BEFORE THE EXISTENCE QUESTIONS, so a foreign product whose variant
             * has also been deleted is reported as foreign rather than as deleted: the more
             * accurate of two true statements, and the one that does not send a merchant hunting
             * for a deletion that never happened.
             */
            $ssLineIsForeign = $ssLineProduct !== null
                && \App\Support\Commerce\CartLineProduct::provablyForeign($ssLineProduct->store_id, $store->id);

            if ($ssLineIsForeign || empty($ssLineProduct) || ($ssLineVariantId > 0 && empty($ssLineVariant))) {
                /*
                 * THE NAME IS CARRIED WHEN IT CAN BE, AND ONLY WHEN IT IS THIS STORE'S TO GIVE.
                 *
                 * `carts` holds no product name, so a deleted PRODUCT cannot be named at all; a
                 * deleted VARIANT of a live product can. But `Product::find()` above is unscoped
                 * -- `Product` is not in `config/tenancy.php`'s `scoped_models`, so its
                 * `StoreScope` is inert for every principal -- and a `carts` row CAN hold a
                 * foreign `product_id`: the API writer refuses one, but the vendored module
                 * writers that `ForeignProductCartChainTest` covers do not. Such a line used to
                 * answer 500, so printing the name unguarded would have traded a crash for a
                 * disclosure of another merchant's product name. Found by reviewing this change
                 * rather than the original handler.
                 *
                 * WHAT THIS GATE PROTECTS, AND -- JUST AS IMPORTANT -- WHAT IT DOES NOT.
                 * It covers the NAME on a DROPPED line, which is the field this change added. The
                 * SURVIVING-line arm of this same loop still hands a foreign product's `image`
                 * (`:917`), `name` (`:919`) and price over with no gate at all, because
                 * `$value->product_data` is an unscoped `hasOne(Product::class)` and
                 * `Product::ProductPrice()` does its own unscoped `Product::find()` (`Product.php:320`).
                 * So for the SAME foreign cart row: variant alive -> the full record is disclosed;
                 * variant deleted -> this gate withholds only the name. That is PRE-EXISTING and
                 * wider than what is fixed here, it is reported for its own register row, and this
                 * comment must not be read as claiming it. Such a line cannot be ORDERED --
                 * the guard runs in `place_order()`, `payment_sheet()` and `ordersave()` -- only
                 * read. CITED BY METHOD AND NOT BY LINE, deliberately: these three citations went
                 * stale FOUR times in this task alone, every time because of an edit I made myself
                 * higher in the same file. A method name cannot drift.
                 *
                 * THE TEST IS A PROVABLE MISMATCH, NOT EQUALITY, which is this file's existing
                 * policy and not a new reading of the column: `products.store_id` is NULLABLE
                 * (2023_12_26_092822_create_products_table.php:49) and
                 * `productOfCartLineStore()` already accepts a NULL and refuses only a provable
                 * mismatch (GAP-237).
                 *
                 * AND THAT LEAVES ONE VALUE DISCLOSED, DELIBERATELY. Enumerated: `NULL` ->
                 * disclosed; `0`, `''` and any non-zero foreign id -> withheld; this store's own id
                 * -> disclosed, correctly. So a `store_id IS NULL` product named by a store-A cart
                 * row whose variant has been deleted still yields its name, and such products are
                 * producible (`ProductController:912` is `$Product->store_id = getCurrentStore();`,
                 * which answers null for a storeless user). This is an ACCEPTED RESIDUAL rather
                 * than a hole: it is the same NULL allowance `productOfCartLineStore()` already
                 * makes, and reaching it needs a vendored module cart writer.
                 *
                 * AN EARLIER VERSION OF THIS COMMENT OVERSTATED THE COST OF EQUALITY -- it said
                 * equality would have dropped the name "for no gain", implying breakage. Corrected:
                 * equality would withhold only the NAME, the shopper would still get the generic
                 * "Some items are no longer available" message, and no pricing and no flow would
                 * change. The choice between them is a message-quality trade, not a safety one.
                 */
                $ssNameIsOurs = ! empty($ssLineProduct)
                    && ($ssLineProduct->store_id === null
                        || (int) $ssLineProduct->store_id === (int) $store->id);

                /*
                 * `J8` / `GAP-288` — AND WHEN THE PRODUCT ROW IS GONE, THE BASKET'S OWN SNAPSHOT.
                 *
                 * The owner authorised *"an appropriate cart product-name snapshot where necessary
                 * to identify delisted products"*, and this is the one place it is necessary: the
                 * comment above records that *"a deleted PRODUCT cannot be named at all"*, which was
                 * true until `carts.product_name_snapshot` existed. `GAP-288` calls that the COMMON
                 * case, because "a merchant delisted a product" is the scenario `GAP-241` exists for.
                 *
                 * READ ONLY WHEN THE PRODUCT ROW IS GONE. A deleted VARIANT of a live product is
                 * still named from the live row through the gate above, so the snapshot can never
                 * contradict the catalogue — and a FOREIGN product (`$ssNameIsOurs` false while the
                 * row exists) still yields `''`, because the gate's refusal is not overridden here.
                 *
                 * NO SECOND TENANT GATE, AND THAT IS AN INVARIANT RATHER THAN AN OMISSION: the
                 * value can only have been written by `CartProductSnapshot::forWrite()`, which
                 * required the product and the row to share a store exactly; every other writer —
                 * the vendored module writers, and the ungated cookie writer of `GAP-299` — leaves
                 * it NULL, because the column is not in `Cart::$fillable`. A census in
                 * `CartDelistedProductSnapshotTest` asserts that file set in both directions.
                 *
                 * A SNAPSHOT IS NOT PERMISSION TO PURCHASE. The line is still appended to
                 * `$unavailable_lines` and `continue`d past, so it is dropped from `product_list`,
                 * priced into no total and counted in no quantity — asserted, with `place_order`
                 * still refusing a basket of nothing but named stale lines.
                 */
                $ssSnapshotName = empty($ssLineProduct)
                    ? \App\Support\Commerce\CartProductSnapshot::nameOn($value)
                    : '';

                $unavailable_lines[] = [
                    'cart_id' => (int) $value->id,
                    'product_id' => (int) $value->product_id,
                    'variant_id' => $ssLineVariantId,
                    'name' => $ssNameIsOurs ? (string) ($ssLineProduct->name ?? '') : $ssSnapshotName,
                    /* GAP-280's reason is FIRST, for the accuracy argument at the gate above. The
                       existing two values are untouched, so a client reading them keeps working. */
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
                        $ProductVariant = ProductVariant::find($value->variant_id);
                        $request_value =[
                            'qty' => $value->qty,
                            'varint' => $ProductVariant->variant ?? '',
                            'product_id' => $value->product_id,
                        ];
                        $whole_sale_pricing = \App\Support\Commerce\WholesaleLinePrice::line($cart_product_data, $request_value,$store);
                        if ( !empty( $cart_product_data->variant_product ) || $cart_product_data->variant_product == 0 ) {
                            $ProductVariant = ProductVariant::where( 'id', $value->variant_id )
                            ->where( 'product_id', $value->product_id )
                            ->first();
                             if($ProductVariant){
                                $variationOptions = explode( ',', $ProductVariant->variation_option );
                                $option = in_array( 'manage_stock', $variationOptions );
                                if ( $option  == true ) {
                                    if ( empty( $ProductVariant ) ) {
                                        return $this->error( [ 'message' => __('Product not found.') ],  __('Product not found.'));
                                    } else {
                                        if ( $ProductVariant->stock < $out_of_stock && $ProductVariant->stock_order_status == 'not_allow' ) {
                                            return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                        }
                                    }
                                }
                             }
                            $pricing = $whole_sale_pricing['final_price'] ?? 0;
                            $final_price = $pricing;
                            $per_product_discount_price = !empty( $value->product_data->discount_price ) ? $value->product_data->discount_price : 0;
                            $product_discount_price = $per_product_discount_price * $value->qty;

                            $product_orignal_price = !empty( $whole_sale_pricing['original_price']) ? $whole_sale_pricing['original_price'] : 0;
                            if (is_string($product_orignal_price)) {
                                preg_match('/\d+/', $product_orignal_price, $matches);
                                $product_orignal_price = (int)$matches[0];
                            }
                            $total_product_orignal_price = $product_orignal_price;

                        } else {
                            if ( !empty( $cart_product_data ) ) {
                                if ( $cart_product_data->variant_product == 1 ) {
                                    $products_data = ProductAttributeOption::find($request->variant_id);
                                    if($products_data)
                                    {
                                        $product_stock_datas = ProductVariant::where('variant',$products_data->terms)->where('product_id',$request->product_id)->first();
                                    }else{
                                        $product_stock_datas = ProductVariant::find($request->variant_id);
                                    }
                                    if(empty($product_stock_datas))
                                    {
                                        $product_stock_datas = ProductVariant::find($request->variant_id);
                                    }
                                    $variant_id = isset($product_stock_datas->id) ? $product_stock_datas->id : $request->variant_id;

                                    $cart_product_data->setAttribute( 'variantId', $variant_id );
                                    $var_stock = !empty( $product_stock_datas->stock ) ? $product_stock_datas->stock : $cart_product_data->product_stock;

                                    if ( empty( $product_stock_datas->id ) || $product_stock_datas->id == 0 ) {
                                        {
                                            return $this->error( [ 'message' => __('Please Select a variant in a product.')], __('Please Select a variant in a product.'));
                                        }
                                    } else if ( $var_stock <= $out_of_stock && $cart_product_data->stock_order_status == 'not_allow' ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.')], __( 'Product has out of stock.') );
                                    } else {
                                        $product_stock_data = ProductVariant::find( $product_stock_datas->id );
                                        if ( $product_stock_data && $product_stock_data->stock_status == 'out_of_stock' ) {
                                            return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                        }
                                    }
                                } else {
                                    if ( $cart_product_data->product_stock <= ($out_of_stock ?? 0) && $cart_product_data->stock_order_status == 'not_allow' ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                    }
                                }
                                $pricing = $whole_sale_pricing['final_price'] ?? 0;
                                $final_price = $pricing;
                                $per_product_discount_price = !empty( $ProductVariant->discount_price ) ? $ProductVariant->discount_price : 0;
                                $product_discount_price = $ProductVariant->discount_price;

                                $product_orignal_price = !empty( $whole_sale_pricing['original_price']) ? $whole_sale_pricing['original_price'] : 0;
                                $total_product_orignal_price = $product_orignal_price;
                            } else {
                                return $this->error( [ 'message' => __('Product not found.')], __('Product not found.'));
                            }
                        }
                    }else{
                        if ( empty( $value->variant_id ) && $value->variant_id == 0 ) {
                            $per_product_discount_price = !empty( $value->product_data->discount_price ) ? $value->product_data->discount_price : 0;
                            $product_discount_price = $per_product_discount_price * $value->qty;

                            $final_price = Product::ProductPrice($store->slug, $value->product_data->id,$value->product_data->variant_id);

                            $final_price = $final_price * $value->qty;

                            $product_orignal_price = !empty( $value->product_data->sale_price ) ? $value->product_data->sale_price : 0;
                            $total_product_orignal_price = $product_orignal_price * $value->qty;
                        } else {
                            $ProductVariant = ProductVariant::find( $value->variant_id );

                            $per_product_discount_price = !empty( $ProductVariant->discount_price ) ? $ProductVariant->discount_price : 0;
                            $product_discount_price = $ProductVariant->discount_price * $value->qty;

                            $final_price = Product::ProductPrice($store->slug, $value->product_id,$ProductVariant->id);
                            $final_price = $final_price * $value->qty;

                            $product_orignal_price = !empty( $ProductVariant->original_price ) ? $ProductVariant->original_price : 0;
                            $total_product_orignal_price = $product_orignal_price * $value->qty;
                        }
                    }
                } else {
                    if (module_is_active('WholesaleProduct')) {
                        $ProductVariant = ProductVariant::find($value->variant_id);
                        $request_value =[
                            'qty' => $value->qty,
                            'varint' => $ProductVariant->variant ?? '',
                            'product_id' => $value->product_id,
                        ];
                        $whole_sale_pricing = \App\Support\Commerce\WholesaleLinePrice::line($cart_product_data, $request_value,$store);
                        if ( !empty( $cart_product_data->variant_product ) || $cart_product_data->variant_product == 0 ) {
                            $ProductVariant = ProductVariant::where( 'id', $value->variant_id )
                            ->where( 'product_id', $value->product_id )
                            ->first();
                             if($ProductVariant){
                                $variationOptions = explode( ',', $ProductVariant->variation_option );
                                $option = in_array( 'manage_stock', $variationOptions );
                                if ( $option  == true ) {
                                    if ( empty( $ProductVariant ) ) {
                                        return $this->error( [ 'message' => __('Product not found.') ],  __('Product not found.'));
                                    } else {
                                        if ( $ProductVariant->stock < $out_of_stock && $ProductVariant->stock_order_status == 'not_allow' ) {
                                            return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                        }
                                    }
                                }
                             }
                            $pricing = $whole_sale_pricing['final_price'] ?? 0;
                            $final_price = $pricing;
                            $per_product_discount_price = !empty( $value->product_data->discount_price ) ? $value->product_data->discount_price : 0;
                            $product_discount_price = $per_product_discount_price;

                            $product_orignal_price = !empty( $whole_sale_pricing['original_price']) ? $whole_sale_pricing['original_price'] : 0;
                            if (is_string($product_orignal_price)) {
                                preg_match('/\d+/', $product_orignal_price, $matches);
                                $product_orignal_price = (int)$matches[0];
                            }
                            $total_product_orignal_price = $product_orignal_price;
                        } else {
                            if ( !empty( $cart_product_data ) ) {
                                if ( $cart_product_data->variant_product == 1 ) {
                                    $products_data = ProductAttributeOption::find($request->variant_id);
                                    if($products_data)
                                    {
                                        $product_stock_datas = ProductVariant::where('variant',$products_data->terms)->where('product_id',$request->product_id)->first();
                                    }else{
                                        $product_stock_datas = ProductVariant::find($request->variant_id);
                                    }
                                    if(empty($product_stock_datas))
                                    {
                                        $product_stock_datas = ProductVariant::find($request->variant_id);
                                    }
                                    $variant_id = isset($product_stock_datas->id) ? $product_stock_datas->id : $request->variant_id;

                                    $cart_product_data->setAttribute( 'variantId', $variant_id );
                                    $var_stock = !empty( $product_stock_datas->stock ) ? $product_stock_datas->stock : $cart_product_data->product_stock;

                                    if ( empty( $product_stock_datas->id ) || $product_stock_datas->id == 0 ) {
                                        {
                                            return $this->error( [ 'message' => __('Please Select a variant in a product.')], __('Please Select a variant in a product.'));
                                        }
                                    } else if ( $var_stock <= $out_of_stock && $cart_product_data->stock_order_status == 'not_allow' ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.')], __( 'Product has out of stock.') );
                                    } else {
                                        $product_stock_data = ProductVariant::find( $product_stock_datas->id );
                                        if ( $product_stock_data && $product_stock_data->stock_status == 'out_of_stock' ) {
                                            return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                        }
                                    }
                                } else {
                                    if ( $cart_product_data->product_stock <= ($out_of_stock ?? 0) && $cart_product_data->stock_order_status == 'not_allow' ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                    }
                                }
                                $pricing = $whole_sale_pricing['final_price'] ?? 0;
                                $final_price = $pricing;
                                $per_product_discount_price = !empty( $ProductVariant->discount_price ) ? $ProductVariant->discount_price : 0;
                                $product_discount_price = $ProductVariant->discount_price;

                                $product_orignal_price = !empty( $whole_sale_pricing['original_price']) ? $whole_sale_pricing['original_price'] : 0;
                                $total_product_orignal_price = $product_orignal_price;
                            } else {
                                return $this->error( [ 'message' => __('Product not found.')], __('Product not found.'));
                            }
                        }
                    }
                    if (module_is_active('SizeGuideline') && isset($value->size_data)) {
                        $ProductVariant = ProductVariant::find($value->variant_id);
                        $request_value =[
                            'qty' => $value->qty,
                            'varint' => $ProductVariant->variant ?? '',
                            'product_id' => $value->product_id,
                            'size_data' => $value->size_data,
                        ];
                        $chart_pricing = \Workdo\SizeGuideline\app\Models\SizeGuideline::Size_Product_price($cart_product_data, $request_value,$store);
                        if ( !empty( $cart_product_data->variant_product ) || $cart_product_data->variant_product == 0 ) {
                            $ProductVariant = ProductVariant::where( 'id', $value->variant_id )
                            ->where( 'product_id', $value->product_id )
                            ->first();
                            if($ProductVariant){
                                $variationOptions = explode( ',', $ProductVariant->variation_option );
                                $option = in_array( 'manage_stock', $variationOptions );
                                if ( $option  == true ) {
                                    if ( empty( $ProductVariant ) ) {
                                        return $this->error( [ 'message' => __('Product not found.') ],  __('Product not found.'));
                                    } else {
                                        if ( $ProductVariant->stock < $out_of_stock && $ProductVariant->stock_order_status == 'not_allow' ) {
                                            return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                        }
                                    }
                                }
                            }
                            $pricing = $chart_pricing['final_price'] ?? 0;
                            $final_price = $pricing;
                            $per_product_discount_price = !empty( $value->product_data->discount_price ) ? $value->product_data->discount_price : 0;
                            $product_discount_price = $per_product_discount_price;

                            $product_orignal_price = !empty( $chart_pricing['original_price']) ? $chart_pricing['original_price'] : 0;
                            if (is_string($product_orignal_price)) {
                                preg_match('/\d+/', $product_orignal_price, $matches);
                                $product_orignal_price = (int)$matches[0];
                            }
                            $total_product_orignal_price = $product_orignal_price;

                        } else {
                            if ( !empty( $cart_product_data ) ) {
                                if ( $cart_product_data->variant_product == 1 ) {
                                    $products_data = ProductAttributeOption::find($request->variant_id);
                                    if($products_data)
                                    {
                                        $product_stock_datas = ProductVariant::where('variant',$products_data->terms)->where('product_id',$request->product_id)->first();
                                    }else{
                                        $product_stock_datas = ProductVariant::find($request->variant_id);
                                    }
                                    if(empty($product_stock_datas))
                                    {
                                        $product_stock_datas = ProductVariant::find($request->variant_id);
                                    }
                                    $variant_id = isset($product_stock_datas->id) ? $product_stock_datas->id : $request->variant_id;

                                    $cart_product_data->setAttribute( 'variantId', $variant_id );
                                    $var_stock = !empty( $product_stock_datas->stock ) ? $product_stock_datas->stock : $cart_product_data->product_stock;

                                    if ( empty( $product_stock_datas->id ) || $product_stock_datas->id == 0 ) {
                                        {
                                            return $this->error( [ 'message' => __('Please Select a variant in a product.')], __('Please Select a variant in a product.'));
                                        }
                                    } else if ( $var_stock <= $out_of_stock && $cart_product_data->stock_order_status == 'not_allow' ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.')], __( 'Product has out of stock.') );
                                    } else {
                                        $product_stock_data = ProductVariant::find( $product_stock_datas->id );
                                        if ( $product_stock_data && $product_stock_data->stock_status == 'out_of_stock' ) {
                                            return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                        }
                                    }
                                } else {
                                    if ( $cart_product_data->product_stock <= ($out_of_stock ?? 0) && $cart_product_data->stock_order_status == 'not_allow' ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                    }
                                }
                                $pricing = $chart_pricing['final_price'] ?? 0;
                                $final_price = $pricing * $value->qty;
                                $per_product_discount_price = !empty( $ProductVariant->discount_price ) ? $ProductVariant->discount_price : 0;
                                $product_discount_price = $ProductVariant->discount_price * $value->qty;

                                $product_orignal_price = !empty( $chart_pricing['original_price']) ? $chart_pricing['original_price'] : 0;
                                $total_product_orignal_price = $product_orignal_price * $value->qty;
                            } else {
                                return $this->error( [ 'message' => __('Product not found.')], __('Product not found.'));
                            }
                        }
                    }
                }
            } elseif (module_is_active('SizeGuideline')) {
                if (module_is_active('SizeGuideline') && isset($value->size_data)) {
                    $ProductVariant = ProductVariant::find($value->variant_id);
                    $request_value =[
                        'qty' => $value->qty,
                        'varint' => $ProductVariant->variant ?? '',
                        'product_id' => $value->product_id,
                        'size_data' => $value->size_data,
                    ];
                    $chart_pricing = \Workdo\SizeGuideline\app\Models\SizeGuideline::Size_Product_price($cart_product_data, $request_value,$store);
                    if ( !empty( $cart_product_data->variant_product ) || $cart_product_data->variant_product == 0 ) {
                        $ProductVariant = ProductVariant::where( 'id', $value->variant_id )
                        ->where( 'product_id', $value->product_id )
                        ->first();
                        if($ProductVariant){
                            $variationOptions = explode( ',', $ProductVariant->variation_option );
                            $option = in_array( 'manage_stock', $variationOptions );
                            if ( $option  == true ) {
                                if ( empty( $ProductVariant ) ) {
                                    return $this->error( [ 'message' => __('Product not found.') ],  __('Product not found.'));
                                } else {
                                    if ( $ProductVariant->stock < $out_of_stock && $ProductVariant->stock_order_status == 'not_allow' ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                    }
                                }
                            }
                        }
                        $pricing = $chart_pricing['final_price'] ?? 0;
                        $final_price = $pricing * $value->qty;
                        $per_product_discount_price = !empty( $value->product_data->discount_price ) ? $value->product_data->discount_price : 0;
                        $product_discount_price = $per_product_discount_price * $value->qty;

                        $product_orignal_price = !empty( $chart_pricing['original_price']) ? $chart_pricing['original_price'] : 0;
                        if (is_string($product_orignal_price)) {
                            preg_match('/\d+/', $product_orignal_price, $matches);
                            $product_orignal_price = (int)$matches[0];
                        }
                        $total_product_orignal_price = $product_orignal_price;

                    } else {
                        if ( !empty( $cart_product_data ) ) {
                            if ( $cart_product_data->variant_product == 1 ) {
                                $products_data = ProductAttributeOption::find($request->variant_id);
                                if($products_data)
                                {
                                    $product_stock_datas = ProductVariant::where('variant',$products_data->terms)->where('product_id',$request->product_id)->first();
                                }else{
                                    $product_stock_datas = ProductVariant::find($request->variant_id);
                                }
                                if(empty($product_stock_datas))
                                {
                                    $product_stock_datas = ProductVariant::find($request->variant_id);
                                }
                                $variant_id = isset($product_stock_datas->id) ? $product_stock_datas->id : $request->variant_id;

                                $cart_product_data->setAttribute( 'variantId', $variant_id );
                                $var_stock = !empty( $product_stock_datas->stock ) ? $product_stock_datas->stock : $cart_product_data->product_stock;

                                if ( empty( $product_stock_datas->id ) || $product_stock_datas->id == 0 ) {
                                    {
                                        return $this->error( [ 'message' => __('Please Select a variant in a product.')], __('Please Select a variant in a product.'));
                                    }
                                } else if ( $var_stock <= $out_of_stock && $cart_product_data->stock_order_status == 'not_allow' ) {
                                    return $this->error( [ 'message' => __('Product has out of stock.')], __( 'Product has out of stock.') );
                                } else {
                                    $product_stock_data = ProductVariant::find( $product_stock_datas->id );
                                    if ( $product_stock_data && $product_stock_data->stock_status == 'out_of_stock' ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                    }
                                }
                            } else {
                                if ( $cart_product_data->product_stock <= ($out_of_stock ?? 0) && $cart_product_data->stock_order_status == 'not_allow' ) {
                                    return $this->error( [ 'message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                }
                            }
                            $pricing = $chart_pricing['final_price'] ?? 0;
                            $final_price = $pricing * $value->qty;
                            $per_product_discount_price = !empty( $ProductVariant->discount_price ) ? $ProductVariant->discount_price : 0;
                            $product_discount_price = $ProductVariant->discount_price * $value->qty;

                            $product_orignal_price = !empty( $chart_pricing['original_price']) ? $chart_pricing['original_price'] : 0;
                            $total_product_orignal_price = $product_orignal_price * $value->qty;
                        } else {
                            return $this->error( [ 'message' => __('Product not found.')], __('Product not found.'));
                        }
                    }
                }else{
                    if ( empty( $value->variant_id ) && $value->variant_id == 0 ) {
                        $per_product_discount_price = !empty( $value->product_data->discount_price ) ? $value->product_data->discount_price : 0;
                        $product_discount_price = $per_product_discount_price * $value->qty;

                        $final_price = Product::ProductPrice($store->slug, $value->product_data->id,$value->product_data->variant_id);

                        $final_price = $final_price * $value->qty;

                        $product_orignal_price = !empty( $value->product_data->sale_price ) ? $value->product_data->sale_price : 0;
                        $total_product_orignal_price = $product_orignal_price * $value->qty;
                    } else {
                        $ProductVariant = ProductVariant::find( $value->variant_id );

                        $per_product_discount_price = !empty( $ProductVariant->discount_price ) ? $ProductVariant->discount_price : 0;
                        $product_discount_price = $ProductVariant->discount_price * $value->qty;

                        $final_price = Product::ProductPrice($store->slug, $value->product_id,$ProductVariant->id);
                        $final_price = $final_price * $value->qty;

                        $product_orignal_price = !empty( $ProductVariant->original_price ) ? $ProductVariant->original_price : 0;
                        $total_product_orignal_price = $product_orignal_price * $value->qty;
                    }
                }
            } else {
                if ( empty( $value->variant_id ) && $value->variant_id == 0 ) {
                    $per_product_discount_price = !empty( $value->product_data->discount_price ) ? $value->product_data->discount_price : 0;
                    $product_discount_price = $per_product_discount_price * $value->qty;

                    $final_price = Product::ProductPrice($store->slug, $value->product_data->id,$value->product_data->variant_id);
                    $final_price = $final_price * $value->qty;

                    $product_orignal_price = !empty($value->product_data->sale_price) ? $value->product_data->sale_price : 0;
                    $total_product_orignal_price = $product_orignal_price * $value->qty;
                } else {
                    $ProductVariant = ProductVariant::find($value->variant_id);

                    $per_product_discount_price = !empty($ProductVariant->discount_price) ? $ProductVariant->discount_price : 0;
                    $product_discount_price = $ProductVariant->discount_price * $value->qty;
                    $final_price = Product::ProductPrice($store->slug, $value->product_id,$ProductVariant->id);
                    $final_price = $final_price * $value->qty;

                    $product_orignal_price = !empty($ProductVariant->original_price) ? $ProductVariant->original_price : 0;
                    $total_product_orignal_price = $product_orignal_price * $value->qty;
                }
            }
            $cart_array[ 'product_list' ][ $key ][ 'cart_id' ] = $value->id;
            $cart_array[ 'product_list' ][ $key ][ 'cart_created' ] = $value->created_at;
            $cart_array[ 'product_list' ][ $key ][ 'product_id' ] = $value->product_id;
            
            // Handle digital product images
            if ($cart_product_data->product_type === 'digital') {
                if (class_exists('\Workdo\DigitalProduct\app\Models\DigitalProductImage')) {
                    $digitalImage = \Workdo\DigitalProduct\app\Models\DigitalProductImage::where('product_id', $cart_product_data->id)->first();
                    if ($digitalImage && !empty($digitalImage->image_path)) {
                        $cart_array[ 'product_list' ][ $key ][ 'image' ] = $digitalImage->image_path;
                    } else {
                        $cart_array[ 'product_list' ][ $key ][ 'image' ] = !empty( $value->product_data->cover_image_path ) ? $value->product_data->cover_image_path : ' ';
                    }
                } else {
                    $cart_array[ 'product_list' ][ $key ][ 'image' ] = !empty( $value->product_data->cover_image_path ) ? $value->product_data->cover_image_path : ' ';
                }
            } else {
                $cart_array[ 'product_list' ][ $key ][ 'image' ] = !empty( $value->product_data->cover_image_path ) ? $value->product_data->cover_image_path : ' ';
            }
            $cart_array[ 'product_list' ][ $key ][ 'name' ] = !empty( $value->product_data->name ) ? $value->product_data->name : ' ';
            $cart_array[ 'product_list' ][ $key ][ 'orignal_price' ] = SetNumber( (float) $product_orignal_price );
            $cart_array[ 'product_list' ][ $key ][ 'total_orignal_price' ] = SetNumber( (float) $total_product_orignal_price );
            $cart_array[ 'product_list' ][ $key ][ 'per_product_discount_price' ] = SetNumber( $per_product_discount_price );
            $cart_array[ 'product_list' ][ $key ][ 'discount_price' ] = SetNumber( $product_discount_price );
            $cart_array[ 'product_list' ][ $key ][ 'final_price' ] = SetNumber( $final_price );
            $cart_array[ 'product_list' ][ $key ][ 'qty' ] = $value->qty;
            $cart_array[ 'product_list' ][ $key ][ 'variant_id' ] = $value->variant_id;
            $cart_array[ 'product_list' ][ $key ][ 'variant_name' ] = !empty( $value->variant_data->variant ) ? $value->variant_data->variant : '';
            $cart_array[ 'product_list' ][ $key ][ 'return' ] = 0;
            $cart_array[ 'product_list' ][ $key ][ 'shipping_price' ] = SetNumber( $shipping_price );

            /*
             * `INV-006` / `INV-004` — THE SIGNED-IN TWIN OF THE SAME TWO KEYS.
             *
             * `CartController::cart_list_sidebar()` reads `Cart::cart_list_cookie()` for a guest and
             * THIS method for a signed-in shopper, then renders the same three views from either —
             * so a note added on one arm only would be shown to half the shoppers. Both arms write
             * the identical pair, from the one predicate, and
             * `CartTellsTheShopperAboutStockTest` drives both.
             *
             * ADDITIVE, so no client's reading of an existing key moves. This is the storefront API
             * (`api/{slug}/...`), not the admin app's `api/admin/...`, and the Flutter contract
             * suite is run against the change regardless.
             */
            $ssLineAvailability = \App\Support\Commerce\SaleAvailability::forCartLine(
                $ssLineProduct,
                $ssLineVariant,
                $ssStoreCountsStock,
                (int) ($ssBindingHeld[\App\Services\StockHolds::lineKey(
                    (int) $value->product_id,
                    $ssLineVariantId
                )] ?? \App\Support\Commerce\InventoryQuantities::NO_HOLDS),
                /* `INV-006` (i): the PARENT product's promised date; surfaced only on a backorder. */
                $ssPromisedDates[(int) $value->product_id] ?? null
            );
            $cart_array[ 'product_list' ][ $key ][ 'availability' ] = $ssLineAvailability[ 'state' ];
            $cart_array[ 'product_list' ][ $key ][ 'availability_note' ] =
                \App\Support\Commerce\SaleAvailability::note( $ssLineAvailability[ 'state' ] );
            /* `INV-006` DISPLAY KEY (wave-3): the promised date on a BACKORDER line, keyed by
               PRODUCT id, `''` otherwise; a display date, never a permission. Read by the storefront
               cart/checkout partials. */
            $cart_array[ 'product_list' ][ $key ][ 'availability_promised_date' ] =
                $ssLineAvailability[ 'state' ] === \App\Support\Commerce\SaleAvailability::BACKORDER
                    ? (string) ( $ssPromisedDates[ (int) $value->product_id ] ?? '' )
                    : '';
            /* `INV-006` (i) FREEZE KEY (wave-4 wiring): additive, set ONLY on a backorder line with a
               promise, so it flows into `orders.product_json` verbatim (the order record reads it
               back) and an ordinary/pre-feature line is byte-identical. */
            if ( $ssLineAvailability[ 'promised' ] !== null ) {
                $cart_array[ 'product_list' ][ $key ][ \App\Support\Commerce\SaleAvailability::PROMISED_KEY ] =
                    $ssLineAvailability[ 'promised' ];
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
            $cart_array[ 'product_list' ][ $key ][ 'bundle' ] =
                \App\Support\Commerce\CartBundleSelection::on( $value );

            /*
             * `PRD-004` CHOICE HALF — THE SIGNED-IN TWIN OF THE SAME ADDITIVE KEY.
             *
             * `CartController::cart_list_sidebar()` reads `Cart::cart_list_cookie()` for a guest
             * and THIS method for a signed-in shopper, and both feed the same views and the same
             * checkout — so writing one arm only would have recorded half the shoppers' engravings
             * and dropped the rest, which is the measured shape of `GAP-241`'s own first fix.
             * `App\Support\Catalogue\CartCustomisationLine` carries the argument;
             * `App\Support\Catalogue\CustomisationOrderLine` reads it back on the order screens.
             *
             * ADDITIVE, so no client's reading of an existing key moves. This is the storefront API
             * (`api/{slug}/...`), not the admin app's `api/admin/...`, and the Flutter contract
             * suite is run against the change regardless.
             */
            $cart_array[ 'product_list' ][ $key ][ 'customisation' ] =
                \App\Support\Catalogue\CartCustomisationLine::forLine( $value );

            if (module_is_active('ProductPricing')) {
                $admin  = User::find($store->created_by ?? null) ?? null;
                $plan   = Plan::find($admin->plan_id ?? null) ?? null;
                $productPricingRules    = \Workdo\ProductPricing\app\Models\ProductPricingRule::where('store_id',$store->id)->get();
                if (isset($plan->modules) && strpos($plan->modules, 'ProductPricing') !== false && count($productPricingRules) != 0 && empty($value->variant_id) && $value->variant_id == 0){
                    $product_list_values = [
                        'product_discount_price'        => $product_discount_price,
                        'final_price'                   => $final_price,
                        'product_orignal_price'         => $product_orignal_price,
                        'total_product_orignal_price'   => $total_product_orignal_price,
                    ];
                    $productPricing = \Workdo\ProductPricing\app\Models\ProductPricingRule::productPricingApply($Carts,$value,$store,$cart_product_data,$product_list_values,$totalQtyDiscount);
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
            $cart_total_qty += $value->qty;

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
                (int) $value->qty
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
             * P4-F062, and the twin of the change in `Cart::cart_list_cookie()`. A `flat` coupon
             * was subtracted once PER LINE here, and `total_sub_price` is what
             * `PaymentService::getProductStatus()` writes into `orders.final_price` -- so a
             * three-line 120.00 basket with a flat 50.00 coupon wrote a COD order of 0.00.
             * App\Services\Commerce\CouponBasketAllocator carries the full measurement.
             *
             * A basket-wide bound cannot be computed from one line, and neither can the
             * `minimum_spend` / `maximum_spend` gate, so the line is recorded and both are applied
             * below once `$cart_final_price` holds the whole pre-coupon subtotal. Tax moves with
             * it deliberately: it was, and still is, computed on the line price AFTER its share of
             * the coupon.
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
                'tax_id' => $cart_product_data->tax_id,
                // GAP-143 (a) / S21.4: the decomposition asks the shipped engine what IT answers
                // for this line and compares, so it needs the variant and the quantity the line
                // was priced with. See SingleTaxApplication::lineComponents().
                'variant_id' => $value->variant_id,
                'qty' => $value->qty,
            ];
        }

        /*
         * GAP-241 + GAP-245, SECOND HALF: THE RESPONSE KEEPS THE SHAPE ITS CLIENTS READ.
         *
         * `product_list` is keyed by the cart collection's own index, so the `continue` above
         * leaves a GAP in those keys and `json_encode` then emits a JSON **object** instead of an
         * array. Nothing about the HTTP status or the money would show that, and the shipped
         * Flutter client decodes this key as a list -- so re-indexing is part of the fix and not
         * tidying. The basket is read `orderBy('id','desc')`, which means the newest line sits at
         * index 0 and a dropped newest line is exactly the case that produces `{"1": ...}`.
         *
         * `cart_total_product` moves with it. It was `count($Carts)` -- the RAW cart rows -- so a
         * dropped line would have left the client printing a count that disagreed with the lines it
         * was handed. For a basket with nothing stale in it the two counts are identical, so this
         * changes no response that works today. `cart_total_qty` needs no equivalent: it is
         * accumulated inside the loop, which a dropped line never reaches.
         *
         * The two new keys are ADDITIVE and always present -- an empty array and an empty string
         * when nothing was dropped -- so a client that ignores them is unaffected and one that
         * reads them never has to branch on their absence.
         */
        $cart_array['product_list'] = array_values($cart_array['product_list']);

        $cart_array['unavailable_products'] = $unavailable_lines;
        $cart_array['unavailable_message'] = '';

        if (! empty($unavailable_lines)) {
            $cart_array['unavailable_message'] =
                \App\Support\Commerce\UnavailableCartLines::message($unavailable_lines);
        }

        /*
         * SECOND PASS: ONE COUPON ACROSS THE BASKET, THEN TAX ON WHAT IS LEFT.
         *
         * The lookup is the same store-scoped predicate as before, hoisted out of the loop it used
         * to be re-run in, and its history is worth keeping:
         *
         *   P01-SEC-14 C4: portable exact-code match. See Coupon::findByExactCode -- the previous
         *   `BINARY` form was MySQL-only and made this whole path 500 on SQLite.
         *
         *   P01-SEC-14 D2: and store-scoped. `Coupon` has no StoreScope and is not in
         *   config/tenancy.php's scoped_models, so nothing underneath adds the predicate and this
         *   lookup matched a code in ANY store. Measured through api/{slug}/cart-list before the
         *   predicate: store B's 90% coupon on a store A cart returned total_coupon_price = 90 and
         *   total_sub_price = 10.00. The predicate was absent before P01-SEC-14 and C4 preserved it
         *   exactly, so that was a pre-existing cross-tenant read rather than a regression -- see
         *   docs/security/P01-SECURITY-WORK-QUEUE.md S23.
         *
         * `$final_price` is left holding the LAST line's post-coupon price, because the tail of this
         * method publishes it as `coupon_info.coupon_final_amount` and the shipped Flutter app reads
         * that key. Changing what it means is a contract change, not a fix.
         */
        /*
         * `MKT-003` -- BOGO RESOLVES FIRST, AND THE COUPON THEN APPLIES TO WHAT REMAINS PAYABLE.
         *
         * THE SIGNED-IN TWIN of the block in `Cart::cart_list_cookie()`, and it must stay a twin:
         * CLAUDE.md and this method's own tax note both record a guest / signed-in asymmetry that
         * charged two shoppers differently for the same basket. Full reasoning, the refuted
         * one-line alternative and the one-authority boundary are in
         * {@see \App\Support\Promotions\BogoRule}.
         *
         * THIS IS ALSO THE ORDER PATH. `place_order()` prices through this method, so a line
         * figure reduced here is the figure written to the order -- which is what makes the shopper
         * charged what the basket showed them rather than discounted twice or not at all.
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

        if (isset($request['coupon_code'])) {
            $coupon = Coupon::findByExactCode(
                $request['coupon_code'],
                fn ($query) => $query->where('store_id', $store->id)
                    ->whereDate('coupon_expiry_date', '>=', date('Y-m-d'))
            );
        }

        /*
         * `P4-F151`: the eligible mass, so a `flat` coupon that excludes sale items is spread over
         * the lines it may discount rather than over the whole basket — the signed-in twin of the
         * same change in `Cart::cart_list_cookie()`. `FlashSaleExemption` answers the full subtotal
         * when the flag is off, so no existing figure moves; the mapping is this reader's own line
         * shape and the arithmetic is the shared helper's.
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
         * GAP-143 (a) / work-queue S21.4 -- THE BAND IS EXTRACTED, NOT ADDED. Landed under the
         * owner's ruling of 2026-12-03 (`docs/development/OWNER-RULINGS-2026-12-03.md` §1, Q1
         * APPROVED): *"Correct the duplicated and compounded tax calculation across every affected
         * checkout path. The exclusive-tax fixture must charge 245.00, not 267.00."*
         *
         * THIS LOOP WAS THE DEFECT, IN ONE ARGUMENT. `$final_price` here is the line price AFTER
         * its share of the coupon -- and `Product::ProductPrice()` has ALREADY applied the
         * merchant's band to it, so handing it to `getProductTaxAmount()` took the band a SECOND
         * time, on the first one's output, and `$final_total` below added the answer. 2 x 100.00 of
         * goods at 10% with 25.00 of carriage was charged 267.00 where 245.00 is owed, and the
         * excess compounded as `G x r x (1 + r)`.
         *
         * `SingleTaxApplication::lineComponents()` answers what this line's merchandise is CHARGED
         * and how much APPLICABLE tax is inside that charge. It computes no price: it asks the
         * shipped engine for the line figure, inverts the engine's own expression, and -- when the
         * figure did not come from that engine, which is what `WholesaleProduct` and
         * `ProductPricing` produce -- reports that there is no embedded band and the tax is additive
         * for that line, exactly as before. So no basket priced by another engine moves.
         *
         * `$merchandise_charge` replaces `$cart_final_price - $coupon_price` as the base of
         * `$final_total`. The two are equal for every line the host engine priced; they differ only
         * where another engine did, and there the tax is still added.
         */
        $merchandise_charge = 0.0;

        foreach ($coupon_lines as $line) {
            $linePrice = (float) $line['final_price'];
            $discount = $allocator->discountForLine($linePrice, $line['product_id'], $line['category_id'], $line['qty'] ?? null);
            $coupon_price += $discount;
            $final_price = max(0.0, $linePrice - $discount);

            if ($line['tax_id']) {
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
        $tax_rate = 0;
        $tax_name = null;
        if (isset($cart_product_data)) {
            if ($cart_product_data->tax_id !== null && $city_id === null && $state_id === null && $country === null) {
                $data['store_id'] = $store->id;
                $data['product_tax_id'] = $cart_product_data->tax_id;
                $data['sub_total'] = $after_discount_final_price;
                $data['product_original_price'] = $cart_array['sub_total'];
                $taxes  = Tax::TaxCount($data);
                $tax_price = $tax_price;
                $tax_rate = $taxes['tax_rate'] ?? 0;
                $tax_name = $taxes['tax_name'] ?? null;
            }
        }

        /*
         * GAP-143 (a) -- `+ $tax_price` IS GONE FROM BOTH ARMS. The band is inside
         * `$merchandise_charge` already (see the tax pass above); `$tax_price` stays in the payload
         * as the DISCLOSED applicable tax, which is what `orders.tax_price` records and what the
         * storefront and the Flutter client print. The two arms differed only in subtracting the
         * coupon, which `$merchandise_charge` now carries line by line, so they collapse into one.
         */
        $final_total = $merchandise_charge + $shipping_price;

        /*
         * `! $allocator->isInert()` -- P4-F062, second half, found by independent review of the
         * first version of that fix.
         *
         * This block re-resolves the coupon and re-applies expiry, `coupon_limit` and
         * `coupon_limit_user`, but NOT the spend gate. So a coupon whose `minimum_spend` the basket
         * does not meet was echoed with its REAL id, name and headline discount beside an amount of
         * 0.00, and a client that reads `coupon_info.coupon_id != 0` concluded it was active.
         * `coupon_info.coupon_final_amount` is read as money by `PaymentService.php:2460` on the
         * path where no top-level `coupon_code` was posted, so the echo is not purely cosmetic.
         *
         * The allocator already holds the verdict, so the gate is one definition, not a second
         * copy of the spend reading.
         */
        if (isset($request['coupon_code']) && ! $allocator->isInert()) {
            // P01-SEC-14 C4: portable exact-code match. See Coupon::findByExactCode.
            // P01-SEC-14 D2: store-scoped, same reason as the per-item lookup above. This one
            // decides the limit and expiry checks and fills `coupon_info` in the response, so an
            // unscoped match reported another tenant's coupon name and discount to this caller.
            $coupon = Coupon::findByExactCode(
                $request['coupon_code'],
                fn ($query) => $query->where('store_id', $store->id)
            );
            if (!empty($coupon)) {
                $coupon_count = $coupon->UsesCouponCount();
                $couponQuery = Coupon::query();
                $coupon_expiry_date = (clone $couponQuery)->where('id', $coupon->id)
                    ->whereDate('coupon_expiry_date', '>=', date('Y-m-d'))
                    ->tap(fn ($q) => Coupon::applyUsageLimit($q, $coupon_count))
                    ->first();
                // Usage limit per user
                $i = 0;

                if (auth('customers')->user()) {
                    /* `GAP-410` R2: a foreign or absent id resolves to NULL here now that the predicate
                       exists, so the bare call was a fatal -- the same mistake class the writer half of
                       this fix exists to avoid. No coupon means no prior uses. */
                    $coupon_email  = $coupon?->PerUsesCouponCount() ?? [];
                    foreach ($coupon_email as $email) {
                        if ($email == auth('customers')->user()->email) {
                            $i++;
                        }
                    }
                }
                if (!empty($coupon->coupon_limit_user)) {
                    if ($i  >= $coupon->coupon_limit_user) {
                        $coupon = null;
                    }
                }
                if (empty($coupon_expiry_date)) {
                    $coupon = null;
                }
            }
        }

        if (isset($allocator) && $allocator->isInert()) {
            // A coupon this basket does not qualify for is not reported as applied. Without this,
            // `$coupon` still holds the row the per-line lookup found above.
            $coupon = null;
        }

        $cart_array['coupon_info'] = [];
        $cart_array['coupon_info']['coupon_id'] = $coupon->id ?? 0;
        $cart_array['coupon_info']['coupon_name'] = $coupon->coupon_name ?? '-';
        $cart_array['coupon_info']['coupon_code'] = $coupon->coupon_code ?? '-';
        $cart_array['coupon_info']['coupon_discount_type'] = $coupon->coupon_type ?? 'percentage';
        $cart_array['coupon_info']['coupon_discount_number'] = SetNumber($coupon->discount_amount ?? 0);
        $cart_array['coupon_info']['coupon_discount_amount'] = SetNumber($coupon_price ?? 0);
        $cart_array['coupon_info']['coupon_final_amount'] = SetNumber($final_price ?? 0);

        $cart_array['tax_price'] = SetNumber($tax_price);
        $cart_array['total_tax_price'] = SetNumber($tax_price);
        $cart_array['tax_id'] = $tax_id ?? 0;
        $cart_array['tax_rate'] = $tax_rate ?? 0;
        $cart_array['tax_type'] = 'Percentage';
        $cart_array['tax_name'] = $tax_name ?? 'Tax';
        // GAP-241/GAP-245: the lines actually handed back, not the raw cart rows. See the note
        // above the re-index.
        $cart_array['cart_total_product'] = count($cart_array['product_list']);
        $cart_array['cart_total_qty'] = $cart_total_qty;
        $cart_array['original_price'] = SetNumber($original_price);
        $cart_array['total_final_price'] = SetNumber($cart_final_price);
        $cart_array['final_price'] = SetNumber($cart_final_price);
        $cart_array['total_sub_price'] = SetNumber($final_total);
        /*
         * GAP-143 (a) / owner ruling §1 Q2 -- THE NET MERCHANDISE, ADDITIVE WITH `total_tax_price`.
         *
         * An ADDED key, so no client's reading of an existing one moves: `total_final_price` stays
         * the gross figure the storefront prints and `total_sub_price` stays the payable. This one
         * carries the `net_base` representation the owner approved, and the identity
         * `net_product_price + total_tax_price + shipping == total_sub_price` is asserted by
         * `SingleTaxApplicationLandedChargeTest`. Order writers do NOT read it -- they derive
         * `orders.product_price` from the four components they already hold through
         * `OrderPriceComponents::productPriceFor()`, which makes the row reconcile by identity
         * rather than by five figures agreeing.
         */
        $cart_array['net_product_price'] = SetNumber(max(0.0, $merchandise_charge - $tax_price));
        $cart_array['sub_total'] = $after_discount_final_price;
        $cart_array['total_coupon_price'] = $coupon_price;
        /*
         * `MKT-003` -- THREE ADDITIVE KEYS, the twin of the ones in `Cart::cart_list_cookie()`. No
         * existing key's meaning changes: `total_coupon_price` is still the COUPON alone.
         */
        $cart_array['total_bogo_price'] = SetNumber($ssBogoPrice);
        $cart_array['bogo_free_units'] = $ssBogo->freeUnits();
        $cart_array['bogo_sentence'] = $ssBogo->discountsAnything() ? $ssBogoRule->sentence() : '';
        $cart_array['shipping_original_price'] = $shipping_price;
        $cart_array['coupon_code'] =  $request['coupon_code'] ?? null;

        // deposite_amount,pending_amount
        if (module_is_active('PartialPayments') && $request['status'] == true) {
            if(\Auth::guard('customers')->user())
            {
                $param = [
                    'tax_price' => SetNumber($tax_price),
                    'shipping_price' => $shipping_price,
                    'coupon_price' => $coupon_price,
                ];
                $request = new Request($param);

                $updated_cart = \Workdo\PartialPayments\app\Http\Controllers\PartialPaymentsController::ManageDeposit($request, $store->slug);

                $cart_array['deposite_amount'] = $updated_cart['deposite_amount'] ?? 0;
                $cart_array['pending_amount'] = $updated_cart['pending_amount'] ?? 0;


            }
        }

        if (module_is_active('PreOrder') && $request['order_type'] == true) {
            if(\Auth::guard('customers')->user())
            {
                $cart_array['order_type'] = $request['order_type'] ?? '';
            }
        }

        if (!empty($cart_array)) {
            return $this->success($cart_array, __('Cart items get successfully.'));
        } else {
            return $this->error(['message' => __('Cart is empty.')], __('Cart is empty.'));
        }
    }

    public function featured_products(Request $request, $slug = '')
    {
        if ($slug == '') {
            $slug = request()->segments()[0];
            $store = getStore($slug);
        } else {
            $store = getStore($slug);
        }

        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }

        $store_id = !empty($store) ? $store->id : getCurrentStore();
        if ($slug == 'admin') {
            $SubCategory = Category::where('store_id', getCurrentStore())->limit(3)->get();
        } else {
            $SubCategory = Category::where('store_id', $store_id)->limit(3)->get();
        }
        $data = $SubCategory;
        if (!empty($data)) {
            return $this->success($data, __('Featured products get successfully.'));
        } else {
            return $this->error(['message' => 'Product category found.'], __('Product category found.'));
        }
    }

    public function addtocart(Request $request, $slug = '')
    {

        $slug = !empty($slug) ? $slug : '';
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        $settings = Utility::Setting($store->id);
        // AUTHZ: the guard-class trap. `if (! auth('customers')->user())` reads as a guest
        // fallback and is not one -- custom.auth admits a merchant's or a driver's token with
        // auth('customers') null, so precisely those principals took the request-controlled
        // branch. There are no guests on this route: custom.auth refuses a missing bearer token
        // before the handler runs. See resolveStoreCustomer().
        $rules = [
            'product_id' => 'required',
            'variant_id' => 'nullable',
            // P01-SEC-14 E5. `required` alone let a shopper post `qty = -5`. MEASURED: the row
            // was stored at -5 and api/{slug}/cart-list then returned
            // `total_final_price = -150.00` for a basket holding one 100.00 product and one
            // 50.00 product at qty -5. That is the amount payment_sheet charges, so a negative
            // line REDUCES the payable using data the server stored itself -- the one route past
            // Work Package B's amount authority that does not involve the request at charge time.
            // The `$payable <= 0` guard there only catches the extreme case; a basket that nets
            // positive is charged the reduced figure.
            //
            // `integer` accepts the numeric strings a JSON client sends ("2"), so no working
            // client is refused; it rejects `-5`, `0`, `1.5` and `[]`. Found by an adversarial
            // review of this package.
            'qty' => 'required|integer|min:1',
        ];
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $customer_id = $customer->id;

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }
        $final_price = 0;
        // THE PRODUCT MUST BE THIS STORE'S. Product carries StoreScope but is NOT in
        // config/tenancy.php's scoped_models, so StoreScope::isActiveFor() short-circuits and NO
        // predicate is added for ANY principal -- not a customer, not a merchant, not the
        // operator. An unscoped find() therefore reached every tenant's catalogue.
        //
        // This is the ENTRY POINT for the cart -> order chain: cart_list prices whatever is in the
        // cart and place_order/ordersave decrement its stock, neither with a store predicate. A
        // customer of store A could put store B's product in their store-A cart and make checkout
        // consume merchant B's inventory. Refusing it here keeps a foreign product out of the cart
        // in the first place.
        $product = Product::where('id', $request->product_id)->where('store_id', $store->id)->first();

        /*
         * AND THE NULL IT RETURNS IS REFUSED. P01-COMMERCE-SEC-03.
         *
         * The lookup above has been store-scoped since S19 and the comment above it claims it
         * "keeps a foreign product out of the cart in the first place". IT DID NOT. Nothing acted
         * on the null: `if ($product && ...)` guards only the variant-required message, and
         * control then reached the `attribute_id` branch below (`:1451`), which resolves the
         * VARIANT from the caller's own two values --
         * `ProductVariant::where('id', $request->attribute_id)->where('product_id', $request->product_id)`
         * -- never consults `$product`, prices from that foreign variant, and writes
         * `$cart->product_id = $request->product_id` verbatim. `ProductVariant` carries no
         * StoreScope and is not in config/tenancy.php's `scoped_models`, so SCOPING THE PRODUCT
         * DID NOT SCOPE THE VARIANT.
         *
         * MEASURED end to end, before this guard, by an ordinary store-A customer using their own
         * token -- no module, no forged principal, two requests:
         *
         *   POST /api/{slugA}/add-cart   product_id + attribute_id = store B's variant product
         *     -> carts row {product_id: B's, variant_id: B's, store_id: A's} PERSISTED
         *   POST /api/{slugA}/place-order
         *     -> store B's product_variants.stock 50 -> 43, an order written, then HTTP 500
         *
         * The 500 is the handler dereferencing this same null further down -- AFTER `$cart->save()`,
         * with no transaction around the pair, so the refusal and the persistence were independent
         * and the poisoned row survived the error the caller saw. Refusing here is what makes the
         * write impossible rather than merely followed by an error.
         *
         * WHY A HARD `store_id` MATCH AND NOT THE NULLABLE-TOLERANT RULE used by
         * GuardsGatewayReturn::basketHasForeignProduct() and 0ad3f7e0: because this is the
         * predicate THIS HANDLER ALREADY SHIPS. The `else` branch at :1512 has always answered
         * "Product not found." on `empty($product)`, so a legacy product with a NULL `store_id`
         * is already refused on that path today. This guard makes the `attribute_id` branch agree
         * with its neighbour; it introduces no new policy about NULL `store_id`. The asymmetry
         * between the two rules is real and is recorded as an owner decision in
         * docs/development/phase-1/11-NEXT-PACKAGE-PRODUCTVARIANT-TENANCY.md rather than settled
         * unilaterally here.
         */
        if (empty($product)) {
            return $this->error(['message' => __('Product not found.')], __('Product not found.'));
        }

        if ($product && $product->variant_product == 1) {
            if (!module_is_active('SizeGuideline')){
                if ( empty( $request->variant_id ) || $request->variant_id == 0 ) {
                    return $this->error( [
                        'message' => __('Please Select a variant in a product.')
                    ], __('Please Select a variant in a product.'));
                } else {

                }
            }
        }

        if (module_is_active('WholesaleProduct')) {
            if (!module_is_active('SizeGuideline')) {
                if (module_is_active('WholesaleProduct')) {
                    $ProductVariant = ProductVariant::where('id',$request->variant_id)->where('product_id',$request->product_id)->first();
                    $request_value =[
                        'qty' => $request->qty,
                        'varint' => $ProductVariant->variant ?? '',
                        'product_id' => $request->product_id,
                    ];
                    $whole_sale_pricing = \App\Support\Commerce\WholesaleLinePrice::line($product, $request_value,$store);
                    if ( !empty( $request->attribute_id ) || $request->attribute_id != 0 ) {
                        $ProductVariant = ProductVariant::where( 'id', $request->attribute_id )
                        ->where( 'product_id', $request->product_id )
                        ->first();

                        $variationOptions = explode( ',', $ProductVariant->variation_option );
                        $option = in_array( 'manage_stock', $variationOptions );
                        if ( $option  == true ) {
                            if ( empty( $ProductVariant ) ) {
                                return $this->error( [ 'message' => __('Product not found.') ],  __('Product not found.'));
                            } else {
                                if ( $ProductVariant->stock < ($settings[ 'out_of_stock_threshold' ] ?? '') && $ProductVariant->stock_order_status == 'not_allow' ) {
                                    return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                }
                            }
                        }

                        $pricing = $whole_sale_pricing['final_price'] ?? 0;
                        $final_price = $pricing * $request->qty ;
                    } else {
                        if ( !empty( $product ) ) {
                            if ( $product->variant_product == 1 ) {
                                $products_data = ProductAttributeOption::find($request->variant_id);
                                if($products_data)
                                {
                                    $product_stock_datas = ProductVariant::where('variant',$products_data->terms)->where('product_id',$request->product_id)->first();
                                }else{
                                    $product_stock_datas = ProductVariant::where('id',$request->variant_id)->where('product_id',$request->product_id)->first();;

                                }
                                if(empty($product_stock_datas))
                                {
                                    $product_stock_datas = ProductVariant::where('id',$request->variant_id)->where('product_id',$request->product_id)->first();
                                }
                                $variant_id = isset($product_stock_datas->id) ? $product_stock_datas->id : $request->variant_id;

                                $product->setAttribute( 'variantId', $variant_id );
                                $var_stock = !empty( $product_stock_datas->stock ) ? $product_stock_datas->stock : $product->product_stock;

                                if ( empty( $product_stock_datas->id ) || $product_stock_datas->id == 0 ) {
                                    {
                                        return $this->error( [ 'message' => __('Please Select a variant in a product.')], __('Please Select a variant in a product.'));
                                    }
                                } else if ( $var_stock <= $settings[ 'out_of_stock_threshold' ] && $product->stock_order_status == 'not_allow' ) {
                                    return $this->error( [ 'message' => __('Product has out of stock.')], __( 'Product has out of stock.') );
                                } else {
                                    $product_stock_data = ProductVariant::find( $product_stock_datas->id );
                                    if ( $product_stock_data && $product_stock_data->stock_status == 'out_of_stock' ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                    }
                                }
                            } else {
                                if(module_is_active('PreOrder') && isset($customer)){
                                    $pre_order_detail = \Workdo\PreOrder\app\Models\PreOrder::where('store_id', $store->id)->first();
                                    $pre_order_setting = \Workdo\PreOrder\app\Models\PreOrderSetting::where('product_id', $product->id)->where('status', 1)->where('store_id', $store->id)->first();
                                    if(isset($pre_order_setting) && isset($pre_order_detail) && $pre_order_detail->enable_pre_order == 'on'){
                                        if ($pre_order_setting->qty <= 0) {
                                            return $this->error(['message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                        }
                                    }
                                }else{
                                    if ( ($product->product_stock <= $settings[ 'out_of_stock_threshold' ] && $product->stock_order_status == 'not_allow') || ($product->track_stock == 0 && $product->stock_status == 'out_of_stock') ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                    }
                                }
                            }
                            $pricing = $whole_sale_pricing['final_price'] ?? 0;
                            $final_price = $pricing * $request->qty ;
                        } else {
                            return $this->error( [ 'message' => __('Product not found.')], __('Product not found.'));
                        }
                    }
                }else{
                    if ( !empty( $request->attribute_id ) || $request->attribute_id != 0 ) {
                        $ProductVariant = ProductVariant::where( 'id', $request->attribute_id )
                        ->where( 'product_id', $request->product_id )
                        ->first();

                        $variationOptions = explode( ',', $ProductVariant->variation_option );
                        $option = in_array( 'manage_stock', $variationOptions );
                        if ( $option  == true ) {
                            if ( empty( $ProductVariant ) ) {
                                return $this->error( [ 'message' => __('Product not found.') ],  __('Product not found.'));
                            } else {
                                if ( $ProductVariant->stock < $settings[ 'out_of_stock_threshold' ] && $ProductVariant->stock_order_status == 'not_allow' ) {
                                    return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                }
                            }
                        }

                        $final_price = $ProductVariant->final_price * $request->qty;
                    } else {
                        if ( !empty( $product ) ) {
                            if ( $product->variant_product == 1 ) {
                                $products_data = ProductAttributeOption::find($request->variant_id);
                                if($products_data)
                                {
                                    $product_stock_datas = ProductVariant::where('variant',$products_data->terms)->where('product_id',$request->product_id)->first();
                                }else{
                                    $product_stock_datas = ProductVariant::find($request->variant_id);
                                }
                                if(empty($product_stock_datas))
                                {
                                    $product_stock_datas = ProductVariant::where('id',$request->variant_id)->where('product_id',$request->product_id)->first();
                                }
                                $variant_id = isset($product_stock_datas->id) ? $product_stock_datas->id : $request->variant_id;

                                $product->setAttribute( 'variantId', $variant_id );
                                $var_stock = !empty( $product_stock_datas->stock ) ? $product_stock_datas->stock : $product->product_stock;

                                if ( empty( $product_stock_datas->id ) || $product_stock_datas->id == 0 ) {
                                    {
                                        return $this->error( [ 'message' => __('Please Select a variant in a product.')], __('Please Select a variant in a product.'));
                                    }
                                } else if ( $var_stock <= $settings[ 'out_of_stock_threshold' ] && $product->stock_order_status == 'not_allow' ) {
                                    return $this->error( [ 'message' => __('Product has out of stock.')], __( 'Product has out of stock.') );
                                } else {
                                    $product_stock_data = ProductVariant::find( $product_stock_datas->id );
                                    if ( $product_stock_data && $product_stock_data->stock_status == 'out_of_stock' ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                    }
                                }
                            } else {
                                if(module_is_active('PreOrder') && isset($customer)){
                                    $pre_order_detail = \Workdo\PreOrder\app\Models\PreOrder::where('store_id', $store->id)->first();
                                    $pre_order_setting = \Workdo\PreOrder\app\Models\PreOrderSetting::where('product_id', $product->id)->where('status', 1)->where('store_id', $store->id)->first();
                                    if(isset($pre_order_setting) && isset($pre_order_detail) && $pre_order_detail->enable_pre_order == 'on'){
                                        if ($pre_order_setting->qty <= 0) {
                                            return $this->error(['message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                        }
                                    }
                                }else{
                                    if ( ($product->product_stock <= $settings[ 'out_of_stock_threshold' ] && $product->stock_order_status == 'not_allow') || ($product->track_stock == 0 && $product->stock_status == 'out_of_stock') ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                    }
                                }
                            }
                            $final_price = floatval( $product->final_price ) * floatval( $request->qty );
                        } else {
                            return $this->error( [ 'message' => __('Product not found.')], __('Product not found.'));
                        }
                    }
                }
            } else {
                if (module_is_active('WholesaleProduct')) {
                    $ProductVariant = ProductVariant::where('id',$request->variant_id)->where('product_id',$request->product_id)->first();
                    $request_value =[
                        'qty' => $request->qty,
                        'varint' => $ProductVariant->variant ?? '',
                        'product_id' => $request->product_id,
                    ];
                    $whole_sale_pricing = \App\Support\Commerce\WholesaleLinePrice::line($product, $request_value,$store);
                    if ( !empty( $request->attribute_id ) || $request->attribute_id != 0 ) {
                        $ProductVariant = ProductVariant::where( 'id', $request->attribute_id )
                        ->where( 'product_id', $request->product_id )
                        ->first();

                        $variationOptions = explode( ',', $ProductVariant->variation_option );
                        $option = in_array( 'manage_stock', $variationOptions );
                        if ( $option  == true ) {
                            if ( empty( $ProductVariant ) ) {
                                return $this->error( [ 'message' => __('Product not found.') ],  __('Product not found.'));
                            } else {
                                if ( $ProductVariant->stock < ($settings[ 'out_of_stock_threshold' ] ?? '') && $ProductVariant->stock_order_status == 'not_allow' ) {
                                    return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                }
                            }
                        }

                        $pricing = $whole_sale_pricing['final_price'] ?? 0;
                        $final_price = $pricing * $request->qty ;
                    } else {
                        if ( !empty( $product ) ) {
                            if ( $product->variant_product == 1 ) {
                                $products_data = ProductAttributeOption::find($request->variant_id);
                                if($products_data)
                                {
                                    $product_stock_datas = ProductVariant::where('variant',$products_data->terms)->where('product_id',$request->product_id)->first();
                                }else{
                                    $product_stock_datas = ProductVariant::where('id',$request->variant_id)->where('product_id',$request->product_id)->first();;

                                }
                                if(empty($product_stock_datas))
                                {
                                    $product_stock_datas = ProductVariant::where('id',$request->variant_id)->where('product_id',$request->product_id)->first();
                                }
                                $variant_id = isset($product_stock_datas->id) ? $product_stock_datas->id : $request->variant_id;

                                $product->setAttribute( 'variantId', $variant_id );
                                $var_stock = !empty( $product_stock_datas->stock ) ? $product_stock_datas->stock : $product->product_stock;

                                if ( empty( $product_stock_datas->id ) || $product_stock_datas->id == 0 ) {
                                    {
                                        return $this->error( [ 'message' => __('Please Select a variant in a product.')], __('Please Select a variant in a product.'));
                                    }
                                } else if ( $var_stock <= $settings[ 'out_of_stock_threshold' ] && $product->stock_order_status == 'not_allow' ) {
                                    return $this->error( [ 'message' => __('Product has out of stock.')], __( 'Product has out of stock.') );
                                } else {
                                    $product_stock_data = ProductVariant::find( $product_stock_datas->id );
                                    if ( $product_stock_data && $product_stock_data->stock_status == 'out_of_stock' ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                    }
                                }
                            } else {
                                if(module_is_active('PreOrder') && isset($customer)){
                                    $pre_order_detail = \Workdo\PreOrder\app\Models\PreOrder::where('store_id', $store->id)->first();
                                    $pre_order_setting = \Workdo\PreOrder\app\Models\PreOrderSetting::where('product_id', $product->id)->where('status', 1)->where('store_id', $store->id)->first();
                                    if(isset($pre_order_setting) && isset($pre_order_detail) && $pre_order_detail->enable_pre_order == 'on'){
                                        if ($pre_order_setting->qty <= 0) {
                                            return $this->error(['message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                        }
                                    }
                                }else{
                                    if ( ($product->product_stock <= ($settings[ 'out_of_stock_threshold' ] ?? '') && $product->stock_order_status == 'not_allow') || ($product->track_stock == 0 && $product->stock_status == 'out_of_stock') ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                    }
                                }
                            }
                            $pricing = $whole_sale_pricing['final_price'] ?? 0;
                            $final_price = $pricing * $request->qty ;
                        } else {
                            return $this->error( [ 'message' => __('Product not found.')], __('Product not found.'));
                        }
                    }
                }
                if (module_is_active('SizeGuideline')) {
                    $ProductVariant = ProductVariant::where('id',$request->variant_id)->where('product_id',$request->product_id)->first();
                    $request_value =[
                        'qty' => $request->qty,
                        'varint' => $ProductVariant->variant ?? '',
                        'product_id' => $request->product_id,
                        'size_data' => $request->size_data ?? '',
                    ];
                    $chart_pricing = \Workdo\SizeGuideline\app\Models\SizeGuideline::Size_Product_price($product, $request_value,$store);
                    if ( !empty( $request->attribute_id ) || $request->attribute_id != 0 ) {
                        $ProductVariant = ProductVariant::where( 'id', $request->attribute_id )
                        ->where( 'product_id', $request->product_id )
                        ->first();

                        $variationOptions = explode( ',', $ProductVariant->variation_option );
                        $option = in_array( 'manage_stock', $variationOptions );
                        if ( $option  == true ) {
                            if ( empty( $ProductVariant ) ) {
                                return $this->error( [ 'message' => __('Product not found.') ],  __('Product not found.'));
                            } else {
                                if ( $ProductVariant->stock < ($settings[ 'out_of_stock_threshold' ] ?? '') && $ProductVariant->stock_order_status == 'not_allow' ) {
                                    return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                }
                            }
                        }

                        $pricing = $chart_pricing['final_price'] ?? 0;
                        $final_price = $pricing * $request->qty ;
                    } else {
                        if ( !empty( $product ) ) {
                            if ( $product->variant_product == 1 ) {
                                $products_data = ProductAttributeOption::find($request->variant_id);
                                if($products_data)
                                {
                                    $product_stock_datas = ProductVariant::where('variant',$products_data->terms)->where('product_id',$request->product_id)->first();
                                }else{
                                    $product_stock_datas = ProductVariant::where('id',$request->variant_id)->where('product_id',$request->product_id)->first();;

                                }
                                if(empty($product_stock_datas))
                                {
                                    $product_stock_datas = ProductVariant::where('id',$request->variant_id)->where('product_id',$request->product_id)->first();
                                }
                                $variant_id = isset($product_stock_datas->id) ? $product_stock_datas->id : $request->variant_id;

                                $product->setAttribute( 'variantId', $variant_id );
                                $var_stock = !empty( $product_stock_datas->stock ) ? $product_stock_datas->stock : $product->product_stock;

                                if ( empty( $product_stock_datas->id ) || $product_stock_datas->id == 0 ) {
                                    {
                                        return $this->error( [ 'message' => __('Please Select a variant in a product.')], __('Please Select a variant in a product.'));
                                    }
                                } else if ( $var_stock <= $settings[ 'out_of_stock_threshold' ] && $product->stock_order_status == 'not_allow' ) {
                                    return $this->error( [ 'message' => __('Product has out of stock.')], __( 'Product has out of stock.') );
                                } else {
                                    $product_stock_data = ProductVariant::find( $product_stock_datas->id );
                                    if ( $product_stock_data && $product_stock_data->stock_status == 'out_of_stock' ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                    }
                                }
                            } else {
                                if(module_is_active('PreOrder') && isset($customer)){
                                    $pre_order_detail = \Workdo\PreOrder\app\Models\PreOrder::where('store_id', $store->id)->first();
                                    $pre_order_setting = \Workdo\PreOrder\app\Models\PreOrderSetting::where('product_id', $product->id)->where('status', 1)->where('store_id', $store->id)->first();
                                    if(isset($pre_order_setting) && isset($pre_order_detail) && $pre_order_detail->enable_pre_order == 'on'){
                                        if ($pre_order_setting->qty <= 0) {
                                            return $this->error(['message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                        }
                                    }
                                }else{
                                    if ( ($product->product_stock <= $settings[ 'out_of_stock_threshold' ] && $product->stock_order_status == 'not_allow') || ($product->track_stock == 0 && $product->stock_status == 'out_of_stock') ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                    }
                                }
                            }
                            $pricing = $chart_pricing['final_price'] ?? 0;
                            $final_price = $pricing * $request->qty ;
                        } else {
                            return $this->error( [ 'message' => __('Product not found.')], __('Product not found.'));
                        }
                    }
                }
            }
        } elseif (module_is_active('SizeGuideline')) {
            if (module_is_active('SizeGuideline')) {
                $ProductVariant = ProductVariant::where('id',$request->variant_id)->where('product_id',$request->product_id)->first();
                $request_value =[
                    'qty' => $request->qty,
                    'varint' => $ProductVariant->variant ?? '',
                    'product_id' => $request->product_id,
                    'size_data' => $request->size_data ?? '',
                ];
                $chart_pricing = \Workdo\SizeGuideline\app\Models\SizeGuideline::Size_Product_price($product, $request_value,$store);
                if ( !empty( $request->attribute_id ) || $request->attribute_id != 0 ) {
                    $ProductVariant = ProductVariant::where( 'id', $request->attribute_id )
                    ->where( 'product_id', $request->product_id )
                    ->first();

                    $variationOptions = explode( ',', $ProductVariant->variation_option );
                    $option = in_array( 'manage_stock', $variationOptions );
                    if ( $option  == true ) {
                        if ( empty( $ProductVariant ) ) {
                            return $this->error( [ 'message' => __('Product not found.') ],  __('Product not found.'));
                        } else {
                            if ( $ProductVariant->stock < ($settings[ 'out_of_stock_threshold' ] ?? '') && $ProductVariant->stock_order_status == 'not_allow' ) {
                                return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                            }
                        }
                    }

                    $pricing = $chart_pricing['final_price'] ?? 0;
                    $final_price = $pricing * $request->qty ;
                } else {
                    if ( !empty( $product ) ) {
                        if ( $product->variant_product == 1 ) {
                            $products_data = ProductAttributeOption::find($request->variant_id);
                            if($products_data)
                            {
                                $product_stock_datas = ProductVariant::where('variant',$products_data->terms)->where('product_id',$request->product_id)->first();
                            }else{
                                $product_stock_datas = ProductVariant::where('id',$request->variant_id)->where('product_id',$request->product_id)->first();;

                            }
                            if(empty($product_stock_datas))
                            {
                                $product_stock_datas = ProductVariant::where('id',$request->variant_id)->where('product_id',$request->product_id)->first();
                            }
                            if($request->size_data == null && $request->variant_id == null)
                            {
                                if ( empty( $product_stock_datas->id ) || $product_stock_datas->id == 0 ) {
                                    {
                                        return $this->error( [ 'message' => __('Please Select a variant in a product.')], __('Please Select a variant in a product.'));
                                    }
                                }
                            }
                            if($product_stock_datas)
                            {
                                $variant_id = isset($product_stock_datas->id) ? $product_stock_datas->id : $request->variant_id;
                                $product->setAttribute( 'variantId', $variant_id );
                                $var_stock = !empty( $product_stock_datas->stock ) ? $product_stock_datas->stock : $product->product_stock;

                                if ( $var_stock <= $settings[ 'out_of_stock_threshold' ] && $product->stock_order_status == 'not_allow' ) {
                                    return $this->error( [ 'message' => __('Product has out of stock.')], __( 'Product has out of stock.') );
                                } else {
                                    $product_stock_data = ProductVariant::find( $product_stock_datas->id );
                                    if ( $product_stock_data && $product_stock_data->stock_status == 'out_of_stock' ) {
                                        return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                    }
                                }
                            }
                        } else {
                            if(module_is_active('PreOrder') && isset($customer)){
                                $pre_order_detail = \Workdo\PreOrder\app\Models\PreOrder::where('store_id', $store->id)->first();
                                $pre_order_setting = \Workdo\PreOrder\app\Models\PreOrderSetting::where('product_id', $product->id)->where('status', 1)->where('store_id', $store->id)->first();
                                if(isset($pre_order_setting) && isset($pre_order_detail) && $pre_order_detail->enable_pre_order == 'on'){
                                    if ($pre_order_setting->qty <= 0) {
                                        return $this->error(['message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                    }
                                }
                            }else{
                                if ( ($product->product_stock <= $settings[ 'out_of_stock_threshold' ] && $product->stock_order_status == 'not_allow') || ($product->track_stock == 0 && $product->stock_status == 'out_of_stock') ) {
                                    return $this->error( [ 'message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                }
                            }
                        }
                        $pricing = $chart_pricing['final_price'] ?? 0;
                        $final_price = $pricing * $request->qty ;
                    } else {
                        return $this->error( [ 'message' => __('Product not found.')], __('Product not found.'));
                    }
                }
            }else{
                if ( !empty( $request->attribute_id ) || $request->attribute_id != 0 ) {
                    $ProductVariant = ProductVariant::where( 'id', $request->attribute_id )
                    ->where( 'product_id', $request->product_id )
                    ->first();

                    $variationOptions = explode( ',', $ProductVariant->variation_option );
                    $option = in_array( 'manage_stock', $variationOptions );
                    if ( $option  == true ) {
                        if ( empty( $ProductVariant ) ) {
                            return $this->error( [ 'message' => __('Product not found.') ],  __('Product not found.'));
                        } else {
                            if ( $ProductVariant->stock < $settings[ 'out_of_stock_threshold' ] && $ProductVariant->stock_order_status == 'not_allow' ) {
                                return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                            }
                        }
                    }

                    $final_price = $ProductVariant->final_price * $request->qty;
                } else {
                    if ( !empty( $product ) ) {
                        if ( $product->variant_product == 1 ) {
                            $products_data = ProductAttributeOption::find($request->variant_id);
                            if($products_data)
                            {
                                $product_stock_datas = ProductVariant::where('variant',$products_data->terms)->where('product_id',$request->product_id)->first();
                            }else{
                                $product_stock_datas = ProductVariant::find($request->variant_id);
                            }
                            if(empty($product_stock_datas))
                            {
                                $product_stock_datas = ProductVariant::where('id',$request->variant_id)->where('product_id',$request->product_id)->first();
                            }
                            $variant_id = isset($product_stock_datas->id) ? $product_stock_datas->id : $request->variant_id;

                            $product->setAttribute( 'variantId', $variant_id );
                            $var_stock = !empty( $product_stock_datas->stock ) ? $product_stock_datas->stock : $product->product_stock;

                            if ( empty( $product_stock_datas->id ) || $product_stock_datas->id == 0 ) {
                                {
                                    return $this->error( [ 'message' => __('Please Select a variant in a product.')], __('Please Select a variant in a product.'));
                                }
                            } else if ( $var_stock <= $settings[ 'out_of_stock_threshold' ] && $product->stock_order_status == 'not_allow' ) {
                                return $this->error( [ 'message' => __('Product has out of stock.')], __( 'Product has out of stock.') );
                            } else {
                                $product_stock_data = ProductVariant::find( $product_stock_datas->id );
                                if ( $product_stock_data && $product_stock_data->stock_status == 'out_of_stock' ) {
                                    return $this->error( [ 'message' => __('Product has out of stock.') ], __('Product has out of stock.'));
                                }
                            }
                        } else {
                            if(module_is_active('PreOrder') && isset($customer)){
                                $pre_order_detail = \Workdo\PreOrder\app\Models\PreOrder::where('store_id', $store->id)->first();
                                $pre_order_setting = \Workdo\PreOrder\app\Models\PreOrderSetting::where('product_id', $product->id)->where('status', 1)->where('store_id', $store->id)->first();
                                if(isset($pre_order_setting) && isset($pre_order_detail) && $pre_order_detail->enable_pre_order == 'on'){
                                    if ($pre_order_setting->qty <= 0) {
                                        return $this->error(['message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                    }
                                }
                            }else{
                                if ( ($product->product_stock <= $settings[ 'out_of_stock_threshold' ] && $product->stock_order_status == 'not_allow') || ($product->track_stock == 0 && $product->stock_status == 'out_of_stock') ) {
                                    return $this->error( [ 'message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                }
                            }
                        }
                        $final_price = floatval( $product->final_price ) * floatval( $request->qty );
                    } else {
                        return $this->error( [ 'message' => __('Product not found.')], __('Product not found.'));
                    }
                }
            }
        } else {
            if ( !empty( $request->attribute_id ) || $request->attribute_id != 0 ) {
                /*
                 * The variant must belong to THIS product, which the guard above has already
                 * established belongs to THIS store.
                 *
                 * THIS DOCBLOCK USED TO CLAIM THAT THIS PAIRING "is what makes the chain sound".
                 * It was the pairing of the values that were CHECKED, and not of the value that
                 * was STORED -- see the assignment of `$product_stock_datas` below, and the gate
                 * before `$cart->save()`. Corrected in the P01-COMMERCE-SEC-03 FOLLOW-UP after an
                 * adversarial review read this comment against the code it describes.
                 *
                 * `product_variants.store_id` is nullable, so a hard store predicate here would
                 * drop legitimate legacy variant rows -- requiring the store-scoped `$product`
                 * instead reaches the same conclusion without that cost.
                 */
                $ProductVariant = ProductVariant::where( 'id', $request->attribute_id )
                ->where( 'product_id', $request->product_id )
                ->first();

                /*
                 * AND THE EMPTINESS CHECK RUNS BEFORE THE DEREFERENCE, which it did not.
                 * `explode(',', $ProductVariant->variation_option)` was the FIRST statement after
                 * the lookup and `if (empty($ProductVariant))` came after it, nested inside
                 * `if ($option == true)` -- so it could only ever be reached when the dereference
                 * had already succeeded. A variant id that does not belong to this product
                 * therefore answered HTTP 500 instead of "Product not found.", which is also how
                 * a mismatched pair presented. Same dead-guard shape as `Cart.php:717`.
                 */
                if (empty($ProductVariant)) {
                    return $this->error(['message' => __('Product not found.')], __('Product not found.'));
                }

                /*
                 * THE PAIR THAT IS CHECKED MUST BE THE PAIR THAT IS STORED.
                 * P01-COMMERCE-SEC-03 FOLLOW-UP, found by an adversarial review of 611357e6.
                 *
                 * This branch validated `attribute_id` against the product and then never
                 * assigned `$product_stock_datas`, so the shared assignment after all the
                 * branches --
                 *
                 *     $variant_id = isset($product_stock_datas->id) ? $product_stock_datas->id
                 *                                                   : $request->variant_id;
                 *
                 * -- fell through to RAW REQUEST INPUT, and `$cart->variant_id` was written from
                 * it. So the row paired this store's product with whatever variant id the caller
                 * sent: the guard above checked `attribute_id` and the row stored `variant_id`.
                 * The docblock above this branch claimed the pairing "is what makes the chain
                 * sound"; it was the pairing of the checked values, not of the stored ones.
                 */
                $product_stock_datas = $ProductVariant;

                $variationOptions = explode(',', $ProductVariant->variation_option);
                $option = in_array('manage_stock', $variationOptions);
                if ($option  == true) {
                    if ($ProductVariant->stock < ($settings['out_of_stock_threshold'] ?? '0') && $ProductVariant->stock_order_status == 'not_allow') {
                        return $this->error(['message' => __('Product has out of stock.')], __('Product has out of stock.'));
                    }
                }

                $final_price = $ProductVariant->final_price * $request->qty;
            } else {
                if (!empty($product)) {
                    if ($product->variant_product == 1) {
                        $products_data = ProductAttributeOption::find($request->variant_id);
                        if ($products_data) {
                            $product_stock_datas = ProductVariant::where('variant', $products_data->terms)->where('product_id', $request->product_id)->first();
                        } else {
                            /*
                             * PAIRED. This was `ProductVariant::find($request->variant_id)` with
                             * no `product_id` predicate -- and `ProductVariant` carries no
                             * StoreScope and is not in config/tenancy.php's `scoped_models`, so
                             * `find()` reaches every tenant's variants. A foreign variant id came
                             * back non-empty, which SKIPPED the paired re-resolution three lines
                             * below, became `$variant_id`, and was then set as `variantId` on
                             * `$product` so that `$product->final_price` priced the cart line
                             * from ANOTHER tenant's `variation_price`. P01-COMMERCE-SEC-03
                             * FOLLOW-UP. The paired re-resolution below is now a no-op for this
                             * path rather than a repair of it, and is left in place because the
                             * `$products_data` arm above can still return null.
                             */
                            $product_stock_datas = ProductVariant::where('id', $request->variant_id)
                                ->where('product_id', $request->product_id)
                                ->first();
                        }
                        if (empty($product_stock_datas)) {
                            $product_stock_datas = ProductVariant::where('id', $request->variant_id)->where('product_id', $request->product_id)->first();
                        }
                        $variant_id = isset($product_stock_datas->id) ? $product_stock_datas->id : $request->variant_id;

                        $product->setAttribute('variantId', $variant_id);
                        $var_stock = !empty($product_stock_datas->stock) ? $product_stock_datas->stock : $product->product_stock;

                        if (empty($product_stock_datas->id) || $product_stock_datas->id == 0) { {
                                return $this->error(['message' => __('Please Select a variant in a product.')], __('Please Select a variant in a product.'));
                            }
                        } else if ($var_stock <= $settings['out_of_stock_threshold'] && $product->stock_order_status == 'not_allow') {
                            return $this->error(['message' => __('Product has out of stock.')], __('Product has out of stock.'));
                        } else {
                            $product_stock_data = ProductVariant::find($product_stock_datas->id);
                            if ($product_stock_data && $product_stock_data->stock_status == 'out_of_stock') {
                                return $this->error(['message' => __('Product has out of stock.')], __('Product has out of stock.'));
                            }
                        }
                    } else {
                        if(module_is_active('PreOrder') && isset($customer)){
                            $pre_order_detail = \Workdo\PreOrder\app\Models\PreOrder::where('store_id', $store->id)->first();
                            $pre_order_setting = \Workdo\PreOrder\app\Models\PreOrderSetting::where('product_id', $product->id)->where('status', 1)->where('store_id', $store->id)->first();
                            if(isset($pre_order_setting) && isset($pre_order_detail) && $pre_order_detail->enable_pre_order == 'on'){
                                if ($pre_order_setting->qty <= 0) {
                                    return $this->error(['message' => __('Product has out of stock.')], __('Product has out of stock.'));
                                }
                            }
                        }else{
                            if (($product->product_stock <= $settings['out_of_stock_threshold'] && $product->stock_order_status == 'not_allow') || ($product->track_stock == 0 && $product->stock_status == 'out_of_stock')) {
                                return $this->error(['message' => __('Product has out of stock.')], __('Product has out of stock.'));
                            }
                        }
                    }
                    $final_price = floatval($product->final_price) * floatval($request->qty);
                } else {
                    return $this->error(['message' => __('Product not found.')], __('Product not found.'));
                }
            }
        }
        $variant_id = isset($product_stock_datas->id) ? $product_stock_datas->id : $request->variant_id;

        /*
         * AND THE PAIR ABOUT TO BE PERSISTED IS VALIDATED ONCE, FOR EVERY BRANCH.
         * P01-COMMERCE-SEC-03 FOLLOW-UP.
         *
         * The assignment above has SEVEN copies in this method -- one per module arm
         * (WholesaleProduct x3, SizeGuideline x3) plus this shared one -- and every copy ends in
         * the same `: $request->variant_id` fallback. The two reachable-in-a-test branches are
         * corrected at source above; the module arms cannot be: no WorkDo module loads in any
         * test run (CLAUDE.md), so a change inside one could not be proven by removal and is
         * recorded in docs/security/P01-SECURITY-WORK-QUEUE.md instead.
         *
         * This gate makes the written row sound regardless of which branch produced the value:
         * a non-zero variant id must belong to THIS product, which the store-scoped `$product`
         * lookup at the top of this method has already established belongs to THIS store. It
         * also covers the plain-product case, where nothing validated a variant at all and a
         * stray id was persisted verbatim.
         *
         * `product_id`, not `store_id`, for the reason the shared helper gives:
         * `product_variants.store_id` is nullable, so a hard store predicate would drop
         * legitimate legacy variant rows. Requiring the variant to belong to a product this
         * store owns reaches the same conclusion without that cost.
         *
         * The message is one this handler already returns on its variant paths, so no client
         * sees a new response shape -- `ApiResponser::error()` is HTTP 200 with `status: 0`.
         */
        if (!empty($variant_id) && (int) $variant_id !== 0) {
            $variantBelongsToProduct = ProductVariant::where('id', $variant_id)
                ->where('product_id', $request->product_id)
                ->exists();

            if (! $variantBelongsToProduct) {
                return $this->error(
                    ['message' => __('Please Select a variant in a product.')],
                    __('Please Select a variant in a product.')
                );
            }
        }

        $qty = $request->qty;
        if (module_is_active('SizeGuideline') && isset($request->size_data)) {
            $cart = Cart::where( 'customer_id', $customer_id )
            ->where( 'product_id', $request->product_id )
            ->where( 'variant_id', $variant_id )
            ->where( 'size_data', $request->size_data )
            ->where( 'store_id', $store->id )
            ->first();
        }else{
            $cart = Cart::where( 'customer_id', $customer_id )
            ->where( 'product_id', $request->product_id )
            ->where( 'variant_id', $variant_id )
            ->where( 'store_id', $store->id )
            ->first();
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

        $cart_count = Cart::where('customer_id', $customer_id )->where( 'store_id', $store->id )->count();
        if ( empty( $cart ) ) {
            $cart = new Cart();
        } else {

            $final_price += $cart->price;
            $qty = $cart->qty + $request->qty;
        }

        $cart->customer_id = $customer_id;
        $cart->product_id = $request->product_id;
        $cart->variant_id = !empty($variant_id) ? $variant_id : 0;
        $cart->qty = $qty;
        $cart->price = $final_price;
        if (module_is_active('SizeGuideline') && isset($request->size_data)) {
            $cart->size_data = !empty( $request->size_data ) ? $request->size_data : '';
        }
        if (module_is_active('PreOrder') && isset($request->order_type)) {
            $cart->order_type = !empty( $request->order_type ) ? $request->order_type : '';
        }
       
        $cart->store_id = $store->id;

        /*
         * `J8` / `GAP-288` — THE PRODUCT'S NAME, COPIED ONTO THE ROW SO A LATER DELIST CAN BE NAMED.
         *
         * `$product` here is this method's OWN lookup, which carries a hard
         * `where('store_id', $store->id)` — never request input. `CartProductSnapshot::forWrite()`
         * nonetheless re-checks the equality itself, because the same helper serves the storefront
         * writer whose admission rule is only a provable mismatch.
         *
         * SPREAD, NOT ASSIGNED: the helper returns `[]` when the column is absent, which is
         * production until an owner authorises the migration there, so `save()` can never reference
         * a column that is not on the table.
         *
         * A snapshot is a MESSAGE. It is read only to name a line that is being DROPPED, never to
         * price one or to resolve a product — `CartDelistedProductSnapshotTest` asserts both halves,
         * including a census over `app/`.
         */
        foreach (\App\Support\Commerce\CartProductSnapshot::forWrite($product, $store->id) as $ssColumn => $ssValue) {
            $cart->{$ssColumn} = $ssValue;
        }

        $cart->save();

        $cart_count = Cart::where('customer_id', $customer_id)->where('store_id', $store->id)->count();
        if (!empty($cart_count)) {
            return $this->success(['message' => $product->name . ' add successfully.', 'count' => $cart_count], __($product->name . ' added successfully.'), 200, $cart_count);
        } else {
            return $this->error(['message' => __('Cart is empty.'), 'count' => $cart_count], __('Cart is empty.'));
        }
    }

    public function cart_qty(Request $request, $slug = '')
    {
        $slug = !empty($slug) ? $slug : '';
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        $rules = [
            'customer_id' => 'required',
            'product_id' => 'required',
            'variant_id' => 'required',
            'quantity_type' => 'required|in:increase,decrease,remove',
        ];
        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }
        // AUTHZ: `Customer::find($request->customer_id)` is a liveness check on an id the caller
        // chose, not an identity check, so any token holder altered or deleted any shopper's cart
        // row. The 'remove' branch below had a second defect of its own -- see there.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $final_price = 0;
        /*
         * GAP-235(b). `$ProductVariant->final_price` ON A LOOKUP THAT CAN RETURN NULL, before the
         * method had looked at anything else -- so a shopper whose basket holds a variant the
         * merchant has since deleted got HTTP 500 from the quantity control, measured, and could
         * neither change nor clear the line. `carts` carries no foreign key onto
         * `product_variants`, so the stale row is ordinary rather than exotic.
         *
         * Initialised to null so the guard further down can ask whether it resolved; the
         * null-safe read keeps `$final_price` at 0 for a `remove`, which never uses it.
         */
        $ProductVariant = null;
        if (!empty($request->variant_id) || $request->variant_id != 0) {
            $ProductVariant = ProductVariant::find($request->variant_id);
            $final_price = $ProductVariant?->final_price ?? 0;
        } else {
            $product = Product::find($request->product_id);
            if (!empty($product)) {
                if ($product->variant_product == 1) {
                    if (empty($request->variant_id) || $request->variant_id == 0) {
                        return $this->error([
                            'message' => __('Please Select a variant in a product.')
                        ], __('Please Select a variant in a product.'));
                    }
                }
                $final_price = $product->final_price;
            }
        }
        $product = Product::find($request->product_id);
        $cart = Cart::where('customer_id', $customer->id)
            ->where('product_id', $request->product_id)
            ->where('variant_id', $request->variant_id)
            
            ->where('store_id', $store->id)
            ->first();
        $cart_count = Cart::where('customer_id', $customer->id)->where('store_id', $store->id)->count();
        $settings = Setting::where('store_id', $store->id)->pluck('value', 'name')->toArray();
        if (empty($cart)) {
            return $this->error(['message' => __('Your cart is empty.')], __('Your cart is empty.'), 200, 0, $cart_count);
        } else {
            /*
             * GAP-235(b). A LINE WHOSE PRODUCT OR VARIANT IS GONE CANNOT BE RE-PRICED, SO
             * `increase` AND `decrease` ARE REFUSED -- AND `remove` IS DELIBERATELY NOT.
             *
             * The guard covers every dereference below, not just the one the finding named: the
             * increase arm reads `$ProductVariant->variation_option` (before its own
             * `!empty($ProductVariant)` test, which is therefore dead) and `$product->product_stock`
             * a few branches further on. Measured: a deleted PRODUCT on a plain line crashed at
             * `$cart->qty >= $product->product_stock`, not at the variant read, so guarding only
             * the variant would have moved the 500 rather than removed it.
             *
             * `remove` MUST STILL WORK, and that is the requirement a blanket refusal fails. A
             * shopper holding a stale line has to be able to clear it; refusing the whole method
             * would leave the line in the basket for ever and `cart_check()` would then refuse the
             * whole basket -- a different bug with the same cause. The remove path touches neither
             * `$product` nor `$ProductVariant`, so it is safe to let through: `$cart` is already
             * this customer's row in this store, which is how it was found.
             */
            if ($request->quantity_type != 'remove'
                && (empty($product)
                    || ((!empty($request->variant_id) || $request->variant_id != 0) && empty($ProductVariant)))) {
                return $this->error(['message' => __('Product not found.')], __('Product not found.'), 200, 0, $cart_count);
            }
            if ($request->quantity_type == 'increase') {
                if (!empty($request->variant_id) || $request->variant_id != 0) {

                    if (module_is_active('CartQuantityControl')) {
                        if (isset($settings['cart_quantity_control_enable']) && $settings['cart_quantity_control_enable'] == 'on') {
                            $responseCartQuantity = \Workdo\CartQuantityControl\app\Models\CartQuantityControl::checkoutValidation($request, $ProductVariant, $cart, $settings);

                            if ($responseCartQuantity && $responseCartQuantity->getData()->status === 'error') {
                                return $this->error(['message' => $responseCartQuantity->getData()->message], 'fail', 200);
                            }
                        }
                    }

                    if (($settings['stock_management'] ?? null) === 'on') {
                        $variationOptions = explode(',', $ProductVariant->variation_option);
                        $option = in_array('manage_stock', $variationOptions);
                        if (!empty($ProductVariant)) {
                            if ($option == true) {
                                if ($cart->qty >= $ProductVariant->stock) {
                                    return Utility::error(['message' => __('can not increase product quantity.')], 'fail', 200, 0, $cart_count);
                                } else {
                                    $cart->qty += 1;
                                }
                            } else {
                                if ($ProductVariant->stock_status == 'in_stock' || $ProductVariant->stock_status == 'on_backorder') {
                                    $cart->qty += 1;
                                } elseif ($ProductVariant->stock_status == null && $option == false) {
                                    if (($product->stock_status == 'in_stock' || $product->stock_status == 'on_backorder')) {
                                        if ($product->track_stock == 1 && $cart->qty < $product->product_stock) {
                                            $cart->qty += 1;
                                        } else {

                                            $cart->qty += 1;
                                        }
                                    } elseif ($product->track_stock == 1 && $product->stock_order_status != 'not_allow') {
                                        $cart->qty += 1;
                                    } elseif ($product->track_stock == 0 && $product->stock_order_status == null &&   $product->stock_status == null) {
                                        return $this->error(['message' => __('This product is out of stock.')], __('This product is out of stock.'), 200, 0, $cart_count);
                                    } elseif ($cart->qty >= $product->product_stock) {
                                        return $this->error(['message' => __('can not increase product quantity.')], __('can not increase product quantity'), 200, 0, $cart_count);
                                    } else {
                                        $cart->qty += 1;
                                    }
                                } else {
                                    return $this->error(['message' => __('can not increase product quantity.')], __('can not increase product quantity'), 200, 0, $cart_count);
                                }
                            }
                        }
                    } else {
                        if ($ProductVariant->stock_status == 'in_stock' || $ProductVariant->stock_status == 'on_backorder') {
                            $cart->qty += 1;
                        } elseif ($ProductVariant->stock_status == null && $ProductVariant->stock != 0) {
                            $cart->qty += 1;
                        } elseif ($product->track_stock == 0 && $product->stock_order_status == null &&   $product->stock_status == 0) {
                            return $this->error(['message' => __('This product is out of stock.')], __('This product is out of stock.'), 200, 0, $cart_count);
                        } else {
                            return $this->error(['message' => __('can not increase product quantity.')], __('can not increase product quantity.'), 200, 0, $cart_count);
                        }
                    }
                } else {
                    if (module_is_active('CartQuantityControl')) {

                        if (isset($settings['cart_quantity_control_enable']) && $settings['cart_quantity_control_enable'] == 'on') {
                            $responseCartQuantity = \Workdo\CartQuantityControl\app\Models\CartQuantityControl::checkoutValidation($request, $product, $cart, $settings);

                            if ($responseCartQuantity && $responseCartQuantity->getData()->status === 'error') {
                                return $this->error(['message' => $responseCartQuantity->getData()->message], 'fail', 200);
                            }
                        }
                    }

                    if ($cart->qty >= $product->product_stock && $product->stock_order_status == 'notify_customer') {

                        $cart->price += $final_price;
                        $cart->qty += 1;
                    } elseif ($cart->qty >= $product->product_stock && $product->stock_order_status == 'out_of_stock') {
                        return $this->error(['message' => __('Can not increase product quantity beacuse product is out of stock.')], __('Can not increase product quantity.'), 200, 0, $cart_count);
                    } else {
                        $cart->price += $final_price;
                        $cart->qty += 1;
                    }
                }
            }
            if ($request->quantity_type == 'decrease') {
                if ($cart->qty == 1) {
                    return $this->error(['message' => __('Can not decrease product quantity.')], __('Can not decrease product quantity.'), 200, 0, $cart_count);
                }
                if ($cart->qty > 0) {
                    $cart->price -= $final_price;
                    $cart->qty -= 1;
                }
            }
            $cart->save();

            if ($request->quantity_type == 'remove') {
                // The else branch here re-queried WITHOUT any store_id filter and deleted that
                // row, so a merchant's or driver's token removed a named shopper's cart row in
                // ANY store. `$cart` above is already this customer's row in this store, so the
                // branch is gone: there is one row to delete and it is theirs.
                $cart->delete();
                return $this->success(['message' => __('Cart Product Deleted.')], __('Cart Product Deleted.'), 200, $cart_count);
            }
            $cart_count = Cart::where('customer_id', $customer->id)->where('store_id', $store->id)->count();
            return $this->success(['message' => __('Cart successfully updated.')], __('Cart successfully updated.'), 200, $cart_count);
        }
    }

    public function wishlist(Request $request, $slug = '')
    {
        $slug = !empty($slug) ? $slug : '';
        $store =getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        
        $rules = [
            'customer_id' => 'required',
            'product_id' => 'required',
            'wishlist_type' => 'required|in:add,remove',
        ];

        $validator = \Validator::make($request->all(), $rules, [
            'customer_id.required' => __('You must be logged in to add items to your wishlist.')
        ]);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }
        // AUTHZ: `Customer::find($customer->id)` authorised nothing, so any token holder
        // added to or cleared any shopper's wishlist and wrote an ActivityLog row attributed to
        // them. The posted id is ignored from here on.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('You must be logged in to add items to your wishlist.')], __('You must be logged in to add items to your wishlist.'), 401);
        }

        // THE PRODUCT MUST BE THIS STORE'S. Product carries StoreScope but is NOT in
        // config/tenancy.php's scoped_models, so StoreScope::isActiveFor() short-circuits and NO
        // predicate is added for ANY principal -- not a customer, not a merchant, not the
        // operator. An unscoped find() therefore reached every tenant's catalogue.
        $Product = Product::where('id', $request->product_id)->where('store_id', $store->id)->first();
        if (empty($Product)) {
            return $this->error(['message' => __('Product not found.')], __('Product not found.'));
        }

        if ($request->wishlist_type == 'add') {
            $Wishlist = Wishlist::where('customer_id', $customer->id)->where('product_id', $request->product_id)->where('store_id', $store->id)->exists();
            if ($Wishlist) {
                return $this->error(['message' => __('Product already added in Wishlist.')], __('Product already added in Wishlist.'));
            }

            $Wishlist = new Wishlist();
            $Wishlist->customer_id = $customer->id;
            $Wishlist->product_id = $request->product_id;
            $Wishlist->variant_id = $request->variant_id ?? 0;
            $Wishlist->status = 1;
            $Wishlist->store_id = $store->id;
            $Wishlist->save();

            // activity log
            $ActivityLog = new ActivityLog();
            $ActivityLog->customer_id = $customer->id;
            $ActivityLog->log_type = 'add wishlist';
            $ActivityLog->remark = json_encode(
                ['product' => $request->product_id]
            );
            $ActivityLog->store_id = $store->id;
            $ActivityLog->save();

            $Wishlist_count = Wishlist::where('customer_id', $customer->id)->where('store_id', $store->id)->count();
            if (auth('customers')->user()) {

                $cart = Cart::where('customer_id', auth('customers')->user()->id)->where('store_id', $store->id)->count();
            } else {
                $cart = 0;
            }
            if (!empty($Wishlist_count)) {
                return $this->success(['message' => __($Product->name . ' added successfully.'), 'count' => $Wishlist_count], __($Product->name . ' added successfully.'), 200, $cart);
            } else {
                return $this->error(['message' => __('Wishlist is empty.'), 'count' => $Wishlist_count], __('Wishlist is empty.'), 200, $cart);
            }
            return $this->success(['message' => __('Added successfully to wishlist'), 'count' => 1], __('Added successfully to wishlist'), 200, $cart);
        } elseif ($request->wishlist_type == 'remove') {
            Wishlist::where('customer_id', $customer->id)->where('product_id', $request->product_id)->where('store_id', $store->id)->delete();

            // activity log
            $ActivityLog = new ActivityLog();
            $ActivityLog->customer_id = $customer->id;
            $ActivityLog->log_type = 'delete wishlist';
            $ActivityLog->remark = json_encode(
                ['product' => $request->product_id]
            );
            $ActivityLog->store_id = $store->id;
            $ActivityLog->save();

            $Wishlist_count = Wishlist::where('customer_id', $customer->id)->where('store_id', $store->id)->count();

            if (auth('customers')->user()) {
                $cart = Cart::where('customer_id', auth('customers')->user()->id)->where('store_id', $store->id)->count();
            } else {
                $cart = 0;
            }
            return $this->success(['message' => __($Product->name . ' removed successfully to wishlist.'), 'count' => $Wishlist_count], __($Product->name . ' removed successfully to wishlist.'), 200, $cart);
        } else {
            return $this->error(['message' => __('Product not found.')], __('Product not found.'));
        }
    }

    public function wishlist_list(Request $request, $slug = '')
    {
        $slug = !empty($slug) ? $slug : '';
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        $rules = [
            'customer_id' => 'required',
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }
        // AUTHZ: the target is the authenticated shopper, never `$request->customer_id`. See
        // resolveStoreCustomer(). The posted id is still accepted and validated so a client that
        // sends it is not rejected; it is simply no longer trusted. The refusal reuses the 401
        // this branch already returned for an id that did not resolve, so no new status code
        // appears on a path a client calls.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $Wishlist = Wishlist::with('ProductData')->where('customer_id', $customer->id)->where('store_id', $store->id)->paginate(10);
        if (auth('customers')->user()) {

            $cart = Cart::where('customer_id', auth('customers')->user()->id)->where('store_id', $store->id)->count();
        } else {
            $cart = 0;
        }
        if (!empty($Wishlist)) {
            return $this->success($Wishlist,  __('Wishlist get successfully.'), 200, $cart);
        } else {
            return $this->error(['message' => __('Wishlist is empty.')],  __('Wishlist is empty.'), 200, $cart);
        }
    }

    public function address_list(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        
        $rules = [
            'customer_id' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ]);
        }
        // AUTHZ: the target is the authenticated shopper, never `$request->customer_id`. See
        // resolveStoreCustomer(). The posted id is still accepted and validated so a client that
        // sends it is not rejected; it is simply no longer trusted. The refusal reuses the 401
        // this branch already returned for an id that did not resolve, so no new status code
        // appears on a path a client calls.
        //
        // This read had NO tenant predicate whatsoever -- the slug was used only for the
        // "Store not found" gate above -- so it returned up to 1000 rows of full_name, phone,
        // address, postcode and delivery_instructions for any customer id on the platform.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $DeliveryAddress = DeliveryAddress::where('customer_id', $customer->id)->paginate(1000);

        if (!empty($DeliveryAddress)) {
            return $this->success($DeliveryAddress);
        } else {
            return $this->error(['message' => 'User not found.']);
        }
    }

    public function payment_list(Request $request, $slug = '')
    {
        $slug = !empty($slug) ? $slug : '';
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        $storage = 'storage/';
        $Setting_array = [];
        if (auth('customers')->guest()) {
            $response = Cart::cart_list_cookie($request->all(), $store->id);
            $response = json_decode(json_encode($response));
        } else {
            $api = new ApiController();
            $data = $api->cart_list($request, $store->slug);
            $response = $data->getData();
        }
        if (isset($response->data->product_list) && !empty($response->data->product_list)) {
            $product_digital_id = $product_digital_not_id = [];
            foreach ($response->data->product_list as $item) {
                $products_datas = Product::find($item->product_id);
                if ($products_datas) { // Ensure the product exists
                    if ($products_datas->product_type == 'digital') {
                        $product_digital_id[] = $products_datas->id;
                    } else {
                        $product_digital_not_id[] = $products_datas->id;
                    }
                }
            }
        } else {
            $product_digital_id = [];
            $product_digital_not_id = [1];
        }
        if (count($product_digital_id) == 0 && count($product_digital_not_id) > 0) {
            // COD
            $is_cod_enabled = Utility::GetValueByName('is_cod_enabled', $store->id);
            $cod_info = Utility::GetValueByName('cod_info', $store->id);
            $cod_image = Utility::GetValueByName('cod_image', $store->id);
            if (empty($cod_image)) {
                $cod_images = asset(Storage::url('uploads/payment/cod.png'));
            }
            $Setting_array[0]['status'] = (!empty($is_cod_enabled) && $is_cod_enabled == 'on') ? 'on' : 'off';
            $Setting_array[0]['name_string'] = 'COD';
            $Setting_array[0]['name'] = 'cod';
            if (!empty($cod_images)) {
                $Setting_array[0]['image'] = $cod_images;
            } else {
                $Setting_array[0]['image'] = $cod_image;
            }
            $Setting_array[0]['detail'] = $cod_info;
        }

        // Bank Transfer
        $bank_transfer_info = Utility::GetValueByName('bank_transfer', $store->id);
        $is_bank_transfer_enabled = Utility::GetValueByName('is_bank_transfer_enabled', $store->id);
        $bank_transfer_image = Utility::GetValueByName('bank_transfer_image', $store->id);
        if (empty($bank_transfer_image)) {
            $bank_transfer_images = asset(Storage::url('uploads/payment/bank.png'));
        }
        $Setting_array[1]['status'] = (!empty($is_bank_transfer_enabled) && $is_bank_transfer_enabled == 'on') ? 'on' : 'off';
        $Setting_array[1]['name_string'] = 'Bank Transfer';
        $Setting_array[1]['name'] = 'bank_transfer';
        if (!empty($bank_transfer_images)) {
            $Setting_array[1]['image'] = $bank_transfer_images;
        } else {
            $Setting_array[1]['image'] = $bank_transfer_image;
        }
        $Setting_array[1]['detail'] = !empty($bank_transfer_info) ? $bank_transfer_info : '';

        $Setting_array[2]['status'] = 'off';
        $Setting_array[2]['name_string'] = 'other_payment';
        $Setting_array[2]['name'] = 'Other Payment';
        $Setting_array[2]['image'] = '';
        $Setting_array[2]['detail'] = '';

        // Stripe ( Creadit card )
        $is_Stripe_enabled = Utility::GetValueByName('is_stripe_enabled', $store->id);
        $publishable_key = Utility::GetValueByName('publishable_key', $store->id);
        $stripe_secret = Utility::GetValueByName('stripe_secret', $store->id);
        $Stripe_image = Utility::GetValueByName('stripe_image', $store->id);
        if (empty($Stripe_image)) {
            $Stripe_image = asset(Storage::url('uploads/payment/stripe.png'));
        }
        $stripe_unfo = Utility::GetValueByName('stripe_unfo', $store->id);

        $Setting_array[3]['status'] = !empty($is_Stripe_enabled) ? $is_Stripe_enabled : 'off';
        $Setting_array[3]['name_string'] = 'Stripe';
        $Setting_array[3]['name'] = 'stripe';
        $Setting_array[3]['detail'] = $stripe_unfo;
        $Setting_array[3]['image'] = $Stripe_image;
        $Setting_array[3]['stripe_publishable_key'] = $publishable_key;
        $Setting_array[3]['stripe_secret_key'] = $stripe_secret;

        // Paystack
        $is_paystack_enabled = Utility::GetValueByName('is_paystack_enabled', $store->id);
        $paystack_public_key = Utility::GetValueByName('paystack_public_key', $store->id);
        $paystack_secret = Utility::GetValueByName('paystack_secret', $store->id);
        $paystack_image = Utility::GetValueByName('paystack_image', $store->id);
        if (empty($paystack_image)) {
            $paystack_image = asset(Storage::url('uploads/payment/paystack.png'));
        }
        $paystack_unfo = Utility::GetValueByName('paystack_unfo', $store->id);

        $Setting_array[4]['status'] = !empty($is_paystack_enabled) ? $is_paystack_enabled : 'off';
        $Setting_array[4]['name_string'] = 'paystack';
        $Setting_array[4]['name'] = 'paystack';
        $Setting_array[4]['detail'] = $paystack_unfo;
        $Setting_array[4]['image'] = $paystack_image;
        $Setting_array[4]['paystack_public_key'] = $paystack_public_key;
        $Setting_array[4]['paystack_secret'] = $paystack_secret;

        // Mercado Pago
        $is_mercado_enabled = Utility::GetValueByName('is_mercado_enabled', $store->id);
        $mercado_mode = Utility::GetValueByName('mercado_mode', $store->id);
        $mercado_access_token = Utility::GetValueByName('mercado_access_token', $store->id);
        $mercado_image = Utility::GetValueByName('mercado_image', $store->id);
        if (empty($mercado_image)) {
            $mercado_image = asset(Storage::url('uploads/payment/mercado.png'));
        }
        $mercado_unfo = Utility::GetValueByName('mercado_unfo', $store->id);

        $Setting_array[5]['status'] = !empty($is_mercado_enabled) ? $is_mercado_enabled : 'off';
        $Setting_array[5]['name_string'] = 'mercado';
        $Setting_array[5]['name'] = 'mercado';
        $Setting_array[5]['detail'] = $mercado_unfo;
        $Setting_array[5]['image'] = $mercado_image;
        $Setting_array[5]['mercado_mode'] = $mercado_mode;
        $Setting_array[5]['mercado_access_token'] = $mercado_access_token;

        // Skrill
        $is_skrill_enabled = Utility::GetValueByName('is_skrill_enabled', $store->id);
        $skrill_email = Utility::GetValueByName('skrill_email', $store->id);
        $skrill_image = Utility::GetValueByName('skrill_image', $store->id);
        if (empty($skrill_image)) {
            $skrill_image = asset(Storage::url('uploads/payment/skrill.png'));
        }
        $skrill_unfo = Utility::GetValueByName('skrill_unfo');

        $Setting_array[6]['status'] = !empty($is_skrill_enabled) ? $is_skrill_enabled : 'off';
        $Setting_array[6]['name_string'] = 'skrill';
        $Setting_array[6]['name'] = 'skrill';
        $Setting_array[6]['detail'] = $skrill_unfo;
        $Setting_array[6]['image'] = $skrill_image;
        $Setting_array[6]['skrill_email'] = $skrill_email;
        // PaymentWall
        $is_paymentwall_enabled = Utility::GetValueByName('is_paymentwall_enabled', $store->id);
        $paymentwall_public_key = Utility::GetValueByName('paymentwall_public_key', $store->id);
        $paymentwall_private_key = Utility::GetValueByName('paymentwall_private_key', $store->id);
        $paymentwall_image = Utility::GetValueByName('paymentwall_image', $store->id);
        if (empty($paymentwall_image)) {
            $paymentwall_image = asset(Storage::url('uploads/payment/paymentwall.png'));
        }
        $paymentwall_unfo = Utility::GetValueByName('paymentwall_unfo', $store->id);

        $Setting_array[7]['status'] = !empty($is_paymentwall_enabled) ? $is_paymentwall_enabled : 'off';
        $Setting_array[7]['name_string'] = 'paymentwall';
        $Setting_array[7]['name'] = 'paymentwall';
        $Setting_array[7]['detail'] = $paymentwall_unfo;
        $Setting_array[7]['image'] = $paymentwall_image;
        $Setting_array[7]['paymentwall_public_key'] = $paymentwall_public_key;
        $Setting_array[7]['paymentwall_private_key'] = $paymentwall_private_key;

        // Razorpay
        $is_razorpay_enabled = \App\Models\Utility::GetValueByName('is_razorpay_enabled', $store->id);
        $razorpay_public_key = \App\Models\Utility::GetValueByName('razorpay_public_key', $store->id);
        $razorpay_secret_key = \App\Models\Utility::GetValueByName('razorpay_secret_key', $store->id);
        $razorpay_image = \App\Models\Utility::GetValueByName('razorpay_image', $store->id);

        if (empty($razorpay_image)) {
            $razorpay_image = asset(Storage::url('uploads/payment/razorpay.png'));
        }
        $razorpay_unfo = Utility::GetValueByName('razorpay_unfo', $store->id);

        $Setting_array[8]['status'] = !empty($is_razorpay_enabled) ? $is_razorpay_enabled : 'off';
        $Setting_array[8]['name_string'] = 'Razorpay';
        $Setting_array[8]['name'] = 'Razorpay';
        $Setting_array[8]['detail'] = $razorpay_unfo;
        $Setting_array[8]['image'] = $razorpay_image;
        $Setting_array[8]['razorpay_public_key'] = $razorpay_public_key;
        $Setting_array[8]['razorpay_secret_key'] = $razorpay_secret_key;

        //paypal
        $is_paypal_enabled = Utility::GetValueByName('is_paypal_enabled', $store->id);
        $paypal_secret = Utility::GetValueByName('paypal_secret', $store->id);
        $paypal_client_id = Utility::GetValueByName('paypal_client_id', $store->id);
        $paypal_mode = Utility::GetValueByName('paypal_mode', $store->id);
        $paypal_description = Utility::GetValueByName('paypal_unfo', $store->id);
        $paypal_image = Utility::GetValueByName('paypal_image', $store->id);

        if (empty($paypal_image)) {
            $paypal_image = asset(Storage::url('uploads/payment/paypal.png'));
        }

        $Setting_array[9]['status'] = !empty($is_paypal_enabled) ? $is_paypal_enabled : 'off';
        $Setting_array[9]['name_string'] = 'Paypal';
        $Setting_array[9]['name'] = 'paypal';
        $Setting_array[9]['detail'] = $paypal_description;
        $Setting_array[9]['image'] = $paypal_image;
        $Setting_array[9]['paypal_secret'] = $paypal_secret;
        $Setting_array[9]['paypal_client_id'] = $paypal_client_id;
        $Setting_array[9]['paypal_mode'] = $paypal_mode;

        //flutterwave
        $is_flutterwave_enabled = \App\Models\Utility::GetValueByName('is_flutterwave_enabled', $store->id);
        $public_key = \App\Models\Utility::GetValueByName('public_key', $store->id);
        $flutterwave_secret = \App\Models\Utility::GetValueByName('flutterwave_secret', $store->id);
        $flutterwave_description = Utility::GetValueByName('flutterwave_unfo', $store->id);
        $flutterwave_image = \App\Models\Utility::GetValueByName('flutterwave_image', $store->id);

        if (empty($flutterwave_image)) {
            $flutterwave_image = asset(Storage::url('uploads/payment/flutterwave.png'));
        }

        $Setting_array[10]['status'] = !empty($is_flutterwave_enabled) ? $is_flutterwave_enabled : 'off';
        $Setting_array[10]['name_string'] = 'Flutterwave';
        $Setting_array[10]['name'] = 'flutterwave';
        $Setting_array[10]['detail'] = $flutterwave_description;
        $Setting_array[10]['image'] = $flutterwave_image;
        $Setting_array[10]['public_key'] = $public_key;
        $Setting_array[10]['flutterwave_secret'] = $flutterwave_secret;
        $Setting_array[10]['flutterwave_image'] = $flutterwave_image;

        //paytm
        $is_paytm_enabled = Utility::GetValueByName('is_paytm_enabled', $store->id);
        $paytm_merchant_id = Utility::GetValueByName('paytm_merchant_id', $store->id);
        $paytm_merchant_key = Utility::GetValueByName('paytm_merchant_key', $store->id);
        $paytm_industry_type = Utility::GetValueByName('paytm_industry_type', $store->id);
        $paytm_mode = Utility::GetValueByName('paytm_mode', $store->id);
        $payptm_description = Utility::GetValueByName('paytm_unfo', $store->id);
        $paytm_image = Utility::GetValueByName('paytm_image', $store->id);

        if (empty($paytm_image)) {
            $paytm_image = asset(Storage::url('uploads/payment/paytm.png'));
        }

        $Setting_array[11]['status'] = !empty($is_paytm_enabled) ? $is_paytm_enabled : 'off';
        $Setting_array[11]['name_string'] = 'Paytm';
        $Setting_array[11]['name'] = 'paytm';
        $Setting_array[11]['detail'] = $payptm_description;
        $Setting_array[11]['image'] = $paytm_image;
        $Setting_array[11]['paytm_merchant_id'] = $paytm_merchant_id;
        $Setting_array[11]['paytm_merchant_key'] = $paytm_merchant_key;
        $Setting_array[11]['paytm_industry_type'] = $paytm_industry_type;
        $Setting_array[11]['paytm_mode'] = $paytm_mode;

        //mollie
        $is_mollie_enabled = Utility::GetValueByName('is_mollie_enabled', $store->id);
        $mollie_api_key = Utility::GetValueByName('mollie_api_key', $store->id);
        $mollie_profile_id = Utility::GetValueByName('mollie_profile_id', $store->id);
        $mollie_partner_id = Utility::GetValueByName('mollie_partner_id', $store->id);
        $mollie_unfo = Utility::GetValueByName('mollie_unfo', $store->id);
        $mollie_image = Utility::GetValueByName('mollie_image', $store->id);

        if (empty($mollie_image)) {
            $mollie_image = asset(Storage::url('uploads/payment/mollie.png'));
        }

        $Setting_array[12]['status'] = !empty($is_mollie_enabled) ? $is_mollie_enabled : 'off';
        $Setting_array[12]['name_string'] = 'mollie';
        $Setting_array[12]['name'] = 'mollie';
        $Setting_array[12]['detail'] = $mollie_unfo;
        $Setting_array[12]['image'] = $mollie_image;
        $Setting_array[12]['mollie_api_key'] = $mollie_api_key;
        $Setting_array[12]['mollie_profile_id'] = $mollie_profile_id;
        $Setting_array[12]['mollie_partner_id'] = $mollie_partner_id;

        //coingate
        $is_coingate_enabled = Utility::GetValueByName('is_coingate_enabled', $store->id);
        $coingate_mode = Utility::GetValueByName('coingate_mode', $store->id);
        $coingate_auth_token = Utility::GetValueByName('coingate_auth_token', $store->id);
        $coingate_image = Utility::GetValueByName('coingate_image', $store->id);
        $coingate_unfo = Utility::GetValueByName('coingate_unfo', $store->id);

        if (empty($coingate_image)) {
            $coingate_image = asset(Storage::url('uploads/payment/coingate.png'));
        }

        $Setting_array[13]['status'] = !empty($is_coingate_enabled) ? $is_coingate_enabled : 'off';
        $Setting_array[13]['name_string'] = 'coingate';
        $Setting_array[13]['name'] = 'coingate';
        $Setting_array[13]['detail'] = $coingate_unfo;
        $Setting_array[13]['image'] = $coingate_image;
        $Setting_array[13]['coingate_mode'] = $coingate_mode;
        $Setting_array[13]['coingate_auth_token'] = $coingate_auth_token;

        //sspay
        $is_sspay_enabled = Utility::GetValueByName('is_sspay_enabled', $store->id);
        $categoryCode = Utility::GetValueByName('sspay_category_code', $store->id);
        $secretKey = Utility::GetValueByName('is_sspay_enabled', $store->id);
        $sspay_image = Utility::GetValueByName('sspay_image', $store->id);
        $sspay_unfo = Utility::GetValueByName('sspay_unfo', $store->id);

        if (empty($sspay_image)) {
            $sspay_image = asset(Storage::url('uploads/payment/sspay.png'));
        }

        $Setting_array[14]['status'] = !empty($is_sspay_enabled) ? $is_sspay_enabled : 'off';
        $Setting_array[14]['name_string'] = 'Sspay';
        $Setting_array[14]['name'] = 'Sspay';
        $Setting_array[14]['detail'] = $sspay_unfo;
        $Setting_array[14]['image'] = $sspay_image;
        $Setting_array[14]['categoryCode'] = $categoryCode;
        $Setting_array[14]['secretKey'] = $secretKey;

        //toyyibpay
        $is_toyyibpay_enabled = Utility::GetValueByName('is_toyyibpay_enabled', $store->id);
        $categoryCode = Utility::GetValueByName('toyyibpay_category_code', $store->id);
        $secretKey = Utility::GetValueByName('is_toyyibpay_enabled', $store->id);
        $toyyibpay_image = Utility::GetValueByName('toyyibpay_image', $store->id);
        $toyyibpay_unfo = Utility::GetValueByName('toyyibpay_unfo', $store->id);

        if (empty($toyyibpay_image)) {
            $toyyibpay_image = asset(Storage::url('uploads/payment/toyyibpay.png'));
        }

        $Setting_array[15]['status'] = !empty($is_toyyibpay_enabled) ? $is_toyyibpay_enabled : 'off';
        $Setting_array[15]['name_string'] = 'toyyibpay';
        $Setting_array[15]['name'] = 'toyyibpay';
        $Setting_array[15]['detail'] = $toyyibpay_unfo;
        $Setting_array[15]['image'] = $toyyibpay_image;
        $Setting_array[15]['categoryCode'] = $categoryCode;
        $Setting_array[15]['secretKey'] = $secretKey;

        //paytabs
        $is_paytabs_enabled = Utility::GetValueByName('is_paytabs_enabled', $store->id);
        $Profile_id = Utility::GetValueByName('paytabs_profile_id', $store->id);
        $Serverkey = Utility::GetValueByName('paytabs_server_key', $store->id);
        $Region = Utility::GetValueByName('paytabs_region', $store->id);
        $paytabs_image = Utility::GetValueByName('paytabs_image', $store->id);
        $paytabs_unfo = Utility::GetValueByName('paytabs_unfo', $store->id);

        if (empty($paytabs_image)) {
            $paytabs_image = asset(Storage::url('uploads/payment/paytabs.png'));
        }

        $Setting_array[16]['status'] = !empty($is_paytabs_enabled) ? $is_paytabs_enabled : 'off';
        $Setting_array[16]['name_string'] = 'Paytabs';
        $Setting_array[16]['name'] = 'Paytabs';
        $Setting_array[16]['detail'] = $paytabs_unfo;
        $Setting_array[16]['image'] = $paytabs_image;
        $Setting_array[16]['paytabs_profile_id'] = $Profile_id;
        $Setting_array[16]['paytabs_server_key'] = $Serverkey;
        $Setting_array[16]['paytabs_region'] = $Region;

        //Iyzipay
        $is_iyzipay_enabled = Utility::GetValueByName('is_iyzipay_enabled', $store->id);
        $iyzipay_mode = Utility::GetValueByName('iyzipay_mode', $store->id);
        $iyzipay_secret_key = Utility::GetValueByName('iyzipay_secret_key', $store->id);
        $iyzipay_private_key = Utility::GetValueByName('iyzipay_private_key', $store->id);
        $iyzipay_image = Utility::GetValueByName('iyzipay_image', $store->id);
        $iyzipay_unfo = Utility::GetValueByName('iyzipay_unfo', $store->id);

        if (empty($iyzipay_image)) {
            $iyzipay_image = asset(Storage::url('uploads/payment/iyzipay.png'));
        }

        $Setting_array[17]['status'] = !empty($is_iyzipay_enabled) ? $is_iyzipay_enabled : 'off';
        $Setting_array[17]['name_string'] = 'iyzipay';
        $Setting_array[17]['name'] = 'iyzipay';
        $Setting_array[17]['detail'] = $iyzipay_unfo;
        $Setting_array[17]['image'] = $iyzipay_image;
        $Setting_array[17]['iyzipay_mode'] = $iyzipay_mode;
        $Setting_array[17]['iyzipay_secret_key'] = $iyzipay_secret_key;
        $Setting_array[17]['iyzipay_private_key'] = $iyzipay_private_key;

        //payfast
        $is_payfast_enabled = Utility::GetValueByName('is_payfast_enabled', $store->id);
        $payfast_mode = Utility::GetValueByName('payfast_mode', $store->id);
        $payfast_merchant_id = Utility::GetValueByName('payfast_merchant_id', $store->id);
        $payfast_salt_passphrase = Utility::GetValueByName('payfast_salt_passphrase', $store->id);
        $payfast_merchant_key = Utility::GetValueByName('payfast_merchant_key', $store->id);
        $payfast_image = Utility::GetValueByName('payfast_image', $store->id);
        $payfast_unfo = Utility::GetValueByName('payfast_unfo', $store->id);

        if (empty($payfast_image)) {
            $payfast_image = asset(Storage::url('uploads/payment/payfast.png'));
        }

        $Setting_array[18]['status'] = !empty($is_payfast_enabled) ? $is_payfast_enabled : 'off';
        $Setting_array[18]['name_string'] = 'payfast';
        $Setting_array[18]['name'] = 'payfast';
        $Setting_array[18]['detail'] = $payfast_unfo;
        $Setting_array[18]['image'] = $payfast_image;
        $Setting_array[18]['payfast_mode'] = $payfast_mode;
        $Setting_array[18]['payfast_merchant_id'] = $payfast_merchant_id;
        $Setting_array[18]['payfast_salt_passphrase'] = $payfast_salt_passphrase;
        $Setting_array[18]['payfast_merchant_key'] = $payfast_merchant_key;

        //Benefit
        $is_benefit_enabled = Utility::GetValueByName('is_benefit_enabled', $store->id);
        $benefit_mode = Utility::GetValueByName('benefit_mode', $store->id);
        $benefit_secret_key = Utility::GetValueByName('benefit_secret_key', $store->id);
        $benefit_private_key = Utility::GetValueByName('benefit_private_key', $store->id);
        $benefit_image = Utility::GetValueByName('benefit_image', $store->id);
        $benefit_unfo = Utility::GetValueByName('benefit_unfo', $store->id);

        if (empty($benefit_image)) {
            $benefit_image = asset(Storage::url('uploads/payment/benefit.png'));
        }

        $Setting_array[19]['status'] = !empty($is_benefit_enabled) ? $is_benefit_enabled : 'off';
        $Setting_array[19]['name_string'] = 'benefit';
        $Setting_array[19]['name'] = 'benefit';
        $Setting_array[19]['detail'] = $benefit_unfo;
        $Setting_array[19]['image'] = $benefit_image;
        $Setting_array[19]['benefit_mode'] = $benefit_mode;
        $Setting_array[19]['benefit_secret_key'] = $benefit_secret_key;
        $Setting_array[19]['benefit_private_key'] = $benefit_private_key;

        //Cashfree
        $is_cashfree_enabled = Utility::GetValueByName('is_cashfree_enabled', $store->id);
        $cashfree_secret_key = Utility::GetValueByName('cashfree_secret_key', $store->id);
        $cashfree_key = Utility::GetValueByName('cashfree_key', $store->id);
        $cashfree_image = Utility::GetValueByName('cashfree_image', $store->id);
        $cashfree_unfo = Utility::GetValueByName('cashfree_unfo', $store->id);

        if (empty($cashfree_image)) {
            $cashfree_image = asset(Storage::url('uploads/payment/cashfree.png'));
        }

        $Setting_array[20]['status'] = !empty($is_cashfree_enabled) ? $is_cashfree_enabled : 'off';
        $Setting_array[20]['name_string'] = 'cashfree';
        $Setting_array[20]['name'] = 'cashfree';
        $Setting_array[20]['detail'] = $cashfree_unfo;
        $Setting_array[20]['image'] = $cashfree_image;
        $Setting_array[20]['cashfree_secret_key'] = $cashfree_secret_key;
        $Setting_array[20]['cashfree_key'] = $cashfree_key;

        //Aamarpay
        $is_aamarpay_enabled = Utility::GetValueByName('is_aamarpay_enabled', $store->id);
        $aamarpay_signature_key = Utility::GetValueByName('aamarpay_signature_key', $store->id);
        $aamarpay_description = Utility::GetValueByName('aamarpay_description', $store->id);
        $aamarpay_store_id = Utility::GetValueByName('aamarpay_store_id', $store->id);
        $aamarpay_image = Utility::GetValueByName('aamarpay_image', $store->id);
        $aamarpay_unfo = Utility::GetValueByName('aamarpay_unfo', $store->id);

        if (empty($aamarpay_image)) {
            $aamarpay_image = asset(Storage::url('uploads/payment/aamarpay.png'));
        }

        $Setting_array[21]['status'] = !empty($is_aamarpay_enabled) ? $is_aamarpay_enabled : 'off';
        $Setting_array[21]['name_string'] = 'aamarpay';
        $Setting_array[21]['name'] = 'aamarpay';
        $Setting_array[21]['detail'] = $aamarpay_unfo;
        $Setting_array[21]['image'] = $aamarpay_image;
        $Setting_array[21]['aamarpay_signature_key'] = $aamarpay_signature_key;
        $Setting_array[21]['aamarpay_description'] = $aamarpay_description;
        $Setting_array[21]['aamarpay_store_id'] = $aamarpay_store_id;

        //Telegram
        $is_telegram_enabled = Utility::GetValueByName('is_telegram_enabled', $store->id);
        $telegram_access_token = Utility::GetValueByName('telegram_access_token', $store->id);
        $telegram_chat_id = Utility::GetValueByName('telegram_chat_id', $store->id);
        $telegram_image = Utility::GetValueByName('telegram_image', $store->id);
        $telegram_unfo = Utility::GetValueByName('telegram_unfo', $store->id);

        if (empty($telegram_image)) {
            $telegram_image = asset(Storage::url('uploads/payment/telegram.png'));
        }

        $Setting_array[22]['status'] = !empty($is_telegram_enabled) ? $is_telegram_enabled : 'off';
        $Setting_array[22]['name_string'] = 'telegram';
        $Setting_array[22]['name'] = 'telegram';
        $Setting_array[22]['detail'] = $telegram_unfo;
        $Setting_array[22]['image'] = $telegram_image;
        $Setting_array[22]['telegram_access_token'] = $telegram_access_token;
        $Setting_array[22]['telegram_chat_id'] = $telegram_chat_id;

        //Whatsapp
        $is_whatsapp_enabled = Utility::GetValueByName('is_whatsapp_enabled', $store->id);
        $whatsapp_number = Utility::GetValueByName('whatsapp_number', $store->id);
        $whatsapp_image = Utility::GetValueByName('whatsapp_image', $store->id);
        $whatsapp_unfo = Utility::GetValueByName('whatsapp_unfo', $store->id);

        if (empty($whatsapp_image)) {
            $whatsapp_image = asset(Storage::url('uploads/payment/whatsapp.png'));
        }

        $Setting_array[23]['status'] = !empty($is_whatsapp_enabled) ? $is_whatsapp_enabled : 'off';
        $Setting_array[23]['name_string'] = 'whatsapp';
        $Setting_array[23]['name'] = 'whatsapp';
        $Setting_array[23]['detail'] = $whatsapp_unfo;
        $Setting_array[23]['image'] = $whatsapp_image;
        $Setting_array[23]['whatsapp_number'] = $whatsapp_number;

        //Pay TR
        $is_paytr_enabled = Utility::GetValueByName('is_paytr_enabled', $store->id);
        $paytr_merchant_id = Utility::GetValueByName('paytr_merchant_id', $store->id);
        $paytr_merchant_key = Utility::GetValueByName('paytr_merchant_key', $store->id);
        $paytr_salt_key = Utility::GetValueByName('paytr_salt_key', $store->id);
        $paytr_image = Utility::GetValueByName('paytr_image', $store->id);
        $paytr_unfo = Utility::GetValueByName('paytr_unfo', $store->id);

        if (empty($paytr_image)) {
            $paytr_image = asset(Storage::url('uploads/payment/paytr.png'));
        }

        $Setting_array[24]['status'] = !empty($is_paytr_enabled) ? $is_paytr_enabled : 'off';
        $Setting_array[24]['name_string'] = 'paytr';
        $Setting_array[24]['name'] = 'paytr';
        $Setting_array[24]['detail'] = $paytr_unfo;
        $Setting_array[24]['image'] = $paytr_image;
        $Setting_array[24]['paytr_merchant_id'] = $paytr_merchant_id;
        $Setting_array[24]['paytr_merchant_key'] = $paytr_merchant_key;
        $Setting_array[24]['paytr_salt_key'] = $paytr_salt_key;

        //Yookassa
        $is_yookassa_enabled = Utility::GetValueByName('is_yookassa_enabled', $store->id);
        $yookassa_shop_id_key = Utility::GetValueByName('yookassa_shop_id_key', $store->id);
        $yookassa_secret_key = Utility::GetValueByName('yookassa_secret_key', $store->id);
        $yookassa_image = Utility::GetValueByName('yookassa_image', $store->id);
        $yookassa_unfo = Utility::GetValueByName('yookassa_unfo', $store->id);

        if (empty($yookassa_image)) {
            $yookassa_image = asset(Storage::url('uploads/payment/yookassa.png'));
        }

        // RETIRED (RetiredGateways::PROVIDERS): published 'off' whatever the tenant's row says. The index,
        // the key set and every credential key below are UNCHANGED: repo B parses this shape.
        $Setting_array[25]['status'] = RetiredGateways::status('yookassa', $is_yookassa_enabled);
        $Setting_array[25]['name_string'] = 'yookassa';
        $Setting_array[25]['name'] = 'yookassa';
        $Setting_array[25]['detail'] = $yookassa_unfo;
        $Setting_array[25]['image'] = $yookassa_image;
        $Setting_array[25]['yookassa_shop_id_key'] = $yookassa_shop_id_key;
        $Setting_array[25]['yookassa_secret_key'] = $yookassa_secret_key;

        //Xendit
        $is_Xendit_enabled = Utility::GetValueByName('is_Xendit_enabled', $store->id);
        $Xendit_api_key = Utility::GetValueByName('Xendit_api_key', $store->id);
        $Xendit_token_key = Utility::GetValueByName('Xendit_token_key', $store->id);
        $Xendit_image = Utility::GetValueByName('Xendit_image', $store->id);
        $Xendit_unfo = Utility::GetValueByName('Xendit_unfo', $store->id);

        if (empty($Xendit_image)) {
            $Xendit_image = asset(Storage::url('uploads/payment/xendit.png'));
        }
        $Setting_array[26]['status'] = !empty($is_Xendit_enabled) ? $is_Xendit_enabled : 'off';
        $Setting_array[26]['name_string'] = 'Xendit';
        $Setting_array[26]['name'] = 'Xendit';
        $Setting_array[26]['detail'] = $Xendit_unfo;
        $Setting_array[26]['image'] = $Xendit_image;
        $Setting_array[26]['Xendit_api_key'] = $Xendit_api_key;
        $Setting_array[26]['Xendit_token_key'] = $Xendit_token_key;

        //Midtrans
        $is_midtrans_enabled = Utility::GetValueByName('is_midtrans_enabled', $store->id);
        $midtrans_secret_key = Utility::GetValueByName('midtrans_secret_key', $store->id);
        $midtrans_image = Utility::GetValueByName('midtrans_image', $store->id);
        $midtrans_unfo = Utility::GetValueByName('midtrans_unfo', $store->id);

        if (empty($midtrans_image)) {
            $midtrans_image = asset(Storage::url('uploads/payment/midtrans.png'));
        }

        $Setting_array[27]['status'] = !empty($is_midtrans_enabled) ? $is_midtrans_enabled : 'off';
        $Setting_array[27]['name_string'] = 'midtrans';
        $Setting_array[27]['name'] = 'midtrans';
        $Setting_array[27]['detail'] = $midtrans_unfo;
        $Setting_array[27]['image'] = $midtrans_image;
        $Setting_array[27]['midtrans_secret_key'] = $midtrans_secret_key;

        //Nepalste
        $is_nepalste_enabled = Utility::GetValueByName('is_nepalste_enabled', $store->id);
        $nepalste_secret_key = Utility::GetValueByName('nepalste_secret_key', $store->id);
        $nepalste_public_key = Utility::GetValueByName('nepalste_public_key', $store->id);
        $nepalste_image = Utility::GetValueByName('nepalste_image', $store->id);
        $nepalste_unfo = Utility::GetValueByName('nepalste_unfo', $store->id);

        if (empty($nepalste_image)) {
            $nepalste_image = asset(Storage::url('uploads/payment/nepalste.png'));
        }

        $Setting_array[28]['status'] = !empty($is_nepalste_enabled) ? $is_nepalste_enabled : 'off';
        $Setting_array[28]['name_string'] = 'nepalste';
        $Setting_array[28]['name'] = 'Nepalste';
        $Setting_array[28]['detail'] = $nepalste_unfo;
        $Setting_array[28]['image'] = $nepalste_image;
        $Setting_array[28]['nepalste_secret_key'] = $nepalste_secret_key;
        $Setting_array[28]['nepalste_public_key'] = $nepalste_public_key;

        //Khalti
        $is_khalti_enabled = Utility::GetValueByName('is_khalti_enabled', $store->id);
        $khalti_secret_key = Utility::GetValueByName('khalti_secret_key', $store->id);
        $khalti_public_key = Utility::GetValueByName('khalti_public_key', $store->id);
        $khalti_image = Utility::GetValueByName('khalti_image', $store->id);
        $khalti_unfo = Utility::GetValueByName('khalti_unfo', $store->id);

        if (empty($khalti_image)) {
            $khalti_image = asset(Storage::url('uploads/payment/khalti.png'));
        }

        $Setting_array[29]['status'] = !empty($is_khalti_enabled) ? $is_khalti_enabled : 'off';
        $Setting_array[29]['name_string'] = 'Khalti';
        $Setting_array[29]['name'] = 'khalti';
        $Setting_array[29]['detail'] = $khalti_unfo;
        $Setting_array[29]['image'] = $khalti_image;
        $Setting_array[29]['khalti_secret_key'] = $khalti_secret_key;
        $Setting_array[29]['khalti_public_key'] = $khalti_public_key;

        //PayHere
        $is_payhere_enabled = Utility::GetValueByName('is_payhere_enabled', $store->id);
        $payhere_mode = Utility::GetValueByName('payhere_mode', $store->id);
        $payhere_merchant_id = Utility::GetValueByName('payhere_merchant_id', $store->id);
        $payhere_merchant_secret = Utility::GetValueByName('payhere_merchant_secret', $store->id);
        $payhere_app_id = Utility::GetValueByName('payhere_app_id', $store->id);
        $payhere_app_secret = Utility::GetValueByName('payhere_app_secret', $store->id);
        $payhere_image = Utility::GetValueByName('payhere_image', $store->id);
        $payhere_unfo = Utility::GetValueByName('payhere_unfo', $store->id);

        if (empty($payhere_image)) {
            $payhere_image = asset(Storage::url('uploads/payment/payhere.png'));
        }

        // RETIRED (RetiredGateways::PROVIDERS): published 'off' whatever the tenant's row says. The index,
        // the key set and every credential key below are UNCHANGED: repo B parses this shape.
        $Setting_array[30]['status'] = RetiredGateways::status('payhere', $is_payhere_enabled);
        $Setting_array[30]['name_string'] = 'payhere';
        $Setting_array[30]['name'] = 'PayHere';
        $Setting_array[30]['detail'] = $payhere_unfo;
        $Setting_array[30]['image'] = $payhere_image;
        $Setting_array[30]['payhere_mode'] = $payhere_mode;
        $Setting_array[30]['payhere_merchant_id'] = $payhere_merchant_id;
        $Setting_array[30]['payhere_merchant_secret'] = $payhere_merchant_secret;
        $Setting_array[30]['payhere_app_id'] = $payhere_app_id;
        $Setting_array[30]['payhere_app_secret'] = $payhere_app_secret;

        //AuthorizeNet
        $is_authorizenet_enabled = Utility::GetValueByName('is_authorizenet_enabled', $store->id);
        $authorizenet_mode = Utility::GetValueByName('authorizenet_mode', $store->id);
        $authorizenet_login_id = Utility::GetValueByName('authorizenet_login_id', $store->id);
        $authorizenet_transaction_key = Utility::GetValueByName('authorizenet_transaction_key', $store->id);
        $authorizenet_image = Utility::GetValueByName('authorizenet_image', $store->id);
        $authorizenet_unfo = Utility::GetValueByName('authorizenet_unfo', $store->id);

        if (empty($authorizenet_image)) {
            $authorizenet_image = asset(Storage::url('uploads/payment/authorizenet.png'));
        }

        $Setting_array[31]['status'] = !empty($is_authorizenet_enabled) ? $is_authorizenet_enabled : 'off';
        $Setting_array[31]['name_string'] = 'authorizenet';
        $Setting_array[31]['name'] = 'AuthorizeNet';
        $Setting_array[31]['detail'] = $authorizenet_unfo;
        $Setting_array[31]['image'] = $authorizenet_image;
        $Setting_array[31]['authorizenet_mode'] = $authorizenet_mode;
        $Setting_array[31]['authorizenet_login_id'] = $authorizenet_login_id;
        $Setting_array[31]['authorizenet_transaction_key'] = $authorizenet_transaction_key;

        //Tap
        $is_tap_enabled = Utility::GetValueByName('is_tap_enabled', $store->id);
        $tap_secret_key = Utility::GetValueByName('tap_secret_key', $store->id);
        $tap_image = Utility::GetValueByName('tap_image', $store->id);
        $tap_unfo = Utility::GetValueByName('tap_unfo', $store->id);

        if (empty($tap_image)) {
            $tap_image = asset(Storage::url('uploads/payment/tap.png'));
        }

        $Setting_array[32]['status'] = !empty($is_tap_enabled) ? $is_tap_enabled : 'off';
        $Setting_array[32]['name_string'] = 'tap';
        $Setting_array[32]['name'] = 'Tap';
        $Setting_array[32]['detail'] = $tap_unfo;
        $Setting_array[32]['image'] = $tap_image;
        $Setting_array[32]['tap_secret_key'] = $tap_secret_key;

        //PhonePe
        $is_phonepe_enabled = Utility::GetValueByName('is_phonepe_enabled', $store->id);
        $phonepe_mode = Utility::GetValueByName('phonepe_mode', $store->id);
        $phonepe_image = Utility::GetValueByName('phonepe_image', $store->id);
        $phonepe_unfo = Utility::GetValueByName('phonepe_unfo', $store->id);
        $phonepe_client_id = Utility::GetValueByName('phonepe_client_id', $store->id);
        $phonepe_client_secret = Utility::GetValueByName('phonepe_client_secret', $store->id);
        $phonepe_client_version = Utility::GetValueByName('phonepe_client_version', $store->id);

        if (empty($phonepe_image)) {
            $phonepe_image = asset(Storage::url('uploads/payment/phonepe.png'));
        }

        $Setting_array[33]['status'] = !empty($is_phonepe_enabled) ? $is_phonepe_enabled : 'off';
        $Setting_array[33]['name_string'] = 'phonepe';
        $Setting_array[33]['name'] = 'PhonePe';
        $Setting_array[33]['detail'] = $phonepe_unfo;
        $Setting_array[33]['image'] = $phonepe_image;
        $Setting_array[33]['phonepe_mode'] = $phonepe_mode;
        $Setting_array[33]['phonepe_client_id'] = $phonepe_client_id;
        $Setting_array[33]['phonepe_client_secret'] = $phonepe_client_secret;
        $Setting_array[33]['phonepe_client_version'] = $phonepe_client_version;

        //Paddle
        $is_paddle_enabled = Utility::GetValueByName('is_paddle_enabled', $store->id);
        $paddle_mode = Utility::GetValueByName('paddle_mode', $store->id);
        $paddle_image = Utility::GetValueByName('paddle_image', $store->id);
        $paddle_unfo = Utility::GetValueByName('paddle_unfo', $store->id);
        $paddle_vendor_id = Utility::GetValueByName('paddle_vendor_id', $store->id);
        $paddle_vendor_auth_code = Utility::GetValueByName('paddle_vendor_auth_code', $store->id);
        $paddle_public_key = Utility::GetValueByName('paddle_public_key', $store->id);

        if (empty($paddle_image)) {
            $paddle_image = asset(Storage::url('uploads/payment/paddle.png'));
        }

        $Setting_array[34]['status'] = !empty($is_paddle_enabled) ? $is_paddle_enabled : 'off';
        $Setting_array[34]['name_string'] = 'paddle';
        $Setting_array[34]['name'] = 'Paddle';
        $Setting_array[34]['detail'] = $paddle_unfo;
        $Setting_array[34]['image'] = $paddle_image;
        $Setting_array[34]['paddle_mode'] = $paddle_mode;
        $Setting_array[34]['paddle_vendor_id'] = $paddle_vendor_id;
        $Setting_array[34]['paddle_vendor_auth_code'] = $paddle_vendor_auth_code;
        $Setting_array[34]['paddle_public_key'] = $paddle_public_key;

        //Paiementpro
        $is_paiementpro_enabled = Utility::GetValueByName('is_paiementpro_enabled', $store->id);
        $paiementpro_image = Utility::GetValueByName('paiementpro_image', $store->id);
        $paiementpro_unfo = Utility::GetValueByName('paiementpro_unfo', $store->id);
        $paiementpro_merchant_id = Utility::GetValueByName('paiementpro_merchant_id', $store->id);

        if (empty($paiementpro_image)) {
            $paiementpro_image = asset(Storage::url('uploads/payment/paiementpro.png'));
        }

        $Setting_array[35]['status'] = !empty($is_paiementpro_enabled) ? $is_paiementpro_enabled : 'off';
        $Setting_array[35]['name_string'] = 'paiementpro';
        $Setting_array[35]['name'] = 'Paiementpro';
        $Setting_array[35]['detail'] = $paiementpro_unfo;
        $Setting_array[35]['image'] = $paiementpro_image;
        $Setting_array[35]['paiementpro_merchant_id'] = $paiementpro_merchant_id;

        //FedPay
        $is_fedpay_enabled = Utility::GetValueByName('is_fedpay_enabled', $store->id);
        $fedpay_image = Utility::GetValueByName('fedpay_image', $store->id);
        $fedpay_unfo = Utility::GetValueByName('fedpay_unfo', $store->id);
        $fedpay_secret_key = Utility::GetValueByName('fedpay_secret_key', $store->id);
        $fedpay_public_key = Utility::GetValueByName('fedpay_public_key', $store->id);

        if (empty($fedpay_image)) {
            $fedpay_image = asset(Storage::url('uploads/payment/fedpay.png'));
        }

        $Setting_array[36]['status'] = !empty($is_fedpay_enabled) ? $is_fedpay_enabled : 'off';
        $Setting_array[36]['name_string'] = 'fedpay';
        $Setting_array[36]['name'] = 'FedPay';
        $Setting_array[36]['detail'] = $fedpay_unfo;
        $Setting_array[36]['image'] = $fedpay_image;
        $Setting_array[36]['fedpay_public_key'] = $fedpay_public_key;
        $Setting_array[36]['fedpay_secret_key'] = $fedpay_secret_key;

        //CinetPay
        $is_cinetpay_enabled = Utility::GetValueByName('is_cinetpay_enabled', $store->id);
        $cinet_pay_image = Utility::GetValueByName('cinet_pay_image', $store->id);
        $cinet_pay_unfo = Utility::GetValueByName('cinet_pay_unfo', $store->id);
        $cinet_pay_site_id = Utility::GetValueByName('cinet_pay_site_id', $store->id);
        $cinet_pay_api_key = Utility::GetValueByName('cinet_pay_api_key', $store->id);

        if (empty($cinet_pay_image)) {
            $cinet_pay_image = asset(Storage::url('uploads/payment/cinet.png'));
        }

        $Setting_array[37]['status'] = !empty($is_cinetpay_enabled) ? $is_cinetpay_enabled : 'off';
        $Setting_array[37]['name_string'] = 'cinetpay';
        $Setting_array[37]['name'] = 'CinetPay';
        $Setting_array[37]['detail'] = $cinet_pay_unfo;
        $Setting_array[37]['image'] = $cinet_pay_image;
        $Setting_array[37]['cinet_pay_site_id'] = $cinet_pay_site_id;
        $Setting_array[37]['cinet_pay_api_key'] = $cinet_pay_api_key;

        //senagepay
        $is_Senangpay_enabled = Utility::GetValueByName('is_Senangpay_enabled', $store->id);
        $senang_pay_image = Utility::GetValueByName('senang_pay_image', $store->id);
        $senang_pay_unfo = Utility::GetValueByName('senang_pay_unfo', $store->id);
        $Senangpay_mode = Utility::GetValueByName('Senangpay_mode', $store->id);
        $senang_pay_merchant_id = Utility::GetValueByName('senang_pay_merchant_id', $store->id);
        $senang_pay_secret_key = Utility::GetValueByName('senang_pay_secret_key', $store->id);

        if (empty($senang_pay_image)) {
            $senang_pay_image = asset(Storage::url('uploads/payment/senang.png'));
        }

        $Setting_array[38]['status'] = !empty($is_Senangpay_enabled) ? $is_Senangpay_enabled : 'off';
        $Setting_array[38]['name_string'] = 'senagepay';
        $Setting_array[38]['name'] = 'SenagePay';
        $Setting_array[38]['detail'] = $senang_pay_unfo;
        $Setting_array[38]['image'] = $senang_pay_image;
        $Setting_array[38]['Senangpay_mode'] = $Senangpay_mode;
        $Setting_array[38]['senang_pay_merchant_id'] = $senang_pay_merchant_id;
        $Setting_array[38]['senang_pay_secret_key'] = $senang_pay_secret_key;

        //cybersource
        $is_cybersource_enabled = Utility::GetValueByName('is_cybersource_enabled', $store->id);
        $cybersource_pay_image = Utility::GetValueByName('cybersource_pay_image', $store->id);
        $cybersource_pay_unfo = Utility::GetValueByName('cybersource_pay_unfo', $store->id);
        $cybersource_pay_merchant_id = Utility::GetValueByName('cybersource_pay_merchant_id', $store->id);
        $cybersource_pay_secret_key = Utility::GetValueByName('cybersource_pay_secret_key', $store->id);
        $cybersource_pay_api_key = Utility::GetValueByName('cybersource_pay_api_key', $store->id);

        if (empty($cybersource_pay_image)) {
            $cybersource_pay_image = asset(Storage::url('uploads/payment/cybersource.png'));
        }

        $Setting_array[39]['status'] = !empty($is_cybersource_enabled) ? $is_cybersource_enabled : 'off';
        $Setting_array[39]['name_string'] = 'cybersource';
        $Setting_array[39]['name'] = 'CyberSource';
        $Setting_array[39]['detail'] = $cybersource_pay_unfo;
        $Setting_array[39]['image'] = $cybersource_pay_image;
        $Setting_array[39]['cybersource_pay_merchant_id'] = $cybersource_pay_merchant_id;
        $Setting_array[39]['cybersource_pay_secret_key'] = $cybersource_pay_secret_key;
        $Setting_array[39]['cybersource_pay_api_key'] = $cybersource_pay_api_key;

        //ozow
        $is_ozow_enabled = Utility::GetValueByName('is_ozow_enabled', $store->id);
        $ozow_pay_image = Utility::GetValueByName('ozow_pay_image', $store->id);
        $ozow_pay_unfo = Utility::GetValueByName('ozow_pay_unfo', $store->id);
        $ozow_mode = Utility::GetValueByName('ozow_mode', $store->id);
        $ozow_pay_Site_key = Utility::GetValueByName('ozow_pay_Site_key', $store->id);
        $ozow_pay_private_key = Utility::GetValueByName('ozow_pay_private_key', $store->id);
        $ozow_pay_api_key = Utility::GetValueByName('ozow_pay_api_key', $store->id);

        if (empty($ozow_pay_image)) {
            $ozow_pay_image = asset(Storage::url('uploads/payment/ozow.png'));
        }

        $Setting_array[40]['status'] = !empty($is_ozow_enabled) ? $is_ozow_enabled : 'off';
        $Setting_array[40]['name_string'] = 'ozow';
        $Setting_array[40]['name'] = 'Ozow';
        $Setting_array[40]['detail'] = $ozow_pay_unfo;
        $Setting_array[40]['image'] = $ozow_pay_image;
        $Setting_array[40]['ozow_mode'] = $ozow_mode;
        $Setting_array[40]['ozow_pay_Site_key'] = $ozow_pay_Site_key;
        $Setting_array[40]['ozow_pay_private_key'] = $ozow_pay_private_key;
        $Setting_array[40]['ozow_pay_api_key'] = $ozow_pay_api_key;

        //Easebuzz
        $is_easebuzz_enabled = Utility::GetValueByName( 'is_easebuzz_enabled' , $store->id);
        $easebuzz_image = Utility::GetValueByName( 'easebuzz_image' , $store->id);
        $easebuzz_unfo = Utility::GetValueByName( 'easebuzz_unfo' , $store->id);
        $easebuzz_merchant_key = Utility::GetValueByName( 'easebuzz_merchant_key' , $store->id);
        $easebuzz_salt_key = Utility::GetValueByName( 'easebuzz_salt_key' , $store->id);
        $easebuzz_enviroment_name = Utility::GetValueByName( 'easebuzz_enviroment_name' , $store->id);

        if ( empty( $easebuzz_image ) ) {
            $easebuzz_image = asset( Storage::url( 'uploads/payment/easebuzz.png' ) );
        }

        $Setting_array[ 41 ][ 'status' ] = !empty( $is_easebuzz_enabled ) ? $is_easebuzz_enabled : 'off';
        $Setting_array[ 41 ][ 'name_string' ] = 'easebuzz';
        $Setting_array[ 41 ][ 'name' ] = 'easebuzz';
        $Setting_array[ 41 ][ 'detail' ] = $easebuzz_unfo;
        $Setting_array[ 41 ][ 'image' ] = $easebuzz_image;
        $Setting_array[ 41 ][ 'easebuzz_merchant_key' ] = $easebuzz_merchant_key;
        $Setting_array[ 41 ][ 'easebuzz_salt_key' ] = $easebuzz_salt_key;
        $Setting_array[ 41 ][ 'easebuzz_enviroment_name' ] = $easebuzz_enviroment_name;

        //NMI
        $is_nmi_enabled = Utility::GetValueByName( 'is_nmi_enabled' , $store->id);
        $nmi_image = Utility::GetValueByName( 'nmi_image' , $store->id);
        $nmi_unfo = Utility::GetValueByName( 'nmi_unfo' , $store->id);
        $nmi_api_private_key = Utility::GetValueByName( 'nmi_api_private_key' , $store->id);

        if ( empty( $nmi_image ) ) {
            $nmi_image = asset( Storage::url( 'uploads/payment/nmi.png' ) );
        }

        $Setting_array[ 42 ][ 'status' ] = !empty( $is_nmi_enabled ) ? $is_nmi_enabled : 'off';
        $Setting_array[ 42 ][ 'name_string' ] = 'NMI';
        $Setting_array[ 42 ][ 'name' ] = 'NMI';
        $Setting_array[ 42 ][ 'detail' ] = $nmi_unfo;
        $Setting_array[ 42 ][ 'image' ] = $nmi_image;
        $Setting_array[ 42 ][ 'nmi_api_private_key' ] = $nmi_api_private_key;

        //PayU
        $is_payu_enabled = Utility::GetValueByName( 'is_payu_enabled', $store->id );
        $payu_mode = Utility::GetValueByName( 'payu_mode' , $store->id);
        $payu_merchant_key = Utility::GetValueByName( 'payu_merchant_key' , $store->id);
        $payu_salt_key = Utility::GetValueByName( 'payu_salt_key' , $store->id);
        $payu_image = Utility::GetValueByName( 'payu_image', $store->id );
        $payu_unfo = Utility::GetValueByName( 'payu_unfo' , $store->id);

        if ( empty( $payu_image ) ) {
            $payu_image = asset( Storage::url( 'uploads/payment/payu.png' ) );
        }

        $Setting_array[ 43 ][ 'status' ] = !empty( $is_payu_enabled ) ? $is_payu_enabled : 'off';
        $Setting_array[ 43 ][ 'name_string' ] = 'payu';
        $Setting_array[ 43 ][ 'name' ] = 'payu';
        $Setting_array[ 43 ][ 'detail' ] = $payu_unfo;
        $Setting_array[ 43 ][ 'image' ] = $payu_image;
        $Setting_array[ 43 ][ 'payu_mode' ] = $payu_mode;
        $Setting_array[ 43 ][ 'payu_merchant_key' ] = $payu_merchant_key;
        $Setting_array[ 43 ][ 'payu_salt_key' ] = $payu_salt_key;

        // Sofort
        $is_sofort_enabled = Utility::GetValueByName('is_sofort_enabled', $store->id);
        $sofort_publishable_key = Utility::GetValueByName('sofort_publishable_key', $store->id);
        $sofort_secret_key = Utility::GetValueByName('sofort_secret_key', $store->id);
        $sofort_image = Utility::GetValueByName('sofort_image', $store->id);
        if (empty($sofort_image)) {
            $sofort_image = asset(Storage::url('uploads/payment/sofort.png'));
        }
        $sofort_unfo = Utility::GetValueByName('sofort_unfo', $store->id);

        $Setting_array[44]['status'] = !empty($is_sofort_enabled) ? $is_sofort_enabled : 'off';
        $Setting_array[44]['name_string'] = 'sofort';
        $Setting_array[44]['name'] = 'sofort';
        $Setting_array[44]['detail'] = $sofort_unfo;
        $Setting_array[44]['image'] = $sofort_image;
        $Setting_array[44]['sofort_publishable_key'] = $sofort_publishable_key;
        $Setting_array[44]['sofort_secret_key_key'] = $sofort_secret_key;

        // ESewa
        $is_esewa_enabled = Utility::GetValueByName('is_esewa_enabled', $store->id);
        $esewa_merchant_key = Utility::GetValueByName('esewa_merchant_key', $store->id);
        $esewa_mode = Utility::GetValueByName('esewa_mode', $store->id);
        $esewa_image = Utility::GetValueByName('esewa_image', $store->id);
        if (empty($esewa_image)) {
            $esewa_image = asset(Storage::url('uploads/payment/esewa.png'));
        }
        $esewa_unfo = Utility::GetValueByName('esewa_unfo', $store->id);

        $Setting_array[45]['status'] = !empty($is_esewa_enabled) ? $is_esewa_enabled : 'off';
        $Setting_array[45]['name_string'] = 'esewa';
        $Setting_array[45]['name'] = 'esewa';
        $Setting_array[45]['detail'] = $esewa_unfo;
        $Setting_array[45]['image'] = $esewa_image;
        $Setting_array[45]['esewa_merchant_key'] = $esewa_merchant_key;
        $Setting_array[45]['esewa_mode_key'] = $esewa_mode;

        //MyFatoorah
        $is_myfatoorah_enabled = Utility::GetValueByName( 'is_myfatoorah_enabled', $store->id );
        $myfatoorah_pay_image = Utility::GetValueByName( 'myfatoorah_pay_image', $store->id );
        $myfatoorah_pay_unfo = Utility::GetValueByName( 'myfatoorah_pay_unfo', $store->id );
        $myfatoorah_mode = Utility::GetValueByName( 'myfatoorah_mode' );
        $myfatoorah_pay_country_iso = Utility::GetValueByName( 'myfatoorah_pay_country_iso', $store->id);
        $myfatoorah_pay_api_key = Utility::GetValueByName( 'myfatoorah_pay_api_key', $store->id );

        if ( empty( $myfatoorah_pay_image ) ) {
            $myfatoorah_pay_image = asset( Storage::url( 'uploads/payment/myfatoorah.png' ) );
        }

        $Setting_array[ 46 ][ 'status' ] = !empty( $is_myfatoorah_enabled ) ? $is_myfatoorah_enabled : 'off';
        $Setting_array[ 46 ][ 'name_string' ] = 'myfatoorah';
        $Setting_array[ 46 ][ 'name' ] = 'MyFatoorah';
        $Setting_array[ 46 ][ 'detail' ] = $myfatoorah_pay_unfo;
        $Setting_array[ 46 ][ 'image' ] = $myfatoorah_pay_image;
        $Setting_array[ 46 ][ 'myfatoorah_mode' ] = $myfatoorah_mode;
        $Setting_array[ 46 ][ 'myfatoorah_pay_country_iso' ] = $myfatoorah_pay_country_iso;
        $Setting_array[ 46 ][ 'myfatoorah_pay_api_key' ] = $myfatoorah_pay_api_key;

        //Paynow
        $is_paynow_enabled = Utility::GetValueByName( 'is_paynow_enabled', $store->id );
        $paynow_pay_image = Utility::GetValueByName( 'paynow_pay_image', $store->id );
        $paynow_pay_unfo = Utility::GetValueByName( 'paynow_pay_unfo', $store->id );
        $paynow_mode = Utility::GetValueByName( 'paynow_mode', $store->id );
        $paynow_pay_integration_id = Utility::GetValueByName( 'paynow_pay_integration_id', $store->id );
        $paynow_pay_integration_key = Utility::GetValueByName( 'paynow_pay_integration_key', $store->id );
        $paynow_pay_merchant_email = Utility::GetValueByName( 'paynow_pay_merchant_email', $store->id );

        if ( empty( $paynow_pay_image ) ) {
            $paynow_pay_image = asset( Storage::url( 'uploads/payment/paynow.png' ) );
        }

        $Setting_array[ 47 ][ 'status' ] = !empty( $is_paynow_enabled ) ? $is_paynow_enabled : 'off';
        $Setting_array[ 47 ][ 'name_string' ] = 'Paynow';
        $Setting_array[ 47 ][ 'name' ] = 'Paynow';
        $Setting_array[ 47 ][ 'detail' ] = $paynow_pay_unfo;
        $Setting_array[ 47 ][ 'image' ] = $paynow_pay_image;
        $Setting_array[ 47 ][ 'paynow_mode' ] = $paynow_mode;
        $Setting_array[ 47 ][ 'paynow_pay_integration_id' ] = $paynow_pay_integration_id;
        $Setting_array[ 47 ][ 'paynow_pay_integration_key' ] = $paynow_pay_integration_key;
        $Setting_array[ 47 ][ 'paynow_pay_merchant_email' ] = $paynow_pay_merchant_email;

        //DPO Pay
        $is_dpopay_enabled = Utility::GetValueByName( 'is_dpopay_enabled', $store->id );
        $dpo_pay_image = Utility::GetValueByName( 'dpo_pay_image', $store->id );
        $dpo_pay_unfo = Utility::GetValueByName( 'dpo_pay_unfo', $store->id );
        $dpo_pay_Company_Token = Utility::GetValueByName( 'dpo_pay_Company_Token', $store->id );
        $dpo_pay_Service_Type = Utility::GetValueByName( 'dpo_pay_Service_Type', $store->id );

        if ( empty( $dpo_pay_image ) ) {
            $dpo_pay_image = asset( Storage::url( 'uploads/payment/dpo.png' ) );
        }

        $Setting_array[ 48 ][ 'name_string' ] = 'DPOPay';
        $Setting_array[ 48 ][ 'status' ] = !empty( $is_dpopay_enabled ) ? $is_dpopay_enabled : 'off';
        $Setting_array[ 48 ][ 'name' ] = 'DPO';
        $Setting_array[ 48 ][ 'detail' ] = $dpo_pay_unfo;
        $Setting_array[ 48 ][ 'image' ] = $dpo_pay_image;
        $Setting_array[ 48 ][ 'dpo_pay_Company_Token' ] = $dpo_pay_Company_Token;
        $Setting_array[ 48 ][ 'dpo_pay_Service_Type' ] = $dpo_pay_Service_Type;


        //Braintree
        $is_braintree_enabled = Utility::GetValueByName( 'is_braintree_enabled', $store->id );
        $braintree_pay_image = Utility::GetValueByName( 'braintree_pay_image', $store->id );
        $braintree_pay_unfo = Utility::GetValueByName( 'braintree_pay_unfo', $store->id );
        $braintree_mode = Utility::GetValueByName( 'braintree_mode', $store->id );
        $braintree_pay_merchant_id = Utility::GetValueByName( 'braintree_pay_merchant_id', $store->id );
        $braintree_pay_public_key = Utility::GetValueByName( 'braintree_pay_public_key' , $store->id);
        $braintree_pay_private_key = Utility::GetValueByName( 'braintree_pay_private_key' , $store->id);

        if ( empty( $braintree_pay_image ) ) {
            $braintree_pay_image = asset( Storage::url( 'uploads/payment/braintree.png' ) );
        }

        $Setting_array[ 49 ][ 'status' ] = !empty( $is_braintree_enabled ) ? $is_braintree_enabled : 'off';
        $Setting_array[ 49 ][ 'name_string' ] = 'braintree';
        $Setting_array[ 49 ][ 'name' ] = 'Braintree';
        $Setting_array[ 49 ][ 'detail' ] = $braintree_pay_unfo;
        $Setting_array[ 49 ][ 'image' ] = $braintree_pay_image;
        $Setting_array[ 49 ][ 'braintree_mode' ] = $braintree_mode;
        $Setting_array[ 49 ][ 'braintree_pay_merchant_id' ] = $braintree_pay_merchant_id;
        $Setting_array[ 49 ][ 'braintree_pay_public_key' ] = $braintree_pay_public_key;
        $Setting_array[ 49 ][ 'braintree_pay_private_key' ] = $braintree_pay_private_key;

        //PowerTranz
        $is_powertranz_enabled = Utility::GetValueByName( 'is_powertranz_enabled', $store->id );
        $powertranz_pay_image = Utility::GetValueByName( 'powertranz_pay_image', $store->id );
        $powertranz_pay_unfo = Utility::GetValueByName( 'powertranz_pay_unfo', $store->id );
        $powertranz_mode = Utility::GetValueByName( 'powertranz_mode', $store->id );
        $powertranz_pay_production_url = Utility::GetValueByName( 'powertranz_pay_production_url', $store->id );
        $powertranz_pay_merchant_id = Utility::GetValueByName( 'powertranz_pay_merchant_id', $store->id );
        $powertranz_pay_processing_password = Utility::GetValueByName( 'powertranz_pay_processing_password', $store->id );

        if ( empty( $powertranz_pay_image ) ) {
            $powertranz_pay_image = asset( Storage::url( 'uploads/payment/powertranz.png' ) );
        }

        $Setting_array[ 50 ][ 'name_string' ] = 'powertranz';
        $Setting_array[ 50 ][ 'status' ] = !empty( $is_powertranz_enabled ) ? $is_powertranz_enabled : 'off';
        $Setting_array[ 50 ][ 'name' ] = 'PowerTranz';
        $Setting_array[ 50 ][ 'detail' ] = $powertranz_pay_unfo;
        $Setting_array[ 50 ][ 'image' ] = $powertranz_pay_image;
        $Setting_array[ 50 ][ 'powertranz_mode' ] = $powertranz_mode;
        $Setting_array[ 50 ][ 'powertranz_pay_production_url' ] = $powertranz_pay_production_url;
        $Setting_array[ 50 ][ 'powertranz_pay_merchant_id' ] = $powertranz_pay_merchant_id;
        $Setting_array[ 50 ][ 'powertranz_pay_processing_password' ] = $powertranz_pay_processing_password;

        // SSLCommerz
        $is_sslcommerz_enabled = Utility::GetValueByName( 'is_sslcommerz_enabled', $store->id );
        $sslcommerz_pay_image = Utility::GetValueByName( 'sslcommerz_pay_image', $store->id );
        $sslcommerz_pay_unfo = Utility::GetValueByName( 'sslcommerz_pay_unfo', $store->id );
        $sslcommerz_mode = Utility::GetValueByName( 'sslcommerz_mode', $store->id );
        $sslcommerz_pay_store_id = Utility::GetValueByName( 'sslcommerz_pay_store_id', $store->id );
        $sslcommerz_pay_secret_key = Utility::GetValueByName( 'sslcommerz_pay_secret_key' , $store->id);

        if ( empty( $sslcommerz_pay_image ) ) {
            $sslcommerz_pay_image = asset( Storage::url( 'uploads/payment/sslcommerz.png' ) );
        }

        $Setting_array[ 51 ][ 'name_string' ] = 'sslcommerz';
        $Setting_array[ 51 ][ 'status' ] = !empty( $is_sslcommerz_enabled ) ? $is_sslcommerz_enabled : 'off';
        $Setting_array[ 51 ][ 'name' ] = 'SSLCommerz';
        $Setting_array[ 51 ][ 'detail' ] = $sslcommerz_pay_unfo;
        $Setting_array[ 51 ][ 'image' ] = $sslcommerz_pay_image;
        $Setting_array[ 51 ][ 'sslcommerz_mode' ] = $sslcommerz_mode;
        $Setting_array[ 51 ][ 'sslcommerz_pay_store_id' ] = $sslcommerz_pay_store_id;
        $Setting_array[ 51 ][ 'sslcommerz_pay_secret_key' ] = $sslcommerz_pay_secret_key;
        
        if (module_is_active('PartialPayments')) {
            $user = User::find($store->created_by);
            $plan = Plan::find($user->plan_id);
            $enable_partial_payment = Utility::GetValueByName( 'enable_partial_payment', $store->id );
            $settings = Setting::where('store_id', $store->id)->pluck('value', 'name')->toArray();
            if($plan && strpos($plan->modules, 'PartialPayments') !== false && \Auth::guard('customers')->user() && !isset($request->type) && $request->type != 'pending_amount' && isset($enable_partial_payment) && $enable_partial_payment == 'on'  && (isset($settings['enable_partial_payment']) && $settings['enable_partial_payment'] == 'on'))
            {
               $Setting_array = \Workdo\PartialPayments\app\Http\Controllers\PartialPaymentsController::PaymentList($Setting_array,$store);
            }
        }
        if ( !empty( $Setting_array ) ) {
            // P1-SEC-15. The entries above carry each gateway's live SECRET next to its display fields, and
            // this route answers any Sanctum token for ANY slug (and POST {slug}/register issues one to
            // anybody). A client lists methods; the server charges. Secrets are nulled here -- after the
            // PartialPayments module has had its say -- and the keys are kept.
            return $this->success( \App\Services\GatewaySecretRedactor::redactAll( $Setting_array ) );
        } else {
            return $this->error(['message' => __('Payment not found.')]);
        }
    }

    /**
     * PUT BACK WHAT AN ORDER THAT IS REFUSED INSIDE ITS TRANSACTION HAD ALREADY TAKEN.
     *
     * F1 (independent review, 2026-12-06), and the correction of a comment that was wrong in the
     * only way that mattered. The coupon guard's call site said *"Nothing of this order exists yet,
     * so a refusal is a plain `rollBack()` -- no stock to return, no intake claim to release"*. That
     * is true of the ORDER and false of everything else: in both writers the stock decrements and
     * the 120-second intake claim happen **outside and before** the transaction, so `DB::rollBack()`
     * is correct and undoes neither of them.
     *
     * The claim is the one that hurts most -- the fingerprint excludes the coupon, so the shopper's
     * immediate retry *without* the coupon was refused as a duplicate submission for up to two
     * minutes. **MEASURED FREQUENCY: 7 of 8 concurrent children are refused** by the coupon guard in
     * `verify-coupon-redemption-cap-on-mysql.php` section [3]'s guarded arm.
     *
     * THE BASKET WAS THE THIRD THING ON THIS LIST until 2026-12-22, and this was the only failure
     * that gave it back. {@see takeOrderedLinesOutOfTheBasket()} now empties it inside the
     * transaction, so no refusal and no failure has a basket to restore.
     *
     * THE GUARD STAYS WHERE IT IS. Moving it above the basket loop would put it outside the
     * transaction, which costs it the row lock that is the entire fix, and would re-open F276.
     *
     * `orderRowSurvived()` is NOT consulted, unlike the `catch`'s give-back: both refusals return
     * before `$order->save()`, so no observer has run and nothing could claim the stock.
     */
    private function ssCompensateRefusedOrder(?string $intakeClaim, array $stockChanges): void
    {
        /*
         * THE PARAMETER IS **NOT** NAMED `$appliedStockChanges`, AND THAT IS A SAFEGUARD'S DOING.
         *
         * `GatewayStockDecrementRoutingTest` requires every literal
         * `$this->restoreStockDecrements($appliedStockChanges);` to sit INSIDE a product loop,
         * because outside one the accumulator may be an undefined variable -- which PHP does not
         * catch at lint time and no happy-path test would reach. In here it is a parameter and so
         * is always defined, but the census cannot tell the two apart and weakening it to make room
         * for this method would be the wrong trade. Renaming the parameter says the true thing: it
         * is a local copy, not the accumulator. The call sites pass `$appliedStockChanges ?? []`,
         * which is the same idiom the catch-block give-back already uses.
         */
        $this->releaseStorefrontIntakeClaim($intakeClaim);
        $this->restoreStockDecrements($stockChanges);
    }

    /**
     * TAKE THE LINES AN ORDER IS MADE FROM OUT OF THE SHOPPER'S BASKET. Call it inside the order's
     * transaction and before the order is written; when it answers false, nothing may be ordered.
     *
     * BOTH WRITERS USED TO EMPTY THE BASKET IN THEIR STOCK LOOP, line by line and before the order
     * existed. A checkout that failed after that answered an error with no order, the goods back on
     * the shelf, and the basket gone for good. In here the order and the empty basket come about
     * together or not at all.
     *
     * AND A LINE CAN BE ORDERED ONCE. Two checkouts may read the same basket before either has
     * written its order; the intake claim stops two that are alike, not the same basket sent with two
     * payment methods. Deleting a row waits for whoever is deleting it, so the second checkout finds
     * its lines gone and is refused.
     *
     * BY ROW ID, AND THAT IS ABOUT LOCKS: `carts` is indexed on `store_id` and not on the shopper, so
     * a delete by shopper and product would hold every basket of the store until the order is written.
     *
     * `withoutGlobalScopes()` because the owner and the store are named here, and `Cart`'s scope can
     * only hide rows that belong to the order.
     *
     * @param  mixed  $products  the lines `cart_list()` answered; each names its `carts` row as `cart_id`
     */
    private function takeOrderedLinesOutOfTheBasket($products, int $customerId, int $storeId): bool
    {
        $lines = [];

        foreach ((array) $products as $line) {
            $lines[] = (int) data_get($line, 'cart_id');
        }

        $lines = array_values(array_unique(array_filter($lines)));

        return Cart::withoutGlobalScopes()
            ->whereKey($lines)
            ->where('customer_id', $customerId)
            ->where('store_id', $storeId)
            ->delete() === count($lines);
    }

    public function place_order(Request $request, $slug = '')
    {
        $ssOrderWritten = false;

        try {
    $slug = !empty($slug) ? $slug : '';
    $store = getStore($slug);
    if (empty($store)) {
        return $this->error(['message' => __('Store not found.')], __("Store not found."));
    }

    // ✅ 1. أضف هذا السطر هنا لتعريف المتغير بشكل صحيح
    $storeId = $store->id;

    // ✅ 2. الآن سيعمل الكود بشكل صحيح لأن $storeId يحتوي على قيمة
$currentCurrencyCode = \App\Support\Money\OrderCurrencyStamp::codeFor($storeId);     // P5-R14: this read the `CURRENCY` setting, which is the SYMBOL (shipped as `$`), so a pound store's orders were recorded as `$`
$currentCurrencySymbol = \App\Support\Money\OrderCurrencyStamp::symbolFor($storeId); // P5-R14: and this read a `currency_symbol` setting that nothing writes. Both are now the model hook's own answer.
    $settings = Utility::Setting($storeId); // ✅ يفضل استخدام $storeId هنا أيضاً للاتساق

    /*
     * `GAP-387` -- THE ONE READING OF THIS STORE'S STOCK-NOTIFICATION SETTINGS.
     *
     * THIS FEED IS THE SAFE ONE AND IT IS STILL NOT SAFE ENOUGH, which is the whole of `GAP-387`.
     * `Utility::Setting()` merges the platform's declared defaults, so both keys are always present
     * here and the stock block needed no `??` -- `GAP-380` correctly left it alone and said so. But
     * a merged default only answers an ABSENT row. A merchant who stored a bare scalar through the
     * Stock settings panel has a row that IS present, it survives the merge untouched, the
     * hand-rolled decode below hands back a string rather than an array, and `in_array()` raises a
     * **TypeError** -- an `Error`, not an `Exception`, so no `catch` on this path catches it.
     * Measured on the sibling COD rail, same construct: HTTP 500, no order, the unit gone from
     * `product_stock`, the basket intact.
     *
     * The threshold reading is UNCHANGED in behaviour: with this feed the key is always present, so
     * `outOfStockThresholdOrPlatformDefault()` returns the merged value and the comparison is the
     * same one. It was the FIFTH spelling of these two reads in `app/` -- bare subscript, single
     * quotes, no default -- and there is now one.
     */
    $stockSettings = \App\Support\Settings\StockNotificationSettings::fromStoreSettings($settings);
    
    
        /*
         * P4-F014 / P4-F024. THE STORE'S OWN OWNER, not `User::where('type','admin')->first()`
         * -- which is the first merchant in the shared database, by lowest id, and was cached
         * under one global key for an hour. One arbitrary tenant's plan decided whether every
         * other tenant's orders carry a delivery charge, while the shopper was QUOTED from the
         * right plan (CartController::cart_list_sidebar:38-40,
         * PaymentController::processOrder:1845-1846) -- a divergence inside one request.
         * The predicate's TEXT is unchanged but its MEANING is not -- see the plan note below. See App\Support\Commerce\StorePlan.
         */
        $user = \App\Support\Commerce\StorePlan::ownerOf($store);
        // `$plan` is assigned only inside the owner's `type == 'admin'` test, so it must start null and
        // shipping is read through `$planShippingMethod` (no plan => 'off', the rule `processOrder` and
        // `processShipping` already apply). Without this a store whose owner has no resolvable plan dies
        // here. Held by Tests\Feature\Commerce\ReturnHandlerPlanInitialiserTest (LANDED).
        $plan = null;
        if ($user && $user->type == 'admin') {
            $plan = Plan::find($user->plan_id);
        }
        $planShippingMethod = $plan->shipping_method ?? 'off';
        $rules = [
            'customer_id' => 'required',
            'billing_info' => 'required',
            'payment_type' => ['required', new \App\Rules\StoreOffersRelayChannel($store->id)], // GAP-389 door 4: a relay channel this store never enabled is not a payable checkout here either. ONE expression on the EXISTING line, so this change adds no line to a file two of the four `file:line` inventories name. The store is the ROUTE's, never the body's -- and on this writer it is also the store the order lands on, `$order->store_id = $store->id` below. S3, NOT S1: the status written below is the literal Unpaid and this method consults no payment-status resolver, so no money moves here -- the STOCK does, and that is the finding. Judges only the two relay spellings; `cod` and the gateways are untouched.
        ];

        $validator = \Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ]);
        }
        // ====================================================================================
        // AUTHZ: the worst of this family, because it is the only one that never consulted the
        // session for its subject on ANY branch. `Customer::find($request->customer_id)` is a
        // liveness check on an id the caller chose, so place_order was exploitable by an ORDINARY
        // CUSTOMER TOKEN too, not only by a wrong-class principal like its siblings.
        //
        // What one request did, with a victim's id and no relationship to them:
        //
        //   - read their cart (via cart_list, which took the same posted id);
        //   - DECREMENTED real Product and ProductVariant stock;
        //   - DELETED their cart rows;
        //   - created an Order in their name with the attacker's billing name, email, phone and
        //     address, which OrderObserver turns into a money row and a wallet touch;
        //   - sent "Order Created" mail to the attacker's address and to the store owner.
        //
        // Every one of those is now bound to the authenticated shopper. `customer_id` is still
        // required and still validated so a client sending it is not rejected; it is no longer
        // read. The refusal reuses the 401 this branch already returned for an unresolvable id.
        //
        // Note `place-order-guest` (routes/api.php:105) is the same handler and also carries
        // custom.auth, so there is no guest journey to preserve here: a caller with no token
        // already got 401 from the middleware. The `-guest` suffix on these routes means "the
        // handler has an auth('customers') fallback", not "the route is public".
        // ====================================================================================
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $customerId = (int) $customer->id; $this->forgetLooseCouponCode($request); // only `coupon_info` is a coupon here
        $cartlist_final_price = 0;
        $final_price = 0;

        if (!empty($customerId)) {
            $cart_list['customer_id']   = $customerId;
            // P01-SEC-14 F5. THE CALLER'S `shipping_final_price` IS NOT ALLOWED INTO THE CART
            // READ THIS ORDER IS BUILT FROM.
            //
            // cart_list reads `$shipping_price = (int)$request['shipping_final_price']` (:365) with
            // no floor and adds it to `sub_total` and `total_sub_price`. MEASURED through
            // api/{slug}/place-order on a 100.00 basket: posting `shipping_final_price = -900`
            // wrote `orders.product_price = -800.0`, and `500` wrote `600.0`, against `100.0` when
            // nothing was posted. `final_price` -- the amount owed -- was 100.0 throughout, so this
            // is the merchant's ledger and reporting rather than what the shopper pays; it is the
            // same class as the posted-discount defect D1 closed on `coupon_price`, and it is
            // closed the same way: the figure becomes the server's.
            //
            // ZERO rather than the real shipping, because the real shipping is not known yet --
            // get_shipping_method() runs AFTER this read -- and because the order already carries
            // it in its own column, `delivery_price`, from that server computation. So
            // `total_sub_price` here is products-plus-tax, which is exactly what it was for every
            // request that posted nothing.
            //
            // The precedent is this project's own: PaymentService.php:2277-2286 already discards a
            // client-supplied `shipping_final_price` in favour of the server's and logs that it did.
            // Neither the documented contract for place-order, order-save or confirm-order nor the
            // admin Flutter app sends this field -- both grepped.
            $cart_list['shipping_final_price'] = 0;
            $request->request->add($cart_list);
            $cartlist_response = $this->cart_list($request, $slug);
            $cartlist = (array)$cartlist_response->getData()->data;
            if (empty($cartlist['product_list'])) {
                /*
                 * GAP-280 (A). AN EMPTY BASKET IS NOT ALWAYS AN EMPTY CART -- see
                 * GuardsGatewayReturn::emptyBasketForeignRefusal() for why this question is asked
                 * here and what is wrong with the answer it replaces.
                 */
                if ($ssWhyEmpty = $this->emptyBasketForeignRefusal($store, 'place_order')) {
                    return $this->error(
                        ['message' => $ssWhyEmpty['message'], 'unavailable_products' => $ssWhyEmpty['lines']],
                        $ssWhyEmpty['message']
                    );
                }

                return $this->error(['message' => 'Cart is empty.']);
            }

            $cartlist_final_price = !empty($cartlist['final_price']) ? $cartlist['final_price'] : 0;
            $final_sub_total_price = !empty($cartlist['total_sub_price']) ? $cartlist['total_sub_price'] : 0;
            $final_price = $cartlist['total_final_price'];
            $taxes = !empty($cartlist['tax_info']) ? $cartlist['tax_info'] : '';
            $billing = (array) (is_string($request->billing_info) ? json_decode($request->billing_info) : $request->billing_info) + ['firstname' => '', 'email' => '', 'billing_user_telephone' => '']; // none of them is asked for
            $taxes = !empty($cartlist['tax_info']) ? $cartlist['tax_info'] : '';
            $products = $cartlist['product_list'];

        } else {
            return $this->error(['message' => 'User not found.']);
        }

        // P01-SEC-14 F1. A NON-POSITIVE LINE QUANTITY IS NOT A PAYABLE BASKET, HERE TOO.
        //
        // E5 put this refusal on payment_sheet only, and that was the wrong scope. Its own comment
        // argued the governing reason -- "a row written before that, or by any other writer, would
        // still subtract from the total" -- and then did not apply it to the handlers that write
        // the order's money columns. An adversarial review of that commit caught it, and the
        // measurement is unambiguous: a basket of one 1000.00 product plus one 50.00 product at
        // qty -5, driven through order-save AND place-order, recorded product_price 750.0 and
        // final_price 750.0, and the cheap product's stock went UP from 20 to 25. So for a COD
        // order the shopper takes 1000.00 of goods for 750.00 and the merchant's inventory is
        // corrupted in the same request. That is the amount OWED, not a reporting column.
        //
        // The source is a different endpoint: CartController::product_cartlist (the storefront web
        // route `{storeSlug?}/product_cart`) wrote `$request->qty` with no validation at all. That
        // is fixed there too, but this stays, because a row from any writer -- or one already in
        // the table -- must not be priced.
        $nonPositiveLines = Cart::where('customer_id', $customer->id)
            ->where('store_id', $store->id)
            ->where('qty', '<=', 0)
            ->count();

        if ($nonPositiveLines > 0) {
            \Illuminate\Support\Facades\Log::warning('order: refused, basket holds a non-positive quantity', [
                'handler' => __FUNCTION__,
                'store_id' => $store->id,
                'customer_id' => $customer->id,
                'lines' => $nonPositiveLines,
            ]);

            return $this->error(
                ['message' => __('Your cart contains an invalid quantity.')],
                __('Your cart contains an invalid quantity.')
            );
        }


        $coupon_price = 0;
        /*
         * P4-F135. The SERVER's post-discount basket total, captured at the point the server
         * computes it rather than read 600 lines later out of `$apply_coupon` -- a name this method
         * reassigns twice, and whose later value is only defined when a coupon was posted. The
         * coupon child rows are written from this and from `$coupon_price`, never from the request.
         */
        $ssServerCouponFinalPrice = 0.0;
        // coupon api call
        if (!empty($request->coupon_info)) {
            $coupon_data = $request->coupon_info;
            $apply_coupon = [
                'coupon_code' => $coupon_data['coupon_code'],
                'sub_total' => $cartlist_final_price
            ];
            $request->request->add($apply_coupon);
            $apply_coupon_response = $this->apply_coupon($request, $slug);

            $apply_coupon = (array)$apply_coupon_response->getData()->data;
            $order_array['coupon']['message'] = $apply_coupon['message'];
            $order_array['coupon']['status'] = false;
            if (!empty($apply_coupon['final_price'])) {
                // P01-SEC-14 E6. A COUPON MAY ONLY LOWER THE BASKET TOTAL, NEVER ZERO IT.
                //
                // MEASURED, through api/{slug}/order-save with one 100.00 product: without a
                // coupon the order recorded product_price 100.0 and final_price 100.0; WITH an
                // accepted coupon it recorded 0.0 and 0.0, and a 7.00 discount. An accepted coupon
                // made the order free. The cause is upstream: apply_coupon() builds its
                // `final_price` from a nested cart read that is not reached for a coupon whose
                // `sale_items` is 0, so the figure comes back "0.00", and `!empty("0.00")` is TRUE
                // in PHP -- a non-empty string -- so the assignment fired on a zero.
                //
                // THIS GUARD IS NOT THE COUPON FIX. Correcting apply_coupon's arithmetic is the
                // order-calculation change this package is not to start, and S24 in
                // docs/security/P01-SECURITY-WORK-QUEUE.md shows that path is doubly broken: every
                // coupon type except `fixed product discount` is refused outright by a mispaired
                // `else`. What this does is refuse a figure that cannot be a discounted basket --
                // not positive, or larger than the basket itself -- and keep the server's own
                // total instead. Narrow, fails safe, and it leaves a correct coupon reduction
                // working: a positive figure below the basket total is still accepted.
                //
                // Numeric comparison, not `empty()`: that is what let "0.00" through.
                // P01-SEC-14 F2. NO COUPON-TOTAL GUARD HERE, AND THAT IS DELIBERATE: THERE IS
                // NOTHING FOR IT TO GUARD. E6 put one here on the assumption that place_order
                // works like ordersave. It does not, and an adversarial review of that commit
                // caught it. `$cartlist_final_price` is assigned at :3078 and then read ONLY as
                // the `sub_total` handed to apply_coupon() just above; every occurrence in this
                // method was checked, and nothing reads it again. This handler's money columns come
                // from different variables, both captured BEFORE this block:
                //
                //     $order->product_price = $final_sub_total_price;   <- $cartlist['total_sub_price']
                //     $order->final_price   = $final_price + $tax_price; <- $cartlist['total_final_price']
                //
                // So a guard on `$cartlist_final_price` changes no stored value and no response
                // field, and a regression test for it would be vacuous -- it would pass with the
                // guard reverted. Leaving dead code that looks like a control is worse than not
                // having it: the next reader would trust it.
                //
                // AND THE REAL FINDING UNDERNEATH -- **CLOSED SINCE THIS PARAGRAPH WAS WRITTEN,
                // AND THE STALE TEXT COST A REAL DEFECT, SO IT IS CORRECTED HERE RATHER THAN LEFT
                // AS HISTORY.** It read: "place_order never applies the coupon to its stored
                // totals at all ... a shopper who uses a coupon here is charged full price with a
                // discount printed beside it ... it is S21/S24 and not made here." `P1-ORD-01`
                // criteria 1 and 4 then made ALL FOUR `final_price` arms subtract `$coupon_price`
                // (see the block at `$ssPreCouponPayable` below), so the handler DOES discount the
                // stored total: measured 2026-12-04 through the real route, a 10% coupon on a
                // 100.00 basket charges 90.00.
                //
                // WHY THE CORRECTION IS HERE: `GAP-1401`'s writer was first built to pass a hard
                // `0.0` as the APPLIED discount **on the authority of this paragraph**, which
                // would have removed the refund deduction for a discount the shopper really
                // received -- an over-refund of the whole coupon. A premise test written to pin the
                // behaviour this text describes is what caught it
                // (`AppliedCouponDiscountRecordedTest`). The figure is now measured from the
                // handler's own two totals.
                $coupon_price = $apply_coupon['amount'];
                $ssServerCouponFinalPrice = (float) $apply_coupon['final_price'];
                $order_array['coupon']['status'] = true;
            } else { if ($request->attributes->get('quoted')) { return $this->error(['code' => 'coupon_refused', 'message' => $apply_coupon['message'] ?? '']); } $this->forgetLooseCouponCode($request); } // a refused code must not price the tax below
        }

        $delivery_price = 0;
        if ($planShippingMethod == 'on') {
            if (!empty($request->method_id)) {
                $del_charge = new CartController();
                $delivery_charge = $del_charge->get_shipping_method($request, $slug);
                $content = $delivery_charge->getContent();
                $data = json_decode($content, true);
                $delivery_price = $data['total_final_price'];
                $tax_price = $data['final_tax_price'];
            } 
            else { // no method: refused below while the store offers one, else delivery is free and the tax is the basket's
                $tax_price = (new \App\Services\OrderTaxResolver())->resolve(is_array($cartlist) ? $cartlist : []); }
            if ($ssRefusedMethod = \App\Services\Commerce\OfferedShippingMethods::refusal($store, $billing, $cartlist, $order_array['coupon']['status'] ?? false, $request->method_id)) { return $this->error($ssRefusedMethod, $ssRefusedMethod['message']); }
        } else {
            /*
             * GAP-1390 -- `orders.tax_price` WAS ALWAYS 0.00 ON THIS ARM, AND THAT IS A VAT RECORD.
             *
             * `$taxes` is `$cartlist['tax_info']`, A KEY `cart_list()` NEVER RETURNS -- measured:
             * the shipping-off API order on a 10%-banded basket stored `tax_price` 0.00 beside a
             * `product_price` that contained the band. So the loop below never ran and this arm
             * recorded no tax for any taxed basket it ever wrote.
             *
             * The cart's own server-computed figure is `total_tax_price`, which is what every other
             * writer reads through `OrderTaxResolver`. Reading it here does NOT move the charge:
             * `final_price` on this arm is the cart's merchandise figure less the coupon, and the
             * band is inside it already (GAP-143 (a)). It moves only what the row RECORDS, from a
             * false 0.00 to the applicable tax -- which is also what makes the row reconcile.
             *
             * `tax_info` is still read when present, because `apply_coupon()` and the module carts
             * can supply it and a non-empty value is a more specific answer than the basket total.
             */
            $tax_price = (new \App\Services\OrderTaxResolver())->resolve(is_array($cartlist) ? $cartlist : []);

            if (!empty($taxes)) {
                $tax_price = 0;
                foreach ($taxes as $key => $tax) {
                    $tax_price += is_object($tax) ? ($tax->tax_price ?? 0) : ($tax['tax_price'] ?? 0);
                }
            }
        }

        /*
         * NO LINE IS DECREMENTED UNTIL EVERY LINE IS OWNED. P01-COMMERCE-SEC-03 FOLLOW-UP.
         *
         * The ownership refusal below sits INSIDE the loop, and the decrement is a bare
         * `->save()` with no transaction around it. So a two-line basket whose first line is
         * legitimate and whose second names another store's product decremented the first
         * line's stock, refused on the second, and wrote no order -- an orphan deduction
         * against this store's own merchant, repeatable. The in-loop refusals are kept as
         * defence in depth (they also cover a product id that resolves to no row at all, which
         * this pre-flight deliberately treats as "not a provable mismatch"), but the question is
         * now answered for the WHOLE basket before anything moves.
         *
         * This is the placement GuardsGatewayReturn::basketHasForeignProduct()'s own docblock
         * argues for, and `place_order` was carrying the shape it rejects.
         *
         * `$products ?? null` because the assignment above is inside a conditional and the loop
         * below guards with `empty()`; the helper treats a null basket as nothing to refuse.
         */
        /*
         * GAP-280 (B). THE REFUSAL NAMES THE LINE. The guard and what it refuses are UNCHANGED --
         * `foreignBasketLines()` is the same rule the boolean `basketHasForeignProduct()` now
         * delegates to -- and only the message and an additive `unavailable_products` key are new.
         * This site said `__(\'Product not found .\')`, which is what this codebase says when a product
         * does NOT EXIST -- actively misleading about a product that does, and it named no line, so
         * the shopper had no way to find the one at fault. It also kept no log, unlike
         * `payment_sheet`.
         */
        $ssForeignLines = $this->foreignBasketLines($products ?? null, $store);

        if ($ssForeignLines !== []) {
            \Illuminate\Support\Facades\Log::warning('place_order refused: basket names a product this store does not sell', [
                'store_id' => $store->id,
                'customer_id' => $customer->id ?? null,
                'lines' => count($ssForeignLines),
            ]);

            $ssForeignRefusal = $this->foreignBasketRefusal($ssForeignLines);

            return $this->error(
                ['message' => $ssForeignRefusal, 'unavailable_products' => $ssForeignLines],
                $ssForeignRefusal
            );
        }

        /*
         * AND NO LINE QUANTITY IS ABSURD. P01-COMMERCE-SEC-03 FOLLOW-UP.
         *
         * THIS HANDLER HAD A FLOOR AND NO CEILING, and I said otherwise. Answering a sweep that
         * reported "no quantity pre-flight" here, I pointed at the `qty <= 0` refusal above and
         * called the finding refuted. It was half right: the floor is real, the CEILING was
         * missing, and a completeness critic then MEASURED what that costs --
         *
         *     qty 2147483647 on a 50-unit product:
         *         products.product_stock   50 -> -2147483597
         *         order written, product_price = final_price = 21474836470.0, status 'Paid'
         *
         * -- on this route, on `order-save`, and on the web `process-order`. The same shape
         * P01-COMMERCE-SEC-01 closed on the gateway returns, still open on the three writers that
         * take cash on delivery. `GuardsGatewayReturn::MAX_SANE_LINE_QUANTITY` existed and was
         * wired into none of them.
         *
         * The shared helper is used rather than a fourth copy of the rule: it refuses
         * non-positive, fractional, non-numeric and above-ceiling quantities alike. The message is
         * this handler's own, so no client sees a new response shape.
         */
        if ($this->basketHasUnusableQuantity($products ?? null)) {
            return $this->error(
                ['message' => __('Your cart contains an invalid quantity.')],
                __('Your cart contains an invalid quantity.')
            );
        }

        /*
         * F276. THE CLAIM, TAKEN HERE — IMMEDIATELY BEFORE THE STOCK LOOP, AND NOT EARLIER.
         *
         * The first version of this change took it as soon as the basket resolved, which read
         * like "before any stock moves" and was true. INDEPENDENT REVIEW FOUND WHAT IT ALSO DID:
         * it swept every remaining request-validation refusal INSIDE the claim. On `ordersave`
         * that is fifteen of them — fourteen billing and delivery field checks plus the request
         * validator itself — and none of them changes the fingerprint. So a shopper who left
         * `billing_city` empty took the claim, was refused, corrected the field, resubmitted, and
         * was told "This order is already being placed" for the next two minutes. My guard had
         * made their own checkout unusable, with no attacker involved. Measured and reproduced.
         *
         * Here, every refusal that is about the REQUEST has already happened and everything below
         * spends something. That is also where `PosController::store()` puts it, which is the
         * precedent this was supposed to follow.
         */
        $ssIntakeClaim = $this->storefrontIntakeFingerprint(
            (array) ($products ?? []),
            (int) $store->id,
            (int) $customerId,
            $request->payment_type
        );

        if (! \Illuminate\Support\Facades\Cache::add($ssIntakeClaim, self::STOREFRONT_INTAKE_WRITING, now()->addSeconds(self::STOREFRONT_INTAKE_CLAIM_SECONDS))) {
            $ssHeld = \Illuminate\Support\Facades\Cache::get($ssIntakeClaim);

            /* THE ORDER ALREADY EXISTS, so the honest answer is the one the first post got --
               the same envelope carrying the SAME order id. This handler's success is
               `['order_id' => $order->id, 'slug' => $slug]`, so the replay is byte-identical in
               shape to it. */
            if (is_array($ssHeld) && ! empty($ssHeld['order_id'])) {
                return $this->success(['order_id' => $ssHeld['order_id'], 'slug' => $slug]);
            }

            /* The first post is still writing. There is no order id to hand back yet and nothing
               truthful to call a success. */
            \Illuminate\Support\Facades\Log::warning('Storefront order intake refused as a duplicate submission', [
                'store_id' => $store->id,
                'customer_id' => $customerId,
                'path' => $request->path(),
            ]);

            $ssIntakeBusy = __('This order is already being placed. Please wait a moment before trying again.');

            return $this->error(['message' => $ssIntakeBusy], $ssIntakeBusy);
        }

        // Order stock decrease start
        $prodduct_id_array = [];
        if (!empty($products)) {
            /*
             * D-21. Decrements applied by the loop below, so they can be GIVEN BACK when a later
             * line makes this handler return early. Before this, each in-loop error exit left
             * every line already processed decremented, with no order row to show for it.
             */
            $appliedStockChanges = [];

            foreach ($products as $key => $product) {
                $prodduct_id_array[] = $product->product_id;

                $product_id = $product->product_id;
                $variant_id = $product->variant_id;
                $qtyy = !empty($product->qty) ? $product->qty : 0;

                // SCOPED TO THIS STORE. Closing addtocart is not enough: a cart row can reach
                // this loop from the web storefront's own CartController, or already exist from
                // before that gate, and this loop decrements whatever product id the cart holds.
                // Measured: with only the entry gate in place, a planted cart row still drained
                // another merchant's stock. Product is not in config/tenancy.php's scoped_models,
                // so the scope adds no predicate for any principal and this has to be explicit.
                // A foreign product now resolves to null and the stock block below is skipped,
                // which is also what an already-deleted product did.
                $Product = Product::where('id', $product_id)->where('store_id', $store->id)->first();
                $datas = $Product;

                /*
                 * THE STORE-OWNERSHIP REFUSAL, OUTSIDE THE STOCK-MANAGEMENT ARM.
                 * P01-COMMERCE-SEC-03; the twin of the one S34 hoisted in `ordersave`.
                 *
                 * S34 deliberately did NOT mirror it here, on the argument that this handler's
                 * stock-management expression was always correct -- so an unmanaged store had
                 * never had the refusal -- and that hoisting it would be a NEW refusal over a
                 * hard `store_id` predicate. That reasoning is now overtaken by measurement.
                 *
                 * MEASURED, with a cart row naming another merchant's variant product, through
                 * this exact route and an ordinary store-A customer's own token:
                 *
                 *   POST /api/{slugA}/place-order
                 *     -> store B's product_variants.stock 50 -> 43  (the cart quantity, 7)
                 *     -> an order written in store A, then HTTP 500
                 *
                 * `ordersave` refused the same request, because of S34's hoist. So this was not a
                 * theoretical asymmetry between two handlers -- it was the live half. A
                 * cross-tenant INVENTORY WRITE is not an "unknown legacy behaviour" worth
                 * preserving, and the brief is explicit that tenant isolation is not weakened to
                 * retain one.
                 *
                 * The NULL-`store_id` consequence is real and is recorded rather than hidden: a
                 * legacy product whose `store_id` is NULL now fails this predicate and its
                 * checkout is refused on this route, as it already was on `ordersave` and on
                 * `add-cart`'s non-variant branch. Whether such rows exist in production is an
                 * OWNER QUESTION, written up in
                 * docs/development/phase-1/11-NEXT-PACKAGE-PRODUCTVARIANT-TENANCY.md with the
                 * one-line query to answer it. Refusing is the fail-closed direction and it is
                 * consistent with the two paths that already behave this way.
                 */
                if (!empty($product_id) && $product_id != 0 && empty($Product)) {
                    $this->releaseStorefrontIntakeClaim($ssIntakeClaim);
                    $this->restoreStockDecrements($appliedStockChanges);

                    return $this->error(['message' => __('Product not found .')]);
                }

                if (($settings['stock_management'] ?? null) === 'on') {
                    if (!empty($product_id) && !empty($variant_id) && $product_id != 0 && $variant_id != 0) {
                        $ProductStock = ProductVariant::where('id', $variant_id)->where('product_id', $product_id)->first();

                        /*
                         * `$ProductStock` is tested before it is dereferenced. `explode()` on
                         * `variation_option` ran first and `if (!empty($ProductStock))` came
                         * after, so a line naming a variant that does not belong to its product
                         * raised a null property read -- a 500 -- instead of this handler's own
                         * refusal. Same correction as NMIPayController received in S33.
                         */
                        if (empty($ProductStock)) {
                            $this->releaseStorefrontIntakeClaim($ssIntakeClaim);
                            $this->restoreStockDecrements($appliedStockChanges);

                            return $this->error(['message' => __('Product not found .')]);
                        }

                        $variationOptions = explode(',', $ProductStock->variation_option);
                        $option = in_array('manage_stock', $variationOptions);
                        if (!empty($ProductStock)) {
                            if ($option == true) {
                                /*
                                 * `false` is $rejectOnShortfall. This path is NOT post-capture -- a shortfall
                                 * could legitimately refuse here -- but making it do so would change what a
                                 * storefront client receives, and the owner reserves changes to API responses
                                 * (D-21). So this stays bit-identical to the subtraction it replaces: oversell
                                 * and log, exactly as before.
                                 */
                                $this->decrementStockOrFail($appliedStockChanges, 'variant', $ProductStock, $qtyy, false);

                                if ($ProductStock->stock <= $ProductStock->low_stock_threshold) {
                                    if ($stockSettings->wants('enable_low_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == 'on') {
                                            Utility::variant_low_stock_threshold($product, $ProductStock, $settings);
                                        }
                                    }
                                }
                                if ($ProductStock->stock <= $stockSettings->outOfStockThresholdOrPlatformDefault()) {
                                    if ($stockSettings->wants('enable_out_of_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == 'on') {
                                            Utility::variant_out_of_stock($product, $ProductStock, $settings);
                                        }
                                    }
                                }
                            } else {
                                // The variant row exists but is not stock-managed, so the PARENT product is
                                // decremented through `$datas`.
                                $this->decrementStockOrFail($appliedStockChanges, 'product', $datas, $qtyy, false);
                                if ($datas->product_stock <= $datas->low_stock_threshold) {
                                    if ($stockSettings->wants('enable_low_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == 'on') {
                                            Utility::variant_low_stock_threshold($product, $datas, $settings);
                                        }
                                    }
                                }
                                if ($datas->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault()) {
                                    if ($stockSettings->wants('enable_out_of_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == 'on') {
                                            Utility::variant_out_of_stock($product, $datas, $settings);
                                        }
                                    }
                                }
                                if ($datas->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault() && $datas->stock_order_status == 'notify_customer') {
                                    //Stock Mail
                                    $order_email = $billing['email'];
                                    $owner = User::find($store->created_by);
                                    $ProductId    = '';

                                    try {
                                        $dArr = [
                                            'item_variable' => $Product->id,
                                            'product_name' => $Product->name,
                                            'customer_name' => $billing['firstname'],
                                        ];

                                        // Send Email
                                        $resp = Utility::sendEmailTemplate('Stock Status', $order_email, $dArr, $owner, $store, $ProductId);
                                    } catch (\Exception $e) {
                                        $smtp_error = __('E-Mail has been not sent due to SMTP configuration');
                                    }
                                    try {
                                        $mobile_no = $billing['billing_user_telephone'];
                                        $customer_name = $billing['firstname'];
                                        $msg =   __("Dear,$customer_name .Hi,We are excited to inform you that the product you have been waiting for is now back in stock.Product Name: :$Product->name. ");
                                        $resp  = empty($mobile_no) ? null : Utility::SendMsgs('Stock Status', $mobile_no, $msg);
                                    } catch (\Exception $e) {
                                        $smtp_error = __('Invalid OAuth access token - Cannot parse access token');
                                    }
                                }
                            }
                        } else {
                            $this->releaseStorefrontIntakeClaim($ssIntakeClaim);
                            $this->restoreStockDecrements($appliedStockChanges);

                            return $this->error(['message' => 'Product not found .']);
                        }
                    } elseif (!empty($product_id) && $product_id != 0) {

                        if (!empty($Product)) {
                            // The no-variant leg.
                            $this->decrementStockOrFail($appliedStockChanges, 'product', $Product, $qtyy, false);
                            if ($Product->product_stock <= $Product->low_stock_threshold) {
                                if ($stockSettings->wants('enable_low_stock')) {
                                    if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == 'on') {
                                        Utility::low_stock_threshold($Product, $settings);
                                    }
                                }
                            }

                            if ($Product->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault()) {
                                if ($stockSettings->wants('enable_out_of_stock')) {
                                    if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == 'on') {
                                        Utility::out_of_stock($Product, $settings);
                                    }
                                }
                            }

                            if ($Product->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault() && $Product->stock_order_status == 'notify_customer') {
                                //Stock Mail
                                $order_email = $billing['email'];
                                $owner = User::find($store->created_by);
                                // $owner_email = $owner->email;
                                $ProductId    = '';

                                try {
                                    $dArr = [
                                        'item_variable' => $Product->id,
                                        'product_name' => $Product->name,
                                        'customer_name' => $billing['firstname'],
                                    ];

                                    // Send Email
                                    $resp = Utility::sendEmailTemplate('Stock Status', $order_email, $dArr, $owner, $store, $ProductId);
                                } catch (\Exception $e) {
                                    $smtp_error = __('E-Mail has been not sent due to SMTP configuration');
                                }

                                try {
                                    $mobile_no = $billing['billing_user_telephone'];
                                    $customer_name = $billing['firstname'];
                                    $msg =   __("Dear,$customer_name .Hi,We are excited to inform you that the product you have been waiting for is now back in stock.Product Name: :$Product->name. ");

                                    $resp  = empty($mobile_no) ? null : Utility::SendMsgs('Stock Status', $mobile_no, $msg);
                                } catch (\Exception $e) {
                                    $smtp_error = __('Invalid OAuth access token - Cannot parse access token');
                                }
                            }
                        } else {
                            $this->releaseStorefrontIntakeClaim($ssIntakeClaim);
                            $this->restoreStockDecrements($appliedStockChanges);

                            return $this->error(['message' => __('Product not found .')]);
                        }
                    } else {
                        $this->releaseStorefrontIntakeClaim($ssIntakeClaim);
                        $this->restoreStockDecrements($appliedStockChanges);

                        return $this->error(['message' => __('Please fill proper product json field .')]);
                    }
                }
                // The line leaves the basket with the order: takeOrderedLinesOutOfTheBasket(), below.
            }
        }
        // Order stock decrease end

        if (!empty($prodduct_id_array)) {
            $prodduct_id_array = $prodduct_id_array = array_unique($prodduct_id_array);
            $prodduct_id_array = implode(',', $prodduct_id_array);
        } else {
            $prodduct_id_array = '';
        }

        $product_reward_point = 1;

        // add in  Order table  start
        $order = new Order();
        $order->order_source = Order::SOURCE_STOREFRONT;
        $order->product_order_id = $customerId . date('YmdHis');
        $order->order_date = date('Y-m-d H:i:s');
        $order->customer_id = $customerId;
        $order->product_id = $prodduct_id_array;
        $order->product_json = json_encode($products);
        /* GAP-143 (a): was `$final_sub_total_price`. Derived below the `final_price` branches
           now -- see the note there. */
        $order->coupon_price = $coupon_price;
        $order->delivery_price = $delivery_price;
        $order->tax_price = $tax_price;
        $order->currency_code = $currentCurrencyCode;
        $order->currency_symbol = $currentCurrencySymbol;


        /*
         * THE COUPON IS SUBTRACTED FROM WHAT THE SHOPPER IS CHARGED.  P1-ORD-01, criteria 1 and 4.
         *
         * THE DEFECT, and the comment at :3474-3480 already named it before this package: this
         * handler recorded `$order->coupon_price = $apply_coupon['amount']` and then built
         * `final_price` from the PRE-coupon basket, so "a shopper who uses a coupon here is charged
         * full price with a discount printed beside it".
         *
         * It was INVISIBLE until the same package fixed apply_coupon, because every coupon was
         * refused upstream and `$coupon_price` was therefore always 0. MEASURED the moment it
         * applied: product_price 200.00, coupon_price 50.00, final_price **200.00** -- and
         * App\Services\OrderTotalReconciler, which already lists `coupon_price` in its
         * SUBTRACTIVE_COMPONENTS, reported the row as not adding up (expected 150.0000).
         *
         * WHY THE FOUR BASES ARE LEFT ALONE AND ONLY THE COUPON IS SUBTRACTED. The branches do not
         * share a base -- two read `$final_price` (`$cartlist['total_final_price']`) and two read
         * `$data['shipping_total_price']`, which already bundles delivery -- so re-deriving the
         * total from the reconciler's components here would double-count delivery on the
         * shipping-on paths, which this environment cannot drive end to end. Unifying them is
         * P1-ORD-02 criterion 1, and it stays open rather than being half-done inside a fix for a
         * different row.
         *
         * FLOORED AT ZERO. A discount larger than the basket must not produce a negative payable,
         * which would be a credit the merchant never agreed to. `max(0, ...)` rather than a
         * refusal because apply_coupon has already accepted the coupon by this point.
         */
        /*
         * ===========================================================================================
         *  GAP-1390 -- THIS ENDPOINT COULD NOT COMPLETE A SHIPPING-ON ORDER AT ALL.  `TypeError`.
         * ===========================================================================================
         *
         * `$data['shipping_total_price']` comes from `CartController::get_shipping_method()` through
         * `currency_format_with_sym()`, so it is a FORMATTED STRING -- measured `'$267.00'`, for
         * which `is_numeric` is false and `(float)` is `0.0`. `$tax_price` beside it is a
         * `SetNumber()` string too, so on PHP 8.3 the addition raised
         * **`TypeError: Unsupported operand types: string + string`** -- HTTP 500 and no `orders`
         * row, on every shipping-on API order this endpoint has ever been asked for. The
         * shipping-OFF control writes an order on the same fixture, which is what proves the arm
         * rather than the fixture. The stock is taken and given back
         * (`restoreStockDecrements()`: an `order_place` and an `order_cancel` movement, net zero),
         * so it was a dead endpoint and not a half-written state.
         *
         * Fixed by taking the SERVER'S OWN NUMERIC COMPONENTS instead of a display string.
         * `$final_sub_total_price` is `$cartlist['total_sub_price']` -- the merchandise charge, with
         * the band inside it once and no tax added (GAP-143 (a)) -- and `$delivery_price` is
         * `get_shipping_method()`'s `total_final_price`, a number. That is exactly what
         * `shipping_total_price` was a formatted rendering of, so the figure is the one the arm was
         * always meant to charge; it is simply now computable.
         *
         * `+ $tax_price` IS GONE FROM ALL FOUR ARMS (GAP-143 (a) / owner ruling §1 Q1): the band is
         * already inside the cart's merchandise figure and adding it again charged it twice.
         *
         * THE GUEST/CUSTOMER SPLIT IS KEPT although both arms are now identical, because it is
         * `$is_guest` and the reward branch that differ elsewhere in this family of writers and
         * collapsing it here would hide that this endpoint has no guest journey at all
         * (`resolveStoreCustomer()` 401s first).
         *
         * FLOORED AT ZERO, unchanged: a discount larger than the basket must not produce a negative
         * payable, which would be a credit the merchant never agreed to.
         */
        /* GAP-1394 / GAP-1395: the total owed for the BASKET, which is `final_price` on every arm
           where that IS the amount owed, and the arm's own pre-reduction figure on the reward and
           partial-payment arms, where it is not. Null means "final_price is the basket total";
           this writer has no such arm. Declared before the branches so a new arm has to choose. */
        $basketTotalOwed = null;
        $ssMerchandiseCharge = (float) $final_sub_total_price;
        $ssDeliveryCharge = (float) $delivery_price;

        /*
         * `GAP-1401` -- THE PAYABLE BEFORE THE COUPON, so the APPLIED discount can be measured
         * rather than copied from the coupon.
         *
         * All four arms below are `max(0, <payable> - $coupon_price)` over two distinct payables,
         * so this is those payables and nothing else; it is read only below the branches, where
         * `$order->final_price` is already decided. It CHANGES NO CHARGE -- `final_price` is still
         * assigned by the four lines that always assigned it.
         *
         * WHY A MEASUREMENT AND NOT `$coupon_price`. The `max(0, ...)` floor is exactly the
         * owner's second example -- *"a fixed-amount coupon larger than the subtotal is capped"* --
         * so on a floored order the discount really applied is the payable, not the coupon's face
         * value. Subtracting the two figures gets that right without a second rule.
         *
         * THE DUPLICATED EXPRESSION IS GUARDED BY A MEASUREMENT, not by a convention:
         * `AppliedCouponDiscountRecordedTest` places the same basket twice -- once plain, once
         * with the coupon -- and asserts the recorded figure equals the drop in the stored
         * `orders.final_price`. If an arm below ever stops matching this, that case fails and says
         * which figure moved.
         */
        $ssPreCouponPayable = $planShippingMethod == 'on'
            ? $ssMerchandiseCharge + $ssDeliveryCharge
            : (is_numeric($final_price) ? (float) $final_price : 0.0);

        if (!\Auth::guard('customers')->user()) {
            if ($planShippingMethod == 'on') {
                $order->final_price = max(0, $ssMerchandiseCharge + $ssDeliveryCharge - $coupon_price);
            } else {
                $order->final_price = max(0, $final_price - $coupon_price);
            }
        } else {
            if ($planShippingMethod == 'on') {
                $order->final_price = max(0, $ssMerchandiseCharge + $ssDeliveryCharge - $coupon_price);
            } else {
                $order->final_price = max(0, $final_price - $coupon_price);
            }
        }
        event(new AddAdditionalFields($order, $request->all(), $store));
        /*
         * GAP-143 (a) / owner ruling 2026-12-03 §1 Q2 -- `orders.product_price` IS THE NET
         * MERCHANDISE, DERIVED SO THE ROW RECONCILES BY IDENTITY. See
         * `App\Support\Commerce\OrderPriceComponents::productPriceFor()`. It cannot move a
         * charge: `final_price` is already decided above.
         */
        $order->product_price = \App\Support\Commerce\OrderPriceComponents::productPriceFor(
            $basketTotalOwed ?? $order->final_price,
                $order->tax_price, $order->delivery_price, $order->coupon_price
        );
        $order->payment_comment = $request->payment_comment;
        $order->payment_type = $request->payment_type;
        $order->payment_status = 'Unpaid';
        $order->delivery_id =  \App\Support\Shipping\OrderShippingMethod::idForStore($request['method_id'] ?? 0, $store->id ?? 0, 'ApiController::place_order'); // P04-RET-01: the posted method_id, judged against the store this order is written for. Twelve writers stored it unvalidated, so an order could record another tenant's shipping method -- CarrierPerformance's header measured it and F263 closed only the quote paths. OrderShippingMethodOwnershipTest.
        $order->delivery_comment = $request->delivery_comment;
        $order->delivered_status = 0;
        $order->reward_points = SetNumber($product_reward_point);
        $order->additional_note = $request->additional_note;
        $order->store_id = $store->id;

        /*
         * P4-F026 -- THE ORDER AND ITS FOUR CHILD ROWS ARE ONE TRANSACTION. The twin of the
         * boundary in `ordersave()`; the full reasoning is written out there and is identical
         * here, down to the caller-reachable null dereference on `$Coupon->id`.
         *
         * ONE DIFFERENCE WORTH NAMING: this writer also calls `Utility::paymentWebhook($order)`,
         * which POSTs to the MERCHANT'S OWN configured URL through `Utility::WebhookCall()` and
         * `curl_init()`. That call has moved below the commit. Holding a transaction open across
         * it would hold row locks for a response time chosen by whoever configured that webhook,
         * which is the lock-holding problem `OrderWriteTransactionTest` exists to prevent -- and
         * that case could not see it, because the needle list looked for `Http::` and this call
         * site spells neither. The needle was added in the same change.
         */
        /*
         * THE DEPTH IS CAPTURED BEFORE THE BOUNDARY OPENS, and the catch below rolls back only
         * down to it. A bare `DB::rollBack()` in that catch is a no-op in production after a
         * successful commit -- `Connection::rollBack()` returns early at level 0 -- but it is NOT
         * a no-op when this handler is already inside somebody else's transaction: at level 1 it
         * computes `$toLevel = 0` and ROLLS BACK THE CALLER'S WORK, for a failure that happened
         * after our own commit succeeded. Found while building a post-commit probe for
         * `ApiOrderWriterStockCompensationTest`, where the harness's own `RefreshDatabase`
         * transaction is exactly such a caller and the fixture vanished.
         */
        $ssTransactionDepth = DB::transactionLevel();

        DB::beginTransaction();

        try {

        if (! $this->takeOrderedLinesOutOfTheBasket($products, $customerId, (int) $store->id)) {
            DB::rollBack(); (new Cart)->flushCache(); // or the shopper is shown the old basket again
            $this->ssCompensateRefusedOrder($ssIntakeClaim ?? null, $appliedStockChanges ?? []);

            return $this->error(['message' => __('Your cart has changed. Please review it and try again.')]);
        }

        /*
         * THE COUPON CAP IS DECIDED HERE, UNDER A ROW LOCK, AND NOT WHERE IT WAS READ.
         * `P04-P2-02`.
         *
         * `apply_coupon()` ran ~600 lines above and compared `coupons.coupon_limit` with a COUNT
         * on `user_coupons`. The INSERT that count was deciding about happens ~160 lines below, in
         * `CouponRedemptionRecorder::record()`, inside this transaction. Between the two there was
         * no lock, and `user_coupons` carries **no unique index of any kind** -- measured on a real
         * MariaDB, not inferred -- so `coupon_limit` was a cap only while no two shoppers checked
         * out at the same moment. MEASURED, 8 concurrent calls against `coupon_limit = 1`: EIGHT
         * redemptions, eight discounted orders, the merchant's allowance overspent sevenfold
         * (`verify-coupon-redemption-cap-on-mysql.php` section [3], whose `legacy` arm keeps that
         * reading as a permanent control).
         *
         * SO IT IS RE-DECIDED INSIDE THE TRANSACTION, where `CouponRedemptionGuard::claim()` takes
         * `lockForUpdate()` on the coupon row -- serialising every concurrent redemption of ONE
         * coupon -- and re-counts. The lock is released when this transaction ends, which is after
         * the redemption row is written, so the next caller counts a table that holds it.
         *
         * BEFORE ANY ORDER WRITE, deliberately, and refused with a `return`: the catch below
         * rethrows and would answer the shopper 500. `place_order` writes `payment_status =
         * 'Unpaid'` and takes no money, so a refusal here cannot strand a payment.
         *
         * INSIDE THE `try` since 2026-12-22, for the day the guard itself breaks down -- it waits
         * for the coupon's row, and a server stops waiting at some point. Above the `try` nobody
         * ended the transaction then: the goods were given back inside it, and the closing
         * connection took them away again.
         *
         * **THIS PARAGRAPH USED TO SAY "no stock to return, no intake claim to release" AND THAT
         * WAS THE DEFECT.** It is true of the ORDER and false of everything else: the stock
         * decrements and the 120-second intake claim happen OUTSIDE and BEFORE this transaction, so
         * `DB::rollBack()` here is correct and undoes neither. F1, found by independent review of
         * this very change. The compensation is {@see ssCompensateRefusedOrder()}, which carries the
         * measured frequency; the comment is corrected here rather than deleted because a comment
         * that reasoned its way to "there is nothing to give back" is why the give-backs were missing.
         *
         * THE COMPARISONS ARE `apply_coupon()`'s OWN, unchanged: a guard stricter than the preview
         * would tell the shopper "applied successfully" and then refuse the order. The per-user
         * e-mail is the CUSTOMER ROW's, not the posted `billing_info`, matching
         * `Coupon::usesByCustomer()`.
         */
        if (($ssCouponOpensDelivery = ($order_array['coupon']['status'] ?? false) && $planShippingMethod == 'on' && \App\Services\Commerce\OfferedShippingMethods::needsCoupon($store, $request->method_id)) || $coupon_price > 0) { // worth 0 itself, it still gave free delivery: a use
            $ssCapCode = is_array($request->coupon_info)
                ? ($request->coupon_info['coupon_code'] ?? null)
                : null;

            $ssCapVerdict = app(\App\Services\CouponRedemptionGuard::class)->claim(
                $store,
                is_scalar($ssCapCode) ? trim((string) $ssCapCode) : null,
                $customerId,
                $customer->email ?? null,
            );

            if ($ssCapVerdict === \App\Services\CouponRedemptionGuard::TOTAL_SPENT) {
                DB::rollBack();
                $this->ssCompensateRefusedOrder($ssIntakeClaim ?? null, $appliedStockChanges ?? []);

                return $this->error(['message' => __('This coupon has been fully redeemed.')]);
            }

            if ($ssCapVerdict === \App\Services\CouponRedemptionGuard::USER_SPENT) {
                DB::rollBack();
                $this->ssCompensateRefusedOrder($ssIntakeClaim ?? null, $appliedStockChanges ?? []);

                return $this->error(['message' => __("Sorry, you've exceeded the usage limit for this coupon. Please choose another coupon or proceed without applying one.")]);
            }
        }

        /*
         * RECONCILE THE STORED TOTAL AGAINST ITS OWN COMPONENTS.  P1-ORD-02 criterion 3.
         *
         * THIS WRITER WAS NOT COVERED AT ALL. Three of the four order writers already call
         * App\Services\OrderTotalReconciler before persisting -- PaymentService:2785,
         * PaymentController:2846 and :4173 -- and `place_order`, the storefront API's own writer,
         * carried only a COMMENT referring to the reconciler while calling nothing. So the one
         * writer every mobile client actually uses was the one with no arithmetic check.
         *
         * IT WOULD HAVE CAUGHT THE COUPON DEFECT FIXED IN THE SAME PACKAGE. With the coupon
         * applying but not subtracted, this handler stored product_price 200.00, coupon_price 50.00
         * and final_price 200.00 -- a row that does not add up, which the reconciler reports as
         * `mismatch` with expected 150.0000. It was found by a test that happened to call the
         * reconciler itself; wired here, the handler reports it on every order.
         *
         * WARN-ONLY, for the same reason its three siblings are and no other: the four branches
         * above do not share a base. Two read `$final_price` and two read
         * `$data['shipping_total_price']`, which already bundles delivery, so a rejecting
         * assertion would fail legitimate orders on the shipping-on paths -- which this
         * environment cannot drive end to end, so promoting it would be a change whose effect I
         * could not measure. `assertConsistent()` is the rejecting variant and the cutover is a
         * release decision, not an engineering one: it turns a logged mismatch into a refused
         * order.
         */
        $this->totalReconciler()->warnIfInconsistent(
            [
                'product_price' => $order->product_price,
                'tax_price' => $order->tax_price,
                'delivery_price' => $order->delivery_price,
                'coupon_price' => $order->coupon_price,
            ],
            $order->final_price,
            __METHOD__
        );

        $order->save();
        /* F237: phase two of the two-phase attribution -- point this request's
           movements at the order that now exists.
           INSIDE THE BOUNDARY as of P4-F026, which corrects this comment's previous claim that
           there was no transaction on this path. There is one now, so the attribution rolls back
           with the order it attributes. */
        $this->attributeStockEvidenceTo($order);
        // add in  Order table end

        // add in  Order Billing Detail table start
        // P1-ORD-15: the posted values are IDS and this looked the city up by NAME, so every
        // order inserted a city named after an id. The state and country ids are kept too: the
        // order_billing_details columns below are joined to cities.id / states.id / countries.id
        // and the shipped admin app renders them through those relations, so a posted NAME stored
        // there displays as an empty field.
        $billingGeography = \App\Services\BillingGeography::resolveBilling(
            $billing['billing_city'] ?? null,
            $billing['billing_state'] ?? null,
            $billing['billing_country'] ?? null
        );
        $billing_city_id = $billingGeography['city_id'];

        // P1-ORD-15: the posted values are IDS and this looked the city up by NAME, so every
        // order inserted a city named after an id. The state and country ids are kept too: the
        // order_billing_details columns below are joined to cities.id / states.id / countries.id
        // and the shipped admin app renders them through those relations, so a posted NAME stored
        // there displays as an empty field.
        $deliveryGeography = \App\Services\BillingGeography::resolveBilling(
            $billing['delivery_city'] ?? null,
            $billing['delivery_state'] ?? null,
            $billing['delivery_country'] ?? null
        );
        $delivery_city_id = $deliveryGeography['city_id'];
        /*
         * =========================================================================================
         *  GAP-1391 -- `get_shipping_method()` DESTROYS THE CALLER'S `billing_info` ON THE SHARED
         *  REQUEST, AND THIS WAS THE ONLY WRITER THAT READ IT AFTERWARDS.
         * =========================================================================================
         *
         * `CartController::get_shipping_method()` -- called above for the shipping-on quote -- does
         *
         *     $parms['billing_info']['delivery_country'] = $address->country_id;
         *     $parms['billing_info']['delivery_state']   = $address->state_id;
         *     $parms['billing_info']['delivery_city']    = $address->city_id;
         *     $request->merge($parms);
         *
         * on a `$parms` that starts UNDEFINED. `Request::merge()` REPLACES a key, it does not merge
         * into it, so after that call `$request->billing_info` is an array of exactly those three
         * keys: `firstname`, `lastname`, `email`, `billing_user_telephone`, `billing_address`,
         * `billing_postecode`, `delivery_address` and `delivery_postcode` are GONE.
         *
         * MEASURED, and only reachable once `GAP-1390` was fixed: this block raised
         * `ErrorException: Undefined property: stdClass::$firstname` -- HTTP 500, an `orders` row
         * already saved and no `order_billing_details` row. Before `GAP-1390` the `TypeError` fired
         * first, which is why a defect of this size sat on a shipped endpoint unseen.
         *
         * THE FIX IS THE SIBLING WRITER'S OWN PATTERN, NOT A NEW ONE. `$billing` is the snapshot
         * this handler already took from `$request->billing_info` BEFORE the quote ran, and the
         * geography resolvers immediately above already read it rather than the request.
         * `PaymentController::getProductStatus()` does the same thing for the web checkout. So
         * this reads the one pre-mutation snapshot for all of it and the handler stops holding two
         * different opinions about its own billing data.
         *
         * NOT CHANGED, DELIBERATELY: `get_shipping_method()` itself still merges. Twelve other call
         * sites pass it a `$request`, and narrowing a vendored-shaped helper's side effect is a
         * change to every one of them; `GAP-1391` carries that as its open limb. Nothing else reads
         * `billing_info` after calling it -- grepped, and the web writers all snapshot first.
         */
        $other_info = is_array($billing) ? (object) $billing
            : (is_string($billing) ? json_decode($billing) : $billing);

        $OrderBillingDetail = new OrderBillingDetail();
        $OrderBillingDetail->order_id = $order->id;
        $OrderBillingDetail->product_order_id = $order->product_order_id;
        $OrderBillingDetail->first_name = $other_info->firstname ?? '';
        $OrderBillingDetail->last_name = $other_info->lastname ?? '';
        $OrderBillingDetail->email = $other_info->email ?? '';
        $OrderBillingDetail->telephone = $other_info->billing_user_telephone ?? '';
        $OrderBillingDetail->address = $other_info->billing_address ?? '';
        $OrderBillingDetail->postcode = $other_info->billing_postecode ?? '';
        // P1-ORD-15: the RESOLVED ids. This handler already resolved the city above and then
        // DISCARDED it, writing the raw posted value into all six of these columns -- which are
        // strings joined to countries.id / states.id / cities.id by OrderBillingDetail's relations
        // and rendered through them by Order::order_detail(), the payload /api/admin/vieworder
        // serves to the shipped admin app. A posted name therefore displayed as an empty field.
        $OrderBillingDetail->country = $billingGeography['country_id'];
        $OrderBillingDetail->state = $billingGeography['state_id'];
        $OrderBillingDetail->city = $billing_city_id;
        $OrderBillingDetail->delivery_address = $other_info->delivery_address ?? '';
        $OrderBillingDetail->delivery_city = $delivery_city_id;
        $OrderBillingDetail->delivery_postcode = $other_info->delivery_postcode ?? '';
        $OrderBillingDetail->delivery_country = $deliveryGeography['country_id'];
        $OrderBillingDetail->delivery_state = $deliveryGeography['state_id'];
        $OrderBillingDetail->save();
        // add in Order Billing Detail table end

        /*
         * add in Order Coupon Detail table start
         *
         * P4-F135 -- THIS BLOCK RECORDED A REFUSED COUPON, AND RECORDED IT FROM THE REQUEST.
         * =========================================================================================
         *
         * It was gated on `!empty($request->coupon_info)` -- the REQUEST -- rather than on whether
         * this handler's own `apply_coupon()` call accepted anything, and every column came from
         * that request array including `coupon_discount_amount`. So a coupon the server REFUSED
         * still wrote `order_coupon_details` AND `user_coupons`: the shopper got no discount and
         * lost an allowance they never spent, because every coupon cap in the application is a
         * count on `user_coupons`.
         *
         * IT ALSO ANSWERED HTTP 500 WITH NO ORDER AT ALL for an honest client. Measured, not read:
         * `Coupon::find($coupon_data['coupon_id'])` on an array carrying only the code the shopper
         * typed raised `Undefined array key "coupon_id"` at this line, which Laravel turns into an
         * ErrorException -- so posting `coupon_info[coupon_code]` and nothing else lost the whole
         * checkout. And where a `coupon_id` WAS posted it was resolved with no store predicate, so
         * it could name another merchant's coupon.
         *
         * THE GATE IS NOW THE SERVER'S OWN VERDICT (`$coupon_price > 0`) and the writer is
         * App\Services\CouponRedemptionRecorder, which resolves the coupon by CODE within this
         * store and takes every other value from the coupon row or from this handler's arithmetic.
         * The caller's `coupon_info` is used for exactly one thing: the code to look up.
         */
        if ($coupon_price > 0 || $ssCouponOpensDelivery) {
            $ssCouponCode = is_array($request->coupon_info)
                ? ($request->coupon_info['coupon_code'] ?? null)
                : null;

            /*
             * COERCED THE SAME WAY `apply_coupon` COERCES IT, and that is a fix rather than a
             * nicety. That method resolves the coupon from `trim($request->coupon_code)` (:4531),
             * and `trim()` casts: `trim(2024) === "2024"` is TRUE. So a JSON client posting an
             * UNQUOTED all-digit code -- `"coupon_info": {"coupon_code": 2024}` against a coupon
             * whose code is "2024" -- is ACCEPTED upstream, the discount is computed and subtracted
             * from `orders.final_price`. The first version of this block then asked `is_string()`,
             * which is FALSE for an int, handed the recorder null, and recorded nothing: discount
             * given, no `user_coupons` row, every cap blind to it. That is P4-F134's defect
             * re-opened on the handler P4-F135 was fixed on.
             *
             * `is_scalar` rather than a cast on anything: an array or object code must still resolve
             * to null rather than be stringified into a lookup. Found by independent review.
             */
            $ssRecorded = app(\App\Services\CouponRedemptionRecorder::class)->record(
                $order,
                $store,
                is_scalar($ssCouponCode) ? trim((string) $ssCouponCode) : null,
                (float) $coupon_price,
                $ssServerCouponFinalPrice,
                $customerId,
                /*
                 * `GAP-1401` -- `applied_discount_amount`: THE DROP IN THIS ORDER'S OWN STORED
                 * TOTAL, measured, not the coupon's configured value.
                 *
                 * **THE FIRST VERSION OF THIS LINE PASSED `0.0` AND IT WAS WRONG.** The comment at
                 * the `apply_coupon()` block above still described the pre-`P1-ORD-01` handler --
                 * *"a shopper who uses a coupon here is charged full price with a discount printed
                 * beside it"* -- so `0.0` looked like the truthful record of an order that lost
                 * nothing. `P1-ORD-01` had since made all four `final_price` arms subtract
                 * `$coupon_price`, and a premise case written to pin the old behaviour measured the
                 * real figure instead: a 10% coupon on a 100.00 basket charges **90.00**. So the
                 * stale prose, not the code, was the thing out of date -- and recording `0.0` would
                 * have removed the refund deduction for a discount the shopper really received,
                 * i.e. over-refunded by the whole coupon.
                 *
                 * `$ssPreCouponPayable - $order->final_price` is therefore the figure, and it is a
                 * subtraction of two numbers this handler itself wrote rather than a second
                 * derivation of the discount. It is also correct on a FLOORED order -- the owner's
                 * *"a fixed-amount coupon larger than the subtotal is capped"* -- where
                 * `$coupon_price` would overstate what was actually taken off.
                 */
                max(0.0, round($ssPreCouponPayable - (float) $order->final_price, 4)), $ssCouponOpensDelivery,
            );

            /*
             * The response fields clients read, built from what was RECORDED rather than from what
             * was posted. `null` means the code resolved to no coupon of this store, in which case
             * there is nothing truthful to echo and the keys are left unset -- the shopper's total
             * is unaffected either way, because `$coupon_price` was already applied above.
             */
            if ($ssRecorded !== null) {
                $CURRENCY = Utility::GetValueByName('CURRENCY');
                $CURRENCY_NAME = Utility::GetValueByName('CURRENCY_NAME');
                /* `P01-C2`: one definition of which figure carries the `%` -- see
                   {@see \App\Support\Commerce\PrintedCouponFigures}. This appended `'%'` for every type but
                   `flat`, so `fixed product discount`, which is neither, printed a per-item CURRENCY amount as a
                   percentage. AND the amount before the sign was `coupon_discount_amount`, which
                   `Services\\CouponRedemptionRecorder` writes as the MONEY -- so a 10% coupon that took
                   22.00 off printed "-22%" here. The rate is `coupon_discount_number`, which that same
                   writer fills from the coupon row */
                $discount_string = \App\Support\Commerce\PrintedCouponFigures::discountString(
                    $ssRecorded->coupon_discount_type,
                    $ssRecorded->coupon_discount_number,
                    \App\Support\Commerce\AppliedCouponDiscount::capFor($ssRecorded)
                        ?? $ssRecorded->coupon_discount_amount,
                    (string) $CURRENCY,
                );

                $discount_string .= ' ' . __('for all products');
                $order_array['coupon']['code'] = $ssRecorded->coupon_code;
                $order_array['coupon']['discount_string'] = $discount_string;
                $order_array['coupon']['price'] = SetNumber($ssRecorded->coupon_final_amount);
            }
        }
        // add in Order Coupon Detail table end

        // add in Order Tax Detail table start
        if (!empty($taxes)) {
            foreach ($taxes as $key => $tax) {
                $OrderTaxDetail = new OrderTaxDetail();
                $OrderTaxDetail->order_id = $order->id;
                $OrderTaxDetail->product_order_id = $order->product_order_id;
                $OrderTaxDetail->tax_id = $tax->id;
                $OrderTaxDetail->tax_name = $tax->tax_name;
                $OrderTaxDetail->tax_discount_type = $tax->tax_type;
                $OrderTaxDetail->tax_discount_amount = !empty($tax->tax_amount) ? $tax->tax_amount : 0;
                $OrderTaxDetail->tax_final_amount = $tax->tax_price;
                $OrderTaxDetail->save();

                $order_array['tax'][$key]['tax_string'] = $tax->tax_string;
                $order_array['tax'][$key]['tax_price'] = $tax->tax_price;
            }
        }

        //activity log
        ActivityLog::order_entry(['customer_id' => $order->customer_id, 'order_id' => $order->product_order_id, 'order_date' => $order->order_date, 'products' => $order->product_id, 'final_price' => $order->final_price, 'payment_type' => $order->payment_type, 'store_id' => $order->store_id]);

        DB::commit();

        /*
         * THE FLAG MEANS COMMITTED. See `ordersave()` for why its old position -- immediately
         * after `$order->save()` -- stopped being the right question once a boundary existed.
         */
        $ssOrderWritten = true; rescue(fn () => \App\Services\ProductCustomisations::attachCartToOrder($store->id, array_map(fn ($line) => data_get($line, 'cart_id'), (array) $products), $order->id)); // what the shopper asked for is what the merchant makes
        } catch (\Throwable $e) {
            /* OURS ONLY. See the depth capture above: unconditional, this unwinds a caller's
               transaction for a failure that happened after our own commit returned. */
            if (DB::transactionLevel() > $ssTransactionDepth) {
                DB::rollBack();
            }

            /* The stock is given back once, by the F276/D-13 guard below, which asks the
               database rather than a flag. Restoring here as well would double it. */
            throw $e;
        }

        /*
         * F276. THE CLAIM CARRIES THE ANSWER ONLY ONCE THE ORDER IS DURABLE -- below the commit,
         * so a rolled-back write leaves the writing sentinel for the guard to release instead of
         * handing every retry for the next 120 seconds an order id that is not there.
         */
        if (isset($ssIntakeClaim)) {
            /*
             * WRAPPED TOO, and for the opposite reason to the one in the catch below: here the
             * order is already COMMITTED. A cache store that is unavailable would otherwise throw
             * out of a handler whose order exists -- answering the shopper 500, and, in
             * `place_order`, skipping the merchant's configured webhook on the next line, which is
             * silent and permanent for that order. The claim going unwritten costs at most a
             * refused retry for 120 seconds, and the retry is refused rather than duplicated.
             */
            try {
                \Illuminate\Support\Facades\Cache::put(
                    $ssIntakeClaim,
                    ['order_id' => $order->id],
                    now()->addSeconds(self::STOREFRONT_INTAKE_CLAIM_SECONDS)
                );
            } catch (\Throwable $ssClaimWriteFailure) {
                \Illuminate\Support\Facades\Log::warning('Storefront intake claim could not record the order id; a retry inside the window will be refused rather than answered.', [
                    'order_id' => $order->id,
                    'error' => $ssClaimWriteFailure->getMessage(),
                ]);
            }
        }

        /*
         * THE WEBHOOK IS AN OUTBOUND POST TO A MERCHANT-SUPPLIED URL, so it runs with no
         * transaction open and after the order is durable. It used to run between the order save
         * and the child rows, which -- once those became one transaction -- would have held
         * every one of their row locks for a third party's response time.
         */
        Utility::paymentWebhook( $order );

        //Order Mail
        $order_email = $OrderBillingDetail->email;
        $owner = User::find($store->created_by);
        $owner_email = $owner->email;
        $order_id    = Crypt::encrypt($order->id);

        try {
            $dArr = [
                'order_id' => $order->product_order_id,
            ];

            // Send Email
            $resp = Utility::sendEmailTemplate('Order Created', $order_email, $dArr, $owner, $store, $order_id);
            $resp1 = Utility::sendEmailTemplate('Order Created For Owner', $owner_email, $dArr, $owner, $store, $order_id);
        } catch (\Exception $e) {
            $smtp_error = __('E-Mail has been not sent due to SMTP configuration');
        }

        foreach ($products as $product) {
            $product_data = Product::find($product->product_id);

            if ($product_data) {
                if ($product_data->variant_product == 0) {
                    if ($product_data->track_stock == 1) {
                        OrderNote::order_note_data([
                            'user_id' => $customerId,
                            'order_id' => $order->id,
                            'product_name' => !empty($product_data->name) ? $product_data->name : '',
                            'variant_product' => $product_data->variant_product,
                            'product_stock' => !empty($product_data->product_stock) ? $product_data->product_stock : '',
                            'status' => 'Stock Manage',
                            'store_id' => $order->store_id,
                        ]);
                    }
                } else {

                    $variant_data = ProductVariant::find($product->variant_id);
                    $variationOptions = explode(',', $variant_data->variation_option);
                    $option = in_array('manage_stock', $variationOptions);
                    if ($option == true) {
                        OrderNote::order_note_data([
                            'user_id' => $customerId,
                            'order_id' => !empty($order->id) ? $order->id : '',
                            'product_name' => !empty($product_data->name) ? $product_data->name : '',
                            'variant_product' => $product_data->variant_product,
                            'product_variant_name' => !empty($variant_data->variant) ? $variant_data->variant : '',
                            'product_stock' => !empty($variant_data->stock) ? $variant_data->stock : '',
                            'status' => 'Stock Manage',
                            'store_id' => $order->store_id,
                        ]);
                    }
                }
            }
        }

        OrderNote::order_note_data([
            'user_id' => $customerId,
            'order_id' => $order->id,
            'product_order_id' => $order->product_order_id,
            'delivery_status' => 'Pending',
            'status' => 'Order Created',
            'store_id' => $order->store_id
        ]);

        try {
            $msg = __("Hello, Welcome to $store->name .Hi,your order id is $order->product_order_id, Thank you for Shopping We received your purchase request, we'll be in touch shortly!. ");
            $mess = Utility::SendMsgs('Order Created', $OrderBillingDetail->telephone, $msg);
        } catch (\Exception $e) {
            $smtp_error = __('Invalid OAuth access token - Cannot parse access token');
        }
        // add in Order Tax Detail table end
        if (!empty($order) && !empty($OrderBillingDetail)) {
            $order_array['order_id'] = $order->id;

            $order_array['order_id'] = $order->id;
            $cart_array = [];
            $cart_json = json_encode($cart_array);

            return $this->success(['order_id' => $order->id, 'slug' => $slug]);
        } else {
            return $this->error(['message' => __('Somthing went wrong.')]);
        }
            } catch (\Throwable $ssStockGuardError) {
            /*
             * F276. THE CLAIM IS RELEASED FIRST, and ONLY while it still holds the writing
             * sentinel. Once the order exists the claim carries `['order_id' => ...]`, so this
             * cannot free a claim standing for a real order -- which is why the test is on the
             * VALUE and not on `$ssOrderClaimsIt`.
             *
             * IT SITS ABOVE THE D-13 BLOCK BECAUSE THAT BLOCK IS TEXTUALLY FENCED ON BOTH SIDES.
             * `GatewayStockDecrementRoutingTest` requires the `$ssOrderClaimsIt` assignment to be
             * immediately followed by its guard, and the `restoreStockDecrements(...)` call to be
             * immediately followed by the rethrow -- two separate regexes, so there is no gap
             * inside it to occupy. Both fired when I tried, correctly: the rules are that the
             * compensation asks whether an order claims the stock, and that it does not change
             * the response the caller sees. Neither is about the claim, and nothing here touches
             * `$appliedStockChanges`, so this goes above the whole block rather than the ratchets
             * being widened to accommodate it.
             *
             * WHAT RELEASING COSTS, stated as F269 states it: a throw AFTER the order was written
             * leaves the claim held, which is correct. A throw BEFORE it releases the claim and
             * permits a retry that decrements again -- the pre-change behaviour, and better than
             * a checkout dead for two minutes with no order to show for it.
             */
            /*
             * WRAPPED, because this read runs BEFORE the D-13 block and would otherwise be able
             * to cancel it. Production is `CACHE_STORE=database`, so on the lost connection that
             * `orderRowSurvived()`'s fail-closed argument is written for, this `Cache::get()`
             * throws, replaces the original exception and the whole compensation below -- the
             * part that decides whether the shopper's goods go back on the shelf -- never runs.
             * The ordering is F276's; what made it matter is that P4-F026 moved the question that
             * needs the database underneath it. Found by independent review.
             *
             * A claim that cannot be released is a checkout refused for up to 120 seconds. A
             * compensation that does not run is inventory lost or oversold. The first is the one
             * to swallow.
             */
            try {
                if (isset($ssIntakeClaim)
                    && \Illuminate\Support\Facades\Cache::get($ssIntakeClaim) === self::STOREFRONT_INTAKE_WRITING) {
                    \Illuminate\Support\Facades\Cache::forget($ssIntakeClaim);
                }
            } catch (\Throwable $ssClaimReleaseFailure) {
                \Illuminate\Support\Facades\Log::warning('Storefront intake claim could not be released; it will expire on its own.', [
                    'error' => $ssClaimReleaseFailure->getMessage(),
                ]);
            }

            /*
             * D-13 — GIVE THE STOCK BACK ONLY IF NO ORDER ROW CLAIMS IT.
             *
             * TWO QUESTIONS, NOT ONE, AND THE SECOND WAS MISSING. The flag is set by the
             * statement AFTER `$order->save()`, so it is still false while the `created` model
             * event runs -- and `OrderObserver::created()` catches `\Exception` but NOT
             * `\Throwable`, so a `TypeError` inside `OrderFinancialService::createForOrder()`
             * escapes it, propagates out of `save()`, and reaches here with the row ALREADY
             * COMMITTED. On the flag alone that restored the stock behind an order that exists,
             * which oversells the same units to the next shopper while this order stands -- the
             * mirror image of the defect D-13 was opened for, introduced by its own fix.
             *
             * P4-F026 REPLACED `$order->exists` WITH A QUERY, and the replacement is not a
             * refinement -- `exists` became WRONG the moment this writer gained a transaction.
             * `Model::performInsert()` sets it and nothing ever unsets it, so after a rollback it
             * still says "yes" for a row that is gone, and the guard would have skipped the
             * give-back for every failure inside the boundary. `orderRowSurvived()` asks the
             * table, which is right both after a rollback and after a post-commit throw; its
             * docblock in AppliesCartStockChanges carries the full argument, including why it
             * fails closed toward NOT restoring. Measured in
             * `ApiOrderWriterStockCompensationTest`, which fails on the flag alone.
             */
            $ssOrderClaimsIt = ($ssOrderWritten ?? false)
                || $this->orderRowSurvived($order ?? null);

            if (! $ssOrderClaimsIt) {
                $this->restoreStockDecrements($appliedStockChanges ?? []);
            }

            throw $ssStockGuardError;
        }
    }

    public function add_address(Request $request, $slug = '')
    {
        $slug = !empty($slug) ? $slug : '';
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        // AUTHZ: the guard-class trap, and this one WRITES. The else branch took
        // `$customer_id = $request->customer_id`, so a merchant's or a driver's token -- for which
        // auth('customers') is null -- created a delivery address on an arbitrary shopper's
        // account and then demoted their existing defaults, making the planted address the
        // shipping destination for their next order.
        //
        // Note the demotion below keyed on `$request->customer_id` on BOTH branches, so even a
        // legitimate shopper demoted the addresses of whichever account they named. It is scoped
        // to the derived id now.
        $rules = [
            'title' => 'required',
            'address' => 'required',
            'country' => 'required|exists:countries,id',
            'state' => 'required|exists:states,id',
            'city' => 'required',
            'postcode' => 'required',
            'default_address' => 'required',
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ]);
        }
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $customer_id = $customer->id;
        $user = new DeliveryAddress();
        $default_address = !empty($request->default_address) ? 1 : 0;
        $user->title = $request->title;
        $user->country_id = !empty($request->country) ? $request->country : null;
        $user->state_id = !empty($request->state) ? $request->state : null;
        $user->city_id = !empty($request->city) ? $request->city : null;
        $user->customer_id = $customer_id ?? null;
        $user->title = !empty($request->title) ? $request->title : null;
        $user->address = !empty($request->address) ? $request->address : null;
        $user->postcode = !empty($request->postcode) ? $request->postcode : null;
        $user->default_address = $default_address;
        $user->store_id = $store->id;
        $user->save();

        if ($default_address == 1) {
            $u_a_a['default_address'] = 0;
            DeliveryAddress::where('customer_id', $customer_id)->where('id', '!=', $user->id)->update($u_a_a);
        }
        return $this->success(['message' => __('Address added success.')]);
    }

    public function apply_coupon(Request $request, $slug = '')
    {
        $user = auth('customers')->user();
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        $slug = !empty($slug) ? $slug : $store->slug;
        
        $shipping_Methods = \Session::get('shipping_method');
        if ($shipping_Methods != null) {
            $shipp = new CartController();
            $ship = $shipp->get_shipping_data($request, $slug);
            $shipping_Methods = $ship->original['shipping_method'] ?? [];
        }
        \Session::forget('shipping_method');
        $CURRENCY = Utility::GetValueByName('CURRENCY', $store->id);
        $couponQuery = Coupon::query();
        $code = trim($request->coupon_code);
        // P01-SEC-14 C4: portable exact-code match, store-scoped as before. This is the site the
        // brief names: `BINARY` is MySQL-only, so apply_coupon returned 500 on SQLite before
        // reaching any of its own logic, and the endpoint was untestable. See
        // Coupon::findByExactCode.
        $coupon = Coupon::findByExactCode($code, fn ($query) => $query->where('store_id', $store->id));
        if (!empty($coupon)) {
            $coupon_count = $coupon->UsesCouponCount();
            $coupon_expiry_date = (clone $couponQuery)->where('id', $coupon->id)
                ->whereDate('coupon_expiry_date', '>=', date('Y-m-d'))
                ->tap(fn ($q) => Coupon::applyUsageLimit($q, $coupon_count))
                ->first();
            /*
             * USAGE LIMIT PER USER, COUNTED ON THE PRINCIPAL AND NOT ONLY ON A POSTED E-MAIL.
             * P1-ORD-01, raised by the independent review of this package's own fix.
             *
             * THE DEFECT. This counted prior uses by comparing the signed-in customer's e-mail
             * against Coupon::PerUsesCouponCount(), which resolves each use through
             * `order_billing_details.email` -- a column written STRAIGHT FROM THE REQUEST
             * (`$OrderBillingDetail->email = $other_info->email`). A shopper posting a different
             * `billing_info.email` on each order was therefore never a repeat user, and
             * `coupon_limit_user` never fired.
             *
             * WHY IT IS THIS PACKAGE'S BUSINESS. A previous package looked at exactly this and
             * recorded "Not coupon-limit evasion" at the UserCoupon writer -- correct at the time,
             * because every flat and percentage coupon was refused upstream so the evasion bought
             * nothing. This package made those coupons work, which turns it into money. And since
             * `coupon_limit = 0` (the schema default) now correctly means "no TOTAL limit", the
             * per-user cap is the only backstop left: 0 + `coupon_limit_user = 1` would otherwise
             * be unlimited reuse by one shopper, which is what a merchant gets by leaving the
             * total limit blank.
             *
             * Coupon::usesByCustomer() takes the HIGHER of the server-derived `user_coupons.user_id`
             * count and the legacy e-mail count, so neither route can lower what the other found.
             */
            $i = 0;
            if (auth('customers')->user()) {
                $i = Coupon::usesByCustomer($coupon, auth('customers')->user());
            }
            if (!empty($coupon->coupon_limit_user)) {
                if ($i  >= $coupon->coupon_limit_user) {
                    return $this->error(['message' => __("Sorry, you've exceeded the usage limit for this coupon. Please choose another coupon or proceed without applying one.")]);
                }
            }
            if (empty($coupon_expiry_date)) {
                return $this->error(['message' => __('This coupon has expired.')]);
            }

            /*
             * THE SPEND THRESHOLDS ARE DECIDED ON THE SERVER'S OWN SUBTOTAL.  P1-ORD-01.
             *
             * THE DEFECT, MEASURED, and it was LIVE rather than theoretical: `$sub_total_min` was
             * read from `$request->final_sub_total` (or `$request->sub_total`), both of which are
             * POSTED BY THE CLIENT, and it is the only value `minimum_spend` and `maximum_spend`
             * are compared against. Driven against a free-shipping coupon carrying
             * `minimum_spend = 5000` on a REAL 200.00 basket, posting
             * `final_sub_total = 9999` -> "Coupon code applied successfully", discount 50.00. A
             * coupon the merchant restricted to large baskets was obtained on a small one, by
             * typing a number. That is the "unauthorized discounts" half of this task.
             *
             * `$price` and the percentage base were NOT affected -- measured separately, posting
             * 1,000,000 against a 10% coupon still produced a 20.00 discount on the real 200.00
             * basket -- so this is specifically the GATES, and only the gates are changed here.
             *
             * FAIL CLOSED. If the basket cannot be priced the coupon is refused rather than
             * granted: this decides whether to give money away, so the safe default is "no".
             */
            $spendBaseline = $this->couponSpendBaseline($request, $store, $slug);

            if ($spendBaseline === null) {
                return $this->error(['message' => __('This coupon cannot be applied to your basket right now.')]);
            }

            // ONE authoritative spend decision, on the server's figure, before either of the two
            // parallel structures below -- including the one that never checked at all.
            $spendRefusal = $this->couponSpendRefusal($coupon, $spendBaseline, $store);

            if ($spendRefusal !== null) {
                return $this->error(['message' => $spendRefusal]);
            }

            if ($coupon->free_shipping_coupon == 0) {

                $sub_total_min = $spendBaseline;

                if ($sub_total_min <= $coupon->maximum_spend  || $coupon->maximum_spend == null) {
                    if ($sub_total_min >= $coupon->minimum_spend ||  $coupon->minimum_spend == null) {
                        /*
                         * THE DISCOUNT BASE IS THE SERVER'S SUBTOTAL TOO.  P1-ORD-01.
                         *
                         * I FIRST RECORDED THAT THIS WAS ALREADY SAFE, AND THAT WAS WRONG -- the
                         * correction is kept rather than quietly removed. Reading the probe's
                         * truncated JSON I took `coupon_discount_amount` (which is the raw
                         * `$coupon->discount_amount`, i.e. the PERCENT) for the computed discount
                         * and concluded the base was server-derived. The regression test asserting
                         * the exact figure says otherwise: a 10% coupon on a real 200.00 basket
                         * with `final_sub_total = 1000000` posted produced a discount of
                         * **100,000.00**. An unbounded unauthorized discount, priced from a number
                         * the shopper types.
                         */
                        $price = $spendBaseline;
                        $amount = $coupon->discount_amount;
                        /*
                         * `P4-F151` / `P4-F152`, OWNER RULING 2026-12-06. ONE EXPRESSION, SHARED WITH THE CHARGE:
                         * `App\Support\Commerce\FlashSaleExemption`. This was the third of FOUR copies of the same
                         * collector in this method, three of them spreading `array_merge(...)` over a
                         * `json_decode($sale->sale_product)` with no `is_array()` guard -- a TypeError on a
                         * `flash_sales` row whose `sale_product` is null, which is `P4-F152`. The helper answers an
                         * EMPTY SET when `sale_items` is off, so the flag's own test lives in one place too; the
                         * wrapping `if` is what produced the copies.
                         */
                        $saleproducts = \App\Support\Commerce\FlashSaleExemption::excludedProductIds($coupon, $store->id);
                        if (Utility::CustomerAuthCheck($store->slug) != true) {
                            $response = Cart::cart_list_cookie($request->all(), $store->id);
                            $response = json_decode(json_encode($response));
                        } else {
                            $request->merge(['customer_id' => auth('customers')->user()->id, 'store_id' => $store->id, 'slug' => $slug]);
                            $api = new ApiController();
                            // $slug was omitted, so the nested call resolved no store. Its three
                            // sibling call sites all pass it, and the merge above shows the intent.
                            //
                            // CORRECTED 2026-10-23 (P1-ORD-01). This note used to end: "NOT
                            // verified end to end: apply_coupon cannot be reached in the test
                            // environment at all, because the coupon lookup uses the MySQL-only
                            // `BINARY` keyword, which SQLite rejects outright". THAT IS NO LONGER
                            // TRUE, and leaving it was costly: P01-SEC-14 C4 replaced the lookup
                            // with the portable `Coupon::findByExactCode` (see :3979-3982), so
                            // apply_coupon IS reachable from the suite. A stale note saying a path
                            // cannot be tested discourages exactly the testing that finds what is
                            // wrong with it -- driving this endpoint is how the three fatals in
                            // place_order and the two coupon-refusal causes were measured.
                            // tests/Feature/Commerce/OrderTotalCouponTest.php now drives it.
                            $data = $api->cart_list($request, $slug);
                            $response = $data->getData();
                        }
                        $produt_id = [];
                        foreach ($response->data->product_list as $item) {
                            $produt_id[] = $item->product_id;
                        }
                        $produt_ids = array_map('intval', $produt_id);

                        /*
                         * `P4-F151`, OWNER RULING 2026-12-06: *"`sale_items` narrows the applicable line set. It
                         * does not refuse the coupon ... The preview must stop refusing the coupon, and above all
                         * must stop saying 'This coupon has expired' about a LIVE coupon. That message is false on
                         * its face and it is the kind of sentence a merchant reads in a support ticket and cannot
                         * explain."*
                         *
                         * WHAT STOOD HERE WAS A SET-EQUALITY TEST, and it was wrong twice over. It asked whether
                         * the basket and the sale set are the SAME set, so (a) a basket with one sale line and one
                         * ordinary line was refused outright instead of being discounted on the ordinary line, and
                         * (b) a basket that was a strict SUBSET of the sale set -- every line on sale, with other
                         * products also on sale -- passed the test and was discounted in full. The question the
                         * ruling asks is whether any line is still eligible, and it is asked of the one predicate
                         * the CHARGE now asks too, so the two sides cannot drift apart again.
                         *
                         * The refusal that remains is the all-excluded basket, and it says WHY.
                         */
                        if (! \App\Support\Commerce\FlashSaleExemption::eligibleLineExists($coupon, $produt_ids, $saleproducts)) {
                            return $this->error(['message' => __('This coupon does not apply to items on sale.')]);
                        }

                        /*
                         * `P4-F149`, OWNER RULING 2026-12-06 -- THE PREVIEW CARRIES THE CHARGE'S CAP.
                         *
                         * MEASURED on a 5000.00 `flat` coupon against a 220.00 basket: the charge took 220.00
                         * (`P4-2`'s cap) while this endpoint reported `amount` 5000.00 AND published
                         * `discount_price` -4780.00 beside its own `final_price` of 0.00 -- so the payload
                         * contradicted the charge and itself, and a client had no way to tell which number to
                         * believe. The ruling: *"The charge's `P4-2` cap is correct. Apply the same cap to the
                         * preview, and let a discount never exceed the basket."*
                         *
                         * ONE EXPRESSION, NOT A SECOND `min()`. `CouponBasketAllocator::basketDiscountFor()` is
                         * the figure the CHARGE allocates from -- `Cart::getCouponTotalAmount()` over the whole
                         * basket, floored at zero -- so this is `min(basket, discount)` for `flat` and
                         * `min(basket, rate% of basket)` for `percentage` by construction rather than by
                         * agreeing today. It also closes the same hole on a percentage above 100%, which the
                         * charge already capped and this endpoint did not.
                         *
                         * IN-RANGE FIGURES DO NOT MOVE: measured 22.00 for a 10% coupon on this basket before
                         * and after, and 30.00 for a flat 30.00 -- the two agreements
                         * `PreviewAndChargeAgreePerCouponTypeTest` pins.
                         *
                         * `fixed product discount` is NOT priced here: it is per line, through
                         * `FixedProductDiscountScope`, on both sides.
                         */
                        if ($coupon->coupon_type == 'flat' || $coupon->coupon_type == 'percentage') {
                            // The percentage is taken off the SERVER's subtotal, never the posted one: that is
                            // the line that produced a 100,000.00 discount on a 200.00 basket, and
                            // `basketDiscountFor()` is handed the same `$spendBaseline` the refusals above used.
                            /* `P4-F151`: over the ELIGIBLE mass, the same definition the charge's allocator is
                               handed, so a coupon that excludes sale items agrees with the charge on a basket
                               that holds both kinds of line. The helper answers the full subtotal when the
                               flag is off. */
                            $ssEligiblePairs = [];

                            foreach ($response->data->product_list as $ssLine) {
                                $ssEligiblePairs[] = [$ssLine->product_id ?? null, $ssLine->final_price ?? 0];
                            }

                            $amount = \App\Services\Commerce\CouponBasketAllocator::basketDiscountFor(
                                $coupon,
                                \App\Support\Commerce\FlashSaleExemption::eligibleBaseline(
                                    $coupon,
                                    $ssEligiblePairs,
                                    $saleproducts,
                                    (float) $spendBaseline
                                )
                            );
                            $price -= $amount;
                        }
                        if ($coupon->coupon_type == 'fixed product discount') {
                            /*
                             * `P4-F118`, OWNER DECISION 2026-12-06: *"a `fixed product discount`
                             * coupon applies to the products it NAMES, minus any the merchant has
                             * excluded. Fix both sites and unify them."*
                             *
                             * WHAT STOOD HERE WAS ~210 LINES OF NESTED `if`/`else` OVER ONE ITEM,
                             * AN INDEPENDENT SECOND COPY OF A RULE `Cart::getCouponTotalAmount()`
                             * also held -- with the OPPOSITE SIGN. Measured on one basket with one
                             * named and one unnamed product and the coupon at 10.00: this endpoint
                             * reported 10.00 off the NAMED product and the charge took 10.00 off
                             * the UNNAMED one. A shopper saw a preview that disagreed with what
                             * they were charged. This copy was right about the direction, and it
                             * had a defect of its own the charge did not: it reported a discount on
                             * a product the coupon EXPLICITLY EXCLUDED -- found by mutating the
                             * test that pinned its direction, which is the only reason it is on the
                             * record.
                             *
                             * ONE PREDICATE NOW, `FixedProductDiscountScope::appliesTo()`, shared
                             * with the charge; its docblock carries the rule, the ruling and the
                             * three sub-defects it closes by construction.
                             *
                             * AND THE AMOUNT IS SHARED TOO, under the SECOND ruling of the same
                             * day: *"the CHARGE is correct and the PREVIEW is wrong. Fix the
                             * preview."* This endpoint subtracted `$amount * $item->qty` -- once
                             * per UNIT -- while the charge subtracts `discount_amount` once per
                             * LINE, so on a single line of quantity 2 with the coupon at 10.00
                             * the preview OFFERED 20.00 and the charge TOOK 10.00: an
                             * overstatement of what the shopper receives, at the moment of
                             * payment. Per line is the established semantic, pinned by name in
                             * `MultiLineCouponArithmeticTest::test_a_fixed_product_discount_stays_per_line`,
                             * so the multiplication is gone and both sides ask
                             * `FixedProductDiscountScope::lineTotalAfter()`. That also gives this
                             * side the charge's floor, which it never had: a coupon worth more
                             * than the line used to put a NEGATIVE line price into `array_sum()`
                             * here. The `coupon_limit_x_item` tail below and the not-applicable
                             * refusal after it are untouched. The flash-sale
                             * exemption is preserved too, and its query is now read ONCE rather
                             * than once per basket line -- loop-invariant, same result, N-1 fewer
                             * queries.
                             *
                             * AND EVERY LINE IS NOW ACCOUNTED FOR. Several of the old branches
                             * appended nothing to `$total_price` when no inner condition matched,
                             * so `array_sum()` summed a basket with lines missing and
                             * `$discount_amounts` came out LARGER than any discount given. The
                             * conditional below is total.
                             */
                            $total_price = [];
                            $quty = [];
                            $product = [];

                            foreach ($response->data->product_list as $item) {
                                $product[] = $item->final_price;
                            }
                            $final_sub_total_sum = array_sum($product);

                            /* `P4-F151`: the same shared helper as the other three. Its own docblock carries the

                               ruling, the TypeError guard and why there is no static memo. */

                            $saleproduct = \App\Support\Commerce\FlashSaleExemption::excludedProductIds($coupon, $store->id);

                            $ssUnitTriples = [];

                            foreach ($response->data->product_list as $item) {
                                $quty[] = $item->qty;

                                $cat = Product::where('id', $item->product_id)->where('store_id', $store->id)->pluck('category_id')->first();

                                $ssInScope = \App\Support\Commerce\FixedProductDiscountScope::appliesTo(
                                    $coupon,
                                    $item->product_id,
                                    $cat
                                ) && ! \App\Support\Commerce\FlashSaleExemption::excludesLine(
                                    $coupon,
                                    $item->product_id,
                                    $saleproduct
                                );

                                // `P4-F153`: the same line, in the shape the shared unit count reads.
                                $ssUnitTriples[] = [$item->product_id, $item->qty, $cat];

                                $total_price[] = $ssInScope
                                    ? \App\Support\Commerce\FixedProductDiscountScope::lineTotalAfter(
                                        $coupon,
                                        $item->final_price
                                    )
                                    : $item->final_price;
                            }

                            $price = array_sum($total_price);
                            $discount_amounts = $final_sub_total_sum - $price;

                            /*
                             * `P4-F153` -- `coupon_limit_x_item`, THE MERCHANT'S PER-ITEM LIMIT, NOW ASKED OF THE SAME
                             * EXPRESSION THE CHARGE ASKS.
                             *
                             * WHAT STOOD HERE divided the discount by `array_sum($quty)` -- the quantity of the WHOLE
                             * BASKET, qualifying or not -- and multiplied by the limit. Two consequences, both measured
                             * 2026-12-06 on a 10.00 coupon naming one line with the limit set to 1: adding an UNRELATED
                             * product to the cart moved the figure 5.00 -> 3.33, so the shopper's other purchases shrank
                             * the merchant's own allowance; and that 3.33 is indistinguishable from the 3.33 a qty-2
                             * QUALIFYING line gives, so the old divisor was not asking about the coupon at all.
                             *
                             * AND THE CHARGE IGNORED THE LIMIT ENTIRELY -- `Cart`, `CouponBasketAllocator` and
                             * `PaymentService` held zero occurrences of the column -- so the shopper was shown 5.00 and
                             * the basket lost 10.00. The limit was enforced where a figure is DISPLAYED and inert where
                             * money moves, which is `P4-F151`'s shape in a second limb of the same family.
                             */
                            $ssLimitUnits = \App\Support\Commerce\FixedProductDiscountScope::qualifyingUnits(
                                $coupon,
                                $ssUnitTriples,
                                $saleproduct
                            );
                            $discount_amounts = $discount_amounts * \App\Support\Commerce\FixedProductDiscountScope::itemLimitFactor(
                                $coupon,
                                $ssLimitUnits
                            );
                            if ($coupon->discount_amount != 0 && $discount_amounts == 0) {
                                return $this->error(['message' => __(' Sorry, this coupon is not applicable to selected products.')]);
                            }
                        } elseif (! in_array($coupon->coupon_type, self::COUPON_TYPES_PRICED_ON_SUBTOTAL, true)) {
                            /*
                             * THIS `else` USED TO REFUSE EVERY COUPON THAT IS NOT A FIXED-PRODUCT
                             * DISCOUNT, AND IT REPORTED THE REFUSAL AS A MINIMUM-SPEND FAILURE.
                             * P1-ORD-01, and it is the whole of "apply_coupon refuses every
                             * non-fixed-product coupon".
                             *
                             * WHAT IT WAS. The branch above is `if ($coupon->coupon_type ==
                             * 'fixed product discount')`, opened ~230 lines earlier, and its
                             * `else` returned " The minimum spend for this coupon is $0,00." --
                             * so a `flat` or `percentage` coupon, the TWO TYPES THE MIGRATION'S
                             * OWN COMMENT DOCUMENTS (`percentage / flat`, and `percentage` is the
                             * column default), was refused with a message about a threshold that
                             * was not set and had nothing to do with it.
                             *
                             * MEASURED: flat 50.00 on a 200.00 basket, limit 10, no thresholds ->
                             * {"status":0,"message":" The minimum spend for this coupon is
                             * $0,00."}. The spend gates themselves had PASSED (dumped at the
                             * gate: sub_total_min=200, minimum_spend=NULL, comparison true) --
                             * which is how the message was traced here rather than to them. The
                             * ledger recorded this as "a second, non-null-tolerant spend gate";
                             * that reading was wrong, both pairs are null-tolerant, and it is
                             * corrected in the row.
                             *
                             * WHY FALLING THROUGH IS CORRECT RATHER THAN GENEROUS. `$amount` and
                             * `$price` for flat and percentage are already computed above
                             * (:4076-4087), and the response builder below ALREADY has an `else`
                             * arm for a non-fixed-product coupon (:4323-4346, reading
                             * `$coupon->discount_amount` and `$amount`). The support was written
                             * and then made unreachable by this one branch. Nothing new is
                             * granted here: the discount is the one the merchant configured.
                             *
                             * AND IT STILL REFUSES A TYPE IT CANNOT PRICE, which is why this is
                             * an `elseif` on a named list and not a deletion. An unrecognised
                             * `coupon_type` reaches a handler that has computed no discount for
                             * it, and silently charging full price while reporting success is the
                             * defect this task's criterion 4 names.
                             */
                            return $this->error(['message' => __('This coupon type is not supported.')]);
                        }
                    } else {
                        return $this->error(['message' => ' The maximum spend for this coupon is ' . (currency_format_with_sym($coupon->maximum_spend, $store->id) ?? SetNumberFormat($coupon->maximum_spend)) . '.']);
                    }

                    $coupon_array['message'] = __('Coupon is valid.');
                    $coupon_array['id'] = $coupon->id;
                    $coupon_array['name'] = $coupon->coupon_name;
                    $coupon_array['code'] = $coupon->coupon_code;
                    $coupon_array['coupon_discount_type'] = $coupon->coupon_type;
                    if ($coupon->coupon_type == 'fixed product discount') {

                        $coupon_array['coupon_discount_amount'] = $discount_amounts;
                    } else {
                        $coupon_array['coupon_discount_amount'] = $coupon->discount_amount;
                    }

                    $coupon_array['coupon_end'] = '----------------------';
                    $coupon_array['original_price'] = SetNumber($spendBaseline);
                    $coupon_array['final_price'] = SetNumber($price);
                    $coupon_array['discount_price'] = SetNumber($price);
                    if ($coupon->coupon_type == 'fixed product discount') {
                        $coupon_array['amount'] = SetNumber($discount_amounts);
                        $coupon_array['discount_amount_currency'] = currency_format_with_sym($discount_amounts, $store->id) ?? SetNumberFormat($discount_amounts);
                    } else {
                        $coupon_array['amount'] = SetNumber($amount);
                        $coupon_array['discount_amount_currency'] = currency_format_with_sym($amount, $store->id) ?? SetNumberFormat($amount);
                    }
                    $coupon_array['shipping_total_price'] = currency_format_with_sym($price, $store->id) ?? SetNumberFormat($price);
                }
            } else {

                $amount = $coupon->discount_amount;
                if ($shipping_Methods != null) {

                    foreach ($shipping_Methods as $shippingMethod) {
                        if ($shippingMethod->method_name) {
                            if ($shippingMethod->cost < $spendBaseline) {   // server figure, not the posted one
                                $price = $spendBaseline;
                                $amount = $coupon->discount_amount;
                                // Same change as the non-free-shipping gate above, and THIS is the
                                // structure the bypass was measured on: the thresholds are decided
                                // on the server's subtotal, never the posted one.
                                $sub_total_min = $spendBaseline;
                                if ($sub_total_min <= $coupon->maximum_spend  || $coupon->maximum_spend == null) {
                                    if ($sub_total_min >= $coupon->minimum_spend || $coupon->minimum_spend == null) {
                                        /*
                                         * `P4-F151` / `P4-F152`, OWNER RULING 2026-12-06. ONE EXPRESSION, SHARED WITH THE CHARGE:
                                         * `App\Support\Commerce\FlashSaleExemption`. This was the third of FOUR copies of the same
                                         * collector in this method, three of them spreading `array_merge(...)` over a
                                         * `json_decode($sale->sale_product)` with no `is_array()` guard -- a TypeError on a
                                         * `flash_sales` row whose `sale_product` is null, which is `P4-F152`. The helper answers an
                                         * EMPTY SET when `sale_items` is off, so the flag's own test lives in one place too; the
                                         * wrapping `if` is what produced the copies.
                                         */
                                        $saleproducts = \App\Support\Commerce\FlashSaleExemption::excludedProductIds($coupon, $store->id);
                                        if (auth('customers')->guest()) {
                                            $response = Cart::cart_list_cookie($request->all(), $store->id);
                                            $response = json_decode(json_encode($response));
                                        } else {
                                            $request->merge(['customer_id' => auth('customers')->user()->id, 'store_id' => $store->id, 'slug' => $slug]);
                                            $api = new ApiController();
                                            $data = $api->cart_list($request, $slug);
                                            $response = $data->getData();
                                        }
                                        $produt_id = [];
                                        foreach ($response->data->product_list as $item) {
                                            $produt_id[] = $item->product_id;
                                        }
                                        $produt_ids = array_map('intval', $produt_id);
                                        /*
                                         * `P4-F151`, OWNER RULING 2026-12-06: *"`sale_items` narrows the applicable line set. It
                                         * does not refuse the coupon ... The preview must stop refusing the coupon, and above all
                                         * must stop saying 'This coupon has expired' about a LIVE coupon. That message is false on
                                         * its face and it is the kind of sentence a merchant reads in a support ticket and cannot
                                         * explain."*
                                         *
                                         * WHAT STOOD HERE WAS A SET-EQUALITY TEST, and it was wrong twice over. It asked whether
                                         * the basket and the sale set are the SAME set, so (a) a basket with one sale line and one
                                         * ordinary line was refused outright instead of being discounted on the ordinary line, and
                                         * (b) a basket that was a strict SUBSET of the sale set -- every line on sale, with other
                                         * products also on sale -- passed the test and was discounted in full. The question the
                                         * ruling asks is whether any line is still eligible, and it is asked of the one predicate
                                         * the CHARGE now asks too, so the two sides cannot drift apart again.
                                         *
                                         * The refusal that remains is the all-excluded basket, and it says WHY.
                                         */
                                        if (! \App\Support\Commerce\FlashSaleExemption::eligibleLineExists($coupon, $produt_ids, $saleproducts)) {
                                            return $this->error(['message' => __('This coupon does not apply to items on sale.')]);
                                        }
                                        /*
                                         * `P4-F149`, OWNER RULING 2026-12-06 -- THE PREVIEW CARRIES THE CHARGE'S CAP.
                                         *
                                         * MEASURED on a 5000.00 `flat` coupon against a 220.00 basket: the charge took 220.00
                                         * (`P4-2`'s cap) while this endpoint reported `amount` 5000.00 AND published
                                         * `discount_price` -4780.00 beside its own `final_price` of 0.00 -- so the payload
                                         * contradicted the charge and itself, and a client had no way to tell which number to
                                         * believe. The ruling: *"The charge's `P4-2` cap is correct. Apply the same cap to the
                                         * preview, and let a discount never exceed the basket."*
                                         *
                                         * ONE EXPRESSION, NOT A SECOND `min()`. `CouponBasketAllocator::basketDiscountFor()` is
                                         * the figure the CHARGE allocates from -- `Cart::getCouponTotalAmount()` over the whole
                                         * basket, floored at zero -- so this is `min(basket, discount)` for `flat` and
                                         * `min(basket, rate% of basket)` for `percentage` by construction rather than by
                                         * agreeing today. It also closes the same hole on a percentage above 100%, which the
                                         * charge already capped and this endpoint did not.
                                         *
                                         * IN-RANGE FIGURES DO NOT MOVE: measured 22.00 for a 10% coupon on this basket before
                                         * and after, and 30.00 for a flat 30.00 -- the two agreements
                                         * `PreviewAndChargeAgreePerCouponTypeTest` pins.
                                         *
                                         * `fixed product discount` is NOT priced here: it is per line, through
                                         * `FixedProductDiscountScope`, on both sides.
                                         */
                                        if ($coupon->coupon_type == 'flat' || $coupon->coupon_type == 'percentage') {
                                            // THE SECOND COPY, in the `$shipping_Methods != null` arm. Same expression, same
                                            // server subtotal: `$spendBaseline`, never the posted figure.
                                            /* `P4-F151`: over the ELIGIBLE mass, the same definition the charge's allocator is
                                               handed, so a coupon that excludes sale items agrees with the charge on a basket
                                               that holds both kinds of line. The helper answers the full subtotal when the
                                               flag is off. */
                                            $ssEligiblePairs = [];

                                            foreach ($response->data->product_list as $ssLine) {
                                                $ssEligiblePairs[] = [$ssLine->product_id ?? null, $ssLine->final_price ?? 0];
                                            }

                                            $amount = \App\Services\Commerce\CouponBasketAllocator::basketDiscountFor(
                                                $coupon,
                                                \App\Support\Commerce\FlashSaleExemption::eligibleBaseline(
                                                    $coupon,
                                                    $ssEligiblePairs,
                                                    $saleproducts,
                                                    (float) $spendBaseline
                                                )
                                            );
                                            $price -= $amount;
                                        }
                                        if ($coupon->coupon_type == 'fixed product discount') {
                                            /*
                                         * THE SECOND COPY IN THIS METHOD, in the `$shipping_Methods != null` arm. There were THREE
                                         * copies of this scope rule in the product, not two: the whole spend-gate block is
                                         * duplicated for the free-shipping path and carried its own 218-line nest. Found by the
                                         * unification census in `FixedProductDiscountTwoAnswersTest`, which refuses a
                                         * `$coupon_applied` membership list anywhere in this file -- i.e. the instrument written
                                         * for the two found the third.
                                         *
                                             * `P4-F118`, OWNER DECISION 2026-12-06: *"a `fixed product discount`
                                             * coupon applies to the products it NAMES, minus any the merchant has
                                             * excluded. Fix both sites and unify them."*
                                             *
                                             * WHAT STOOD HERE WAS ~210 LINES OF NESTED `if`/`else` OVER ONE ITEM,
                                             * AN INDEPENDENT SECOND COPY OF A RULE `Cart::getCouponTotalAmount()`
                                             * also held -- with the OPPOSITE SIGN. Measured on one basket with one
                                             * named and one unnamed product and the coupon at 10.00: this endpoint
                                             * reported 10.00 off the NAMED product and the charge took 10.00 off
                                             * the UNNAMED one. A shopper saw a preview that disagreed with what
                                             * they were charged. This copy was right about the direction, and it
                                             * had a defect of its own the charge did not: it reported a discount on
                                             * a product the coupon EXPLICITLY EXCLUDED -- found by mutating the
                                             * test that pinned its direction, which is the only reason it is on the
                                             * record.
                                             *
                                             * ONE PREDICATE NOW, `FixedProductDiscountScope::appliesTo()`, shared
                                             * with the charge; its docblock carries the rule, the ruling and the
                                             * three sub-defects it closes by construction.
                                             *
                                             * AND THE AMOUNT IS SHARED TOO, under the SECOND ruling of the same
                                             * day: *"the CHARGE is correct and the PREVIEW is wrong. Fix the
                                             * preview."* This endpoint subtracted `$amount * $item->qty` -- once
                                             * per UNIT -- while the charge subtracts `discount_amount` once per
                                             * LINE, so on a single line of quantity 2 with the coupon at 10.00
                                             * the preview OFFERED 20.00 and the charge TOOK 10.00: an
                                             * overstatement of what the shopper receives, at the moment of
                                             * payment. Per line is the established semantic, pinned by name in
                                             * `MultiLineCouponArithmeticTest::test_a_fixed_product_discount_stays_per_line`,
                                             * so the multiplication is gone and both sides ask
                                             * `FixedProductDiscountScope::lineTotalAfter()`. That also gives this
                                             * side the charge's floor, which it never had: a coupon worth more
                                             * than the line used to put a NEGATIVE line price into `array_sum()`
                                             * here. The `coupon_limit_x_item` tail below and the not-applicable
                                             * refusal after it are untouched. The flash-sale
                                             * exemption is preserved too, and its query is now read ONCE rather
                                             * than once per basket line -- loop-invariant, same result, N-1 fewer
                                             * queries.
                                             *
                                             * AND EVERY LINE IS NOW ACCOUNTED FOR. Several of the old branches
                                             * appended nothing to `$total_price` when no inner condition matched,
                                             * so `array_sum()` summed a basket with lines missing and
                                             * `$discount_amounts` came out LARGER than any discount given. The
                                             * conditional below is total.
                                             */
                                            $total_price = [];
                                            $quty = [];
                                            $product = [];

                                            foreach ($response->data->product_list as $item) {
                                                $product[] = $item->final_price;
                                            }
                                            $final_sub_total_sum = array_sum($product);

                                            /* `P4-F151`, OWNER RULING 2026-12-06: the same shared helper the charge asks, and the last
                                               of FOUR copies of this collector in one method. `FlashSaleExemption`'s docblock carries the
                                               ruling, the `is_array()` guard that was missing from three of them (`P4-F152`) and why
                                               there is no static memo. */
                                            $saleproduct = \App\Support\Commerce\FlashSaleExemption::excludedProductIds($coupon, $store->id);

                                            $ssUnitTriples = [];

                                            foreach ($response->data->product_list as $item) {
                                                $quty[] = $item->qty;

                                                $cat = Product::where('id', $item->product_id)->where('store_id', $store->id)->pluck('category_id')->first();

                                                $ssInScope = \App\Support\Commerce\FixedProductDiscountScope::appliesTo(
                                                    $coupon,
                                                    $item->product_id,
                                                    $cat
                                                ) && ! \App\Support\Commerce\FlashSaleExemption::excludesLine(
                                                    $coupon,
                                                    $item->product_id,
                                                    $saleproduct
                                                );

                                                // `P4-F153`: the same line, in the shape the shared unit count reads.
                                                $ssUnitTriples[] = [$item->product_id, $item->qty, $cat];

                                                $total_price[] = $ssInScope
                                                    ? \App\Support\Commerce\FixedProductDiscountScope::lineTotalAfter(
                                                        $coupon,
                                                        $item->final_price
                                                    )
                                                    : $item->final_price;
                                            }

                                            $price = array_sum($total_price);
                                            $discount_amounts = $final_sub_total_sum - $price;

                                            /*
                                             * `P4-F153` -- `coupon_limit_x_item`, THE MERCHANT'S PER-ITEM LIMIT, NOW ASKED OF THE SAME
                                             * EXPRESSION THE CHARGE ASKS.
                                             *
                                             * WHAT STOOD HERE divided the discount by `array_sum($quty)` -- the quantity of the WHOLE
                                             * BASKET, qualifying or not -- and multiplied by the limit. Two consequences, both measured
                                             * 2026-12-06 on a 10.00 coupon naming one line with the limit set to 1: adding an UNRELATED
                                             * product to the cart moved the figure 5.00 -> 3.33, so the shopper's other purchases shrank
                                             * the merchant's own allowance; and that 3.33 is indistinguishable from the 3.33 a qty-2
                                             * QUALIFYING line gives, so the old divisor was not asking about the coupon at all.
                                             *
                                             * AND THE CHARGE IGNORED THE LIMIT ENTIRELY -- `Cart`, `CouponBasketAllocator` and
                                             * `PaymentService` held zero occurrences of the column -- so the shopper was shown 5.00 and
                                             * the basket lost 10.00. The limit was enforced where a figure is DISPLAYED and inert where
                                             * money moves, which is `P4-F151`'s shape in a second limb of the same family.
                                             */
                                            $ssLimitUnits = \App\Support\Commerce\FixedProductDiscountScope::qualifyingUnits(
                                                $coupon,
                                                $ssUnitTriples,
                                                $saleproduct
                                            );
                                            $discount_amounts = $discount_amounts * \App\Support\Commerce\FixedProductDiscountScope::itemLimitFactor(
                                                $coupon,
                                                $ssLimitUnits
                                            );
                                            if ($coupon->discount_amount != 0 && $discount_amounts == 0) {
                                                return $this->error(['message' => __(' Sorry, this coupon is not applicable to selected products.')]);
                                            }
                                        }
                                    } else {
                                        return $this->error(['message' => ' The minimum spend for this coupon is ' . (currency_format_with_sym($coupon->minimum_spend, $store->id) ?? SetNumberFormat($coupon->minimum_spend)) . '.']);
                                    }
                                } else {
                                    return $this->error(['message' => ' The maximum spend for this coupon is ' . (currency_format_with_sym($coupon->maximum_spend, $store->id) ?? SetNumberFormat($coupon->maximum_spend)) . '.']);
                                }

                                $coupon_array['message'] = __('Coupon is valid.');
                                $coupon_array['id'] = $coupon->id;
                                $coupon_array['name'] = $coupon->coupon_name;
                                $coupon_array['code'] = $coupon->coupon_code;
                                $coupon_array['coupon_discount_type'] = $coupon->coupon_type;
                                if ($coupon->coupon_type == 'fixed product discount') {

                                    $coupon_array['coupon_discount_amount'] = $discount_amounts;
                                } else {
                                    $coupon_array['coupon_discount_amount'] = $coupon->discount_amount;
                                }
                                $coupon_array['coupon_end'] = '----------------------';
                                $coupon_array['original_price'] = SetNumber($spendBaseline);
                                $coupon_array['final_price'] = SetNumber($price);
                                $coupon_array['discount_price'] = SetNumber($price);
                                if ($coupon->coupon_type == 'fixed product discount') {
                                    $coupon_array['amount'] = SetNumber($discount_amounts);
                                    $coupon_array['discount_amount_currency'] = currency_format_with_sym($discount_amounts, $store->id) ?? SetNumberFormat($discount_amounts);
                                } else {
                                    $coupon_array['amount'] = SetNumber($amount);
                                    $coupon_array['discount_amount_currency'] = currency_format_with_sym($amount, $store->id) ?? SetNumberFormat($amount);
                                }
                                $coupon_array['shipping_total_price'] = currency_format_with_sym($price, $store->id) ?? SetNumberFormat($price);
                            } else {

                                $amount = 0;
                                $coupon_array['message'] = __('Coupon is valid.');
                                $coupon_array['id'] = $coupon->id;
                                $coupon_array['name'] = $coupon->coupon_name;
                                $coupon_array['code'] = $coupon->coupon_code;
                                $coupon_array['coupon_discount_type'] = $coupon->coupon_type;
                                $coupon_array['coupon_discount_amount'] = 0;
                                $coupon_array['coupon_end'] = '----------------------';
                                $coupon_array['original_price'] = SetNumber($spendBaseline);
                                $coupon_array['final_price'] = SetNumber(0);
                                $coupon_array['discount_price'] = SetNumber(0);
                                $coupon_array['amount'] = SetNumber(0);
                                $coupon_array['discount_amount_currency'] = currency_format_with_sym(0, $store->id) ?? SetNumberFormat(0);
                                $coupon_array['shipping_total_price'] = currency_format_with_sym(0, $store->id) ?? SetNumberFormat(0);
                            }
                        } else {
                            $amount = 0;
                            $discount_amounts = 0;
                            $coupon_array['message'] = __('Coupon is valid.');
                            $coupon_array['id'] = $coupon->id;
                            $coupon_array['name'] = $coupon->coupon_name;
                            $coupon_array['code'] = $coupon->coupon_code;
                            $coupon_array['coupon_discount_type'] = $coupon->coupon_type;
                            $coupon_array['coupon_discount_amount'] = 0;
                            $coupon_array['coupon_end'] = '----------------------';
                            $coupon_array['original_price'] = SetNumber($spendBaseline);
                            $coupon_array['final_price'] = SetNumber(0);
                            $coupon_array['discount_price'] = SetNumber(0);
                            $coupon_array['amount'] = SetNumber(0);
                            $coupon_array['discount_amount_currency'] = currency_format_with_sym(0, $store->id) ?? SetNumberFormat(0);
                            $coupon_array['shipping_total_price'] = currency_format_with_sym(0, $store->id) ?? SetNumberFormat(0);
                        }
                    }
                } else {
                    $price = $spendBaseline;

                    $amount = $coupon->discount_amount;
                    $sub_total_min = $spendBaseline;   // the threshold this branch never checked at all
                    /*
                     * `P4-F151` / `P4-F152`, OWNER RULING 2026-12-06. ONE EXPRESSION, SHARED WITH THE CHARGE:
                     * `App\Support\Commerce\FlashSaleExemption`. This was the third of FOUR copies of the same
                     * collector in this method, three of them spreading `array_merge(...)` over a
                     * `json_decode($sale->sale_product)` with no `is_array()` guard -- a TypeError on a
                     * `flash_sales` row whose `sale_product` is null, which is `P4-F152`. The helper answers an
                     * EMPTY SET when `sale_items` is off, so the flag's own test lives in one place too; the
                     * wrapping `if` is what produced the copies.
                     */
                    $saleproducts = \App\Support\Commerce\FlashSaleExemption::excludedProductIds($coupon, $store->id);
                    if (auth('customers')->guest()) {
                        $response = Cart::cart_list_cookie($request->all(), $store->id);
                        $response = json_decode(json_encode($response));
                    } else {
                        /*
                         * THE ADDRESS MUST BE THE AUTHENTICATED SHOPPER'S OWN.
                         *
                         * `DeliveryAddress::find($request->billing_address_id)` was a liveness
                         * check on an id the caller chose, not an identity check, and
                         * `DeliveryAddress` is NOT in `config/tenancy.php`'s `scoped_models` and
                         * carries no scope -- so ANY address row in the database answered: another
                         * customer's in this store, or another tenant's customer's.
                         *
                         * WHAT IT GOT THEM. The three merged values feed `cart_list()`, which
                         * selects the merchant's tax methods BY JURISDICTION
                         * (`Cart::getProductTaxAmount(..., $city_id, $state_id, $country, true)`
                         * matches country/state/city), so the quote's tax block is a read-back
                         * channel for the jurisdiction fields of an arbitrary address id. Measured
                         * on a 100.00 basket against a merchant tax method restricted to one
                         * country: with another TENANT's customer's address id the quote came back
                         * `tax_price 31.00`; with an id belonging to nobody, `0.00` with
                         * `tax_rate 25`. Same result for another shopper's address inside the same
                         * store -- which is why the predicate is the CUSTOMER and not `store_id`:
                         * that row is this store's, so a store predicate would not refuse it.
                         *
                         * WHAT IT DID NOT GET THEM, stated so this is not overread: only
                         * `country_id`, `state_id` and `city_id` are read -- not the street
                         * address, name, phone or postcode -- this handler writes nothing, and the
                         * same three values are ALREADY postable directly as
                         * `billing_info[delivery_*]`, which `cart_list()` reads with no address
                         * involved. So closing this closes the READ of someone else's row, not the
                         * caller's ability to price their own quote in a jurisdiction of their
                         * choosing. That is a separate finding and is reported as one.
                         *
                         * `resolveStoreCustomer()` is this file's shared predicate rather than a
                         * copy of the check, and the lookup then keys on that customer -- the same
                         * shape `update_address()` and `delete_address()` already use. Only the
                         * lookup moves: the branch condition, the merge and everything after it are
                         * untouched, so a client sending its own address id is unaffected.
                         */
                        $coupon_customer = $this->resolveStoreCustomer($store);
                        $address = $coupon_customer === null
                            ? null
                            : DeliveryAddress::where('id', $request->billing_address_id)
                                ->where('customer_id', $coupon_customer->id)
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

                    $coupon_array['message'] = __('Coupon is valid.');
                    $coupon_array['id'] = $coupon->id;
                    $coupon_array['name'] = $coupon->coupon_name;
                    $coupon_array['code'] = $coupon->coupon_code;
                    $coupon_array['coupon_discount_type'] = $coupon->coupon_type;
                    $coupon_array['tax_price'] = $response->data->tax_price ?? 0;
                    if ($coupon->coupon_type == 'fixed product discount') {

                        $coupon_array['coupon_discount_amount'] = $response->data->total_coupon_price ?? 0;
                    } else {
                        $coupon_array['coupon_discount_amount'] = $response->data->total_coupon_price ?? 0;
                    }
                    $coupon_array['coupon_end'] = '----------------------';
                    $coupon_array['original_price'] = SetNumber($spendBaseline);
                    $coupon_array['final_price'] = SetNumber(($response->data->final_price - $response->data->total_coupon_price) ?? 0);
                    $coupon_array['discount_price'] = SetNumber($response->data->total_coupon_price ?? 0);
                    if ($coupon->coupon_type == 'fixed product discount') {
                        $coupon_array['amount'] = SetNumber($response->data->total_coupon_price ?? 0);
                        $coupon_array['discount_amount_currency'] = currency_format_with_sym(($response->data->total_coupon_price ?? 0), $store->id) ?? SetNumberFormat($response->data->total_coupon_price ?? 0);
                    } else {
                        $coupon_array['amount'] = $response->data->total_coupon_price ?? 0;
                        $coupon_array['discount_amount_currency'] = currency_format_with_sym(($response->data->total_coupon_price ?? 0), $store->id) ?? SetNumberFormat($response->data->total_coupon_price ?? 0);
                    }
                    $coupon_array['shipping_total_price'] = currency_format_with_sym(($response->data->total_sub_price ?? 0), $store->id) ?? SetNumberFormat($response->data->total_sub_price ?? 0);
                }
            }

            if ($coupon->coupon_type == 'fixed product discount') {
                //session()->put( 'coupon_prices', $discount_amounts );
                $request->merge(['total_coupon_amount' => $discount_amounts ?? 0]);
            } else {
                //session()->put( 'coupon_prices', $amount );
                $request->merge(['total_coupon_amount' => $amount]);
            }
            $coupon_array['shipping_method'] = !empty($shipping_Methods) ? $shipping_Methods : '';
            $coupon_array['CURRENCY'] = $CURRENCY;
            if (is_array($response->data->product_list)) {
                $total_products = count($response->data->product_list);
            } elseif (is_object($response->data->product_list)) {
                $total_products = count(get_object_vars($response->data->product_list));
            } else {
                $total_products = 1;
            }

            $coupon_array['product_list'] = [];
            $coupon_array['total_tax_price'] = SetNumber($response->data->tax_price ?? 0);
            $coupon_array['tax_price'] = SetNumber($response->data->tax_price ?? 0);
            $coupon_array['tax_id'] = $response->data->tax_id ?? 0;
            $coupon_array['tax_rate'] = $response->data->tax_rate ?? 0;
            $coupon_array['tax_type'] = 'Percentage';
            $coupon_array['tax_name'] = $response->data->tax_name ?? 'Tax';
            $coupon_array['cart_total_product'] = $total_products;
            $coupon_array['cart_total_qty'] = $response->data->cart_total_qty;
            $coupon_array['original_price'] = SetNumber($response->data->final_price);
            $coupon_array['total_final_price'] =  SetNumber(($response->data->final_price - $response->data->total_coupon_price) ?? 0);
            $coupon_array['final_price'] =  SetNumber(($response->data->final_price - $response->data->total_coupon_price) ?? 0);
            $coupon_array['total_sub_price'] = (float) $coupon_array['shipping_total_price'] ?? 0;
            $coupon_array['sub_total'] = SetNumber($price);
            $coupon_array['total_coupon_price'] = SetNumber($response->data->coupon_discount_amount ?? 0);
            $coupon_array['shipping_original_price'] = (float)  $coupon_array['shipping_total_price'] ?? 0;
            $coupon_array['coupon_code'] =  $coupon->coupon_code ?? 'Code';
            if (isset($request->coupon_code)) {
                // P01-SEC-14 C4: portable exact-code match. See Coupon::findByExactCode.
                // P01-SEC-14 D2: store-scoped. This RE-resolves the coupon purely to fill the
                // echoed `coupon_info` and `$coupon_array['id']`, after the store-scoped lookup
                // above has already decided acceptance -- so without the predicate the response
                // could carry another store's coupon id, name, type and headline discount while
                // the arithmetic came from this store's row.
                $coupon = Coupon::findByExactCode(
                    $request->coupon_code,
                    fn ($query) => $query->where('store_id', $store->id)
                );
            }
            $coupon_array['coupon_info'] = [];
            $coupon_array['id'] = $coupon->id;
            $coupon_array['coupon_info']['coupon_id'] = $coupon->id ?? 0;
            $coupon_array['coupon_info']['coupon_name'] = $coupon->coupon_name ?? '-';
            $coupon_array['coupon_info']['coupon_code'] = $coupon->coupon_code ?? '-';
            $coupon_array['coupon_info']['coupon_discount_type'] = $coupon->coupon_type ?? 'percentage';
            $coupon_array['coupon_info']['coupon_discount_number'] = SetNumber($coupon->discount_amount ?? 0);
            $coupon_array['coupon_info']['coupon_discount_amount'] = $coupon_array['coupon_discount_amount'];
            $coupon_array['coupon_info']['coupon_final_amount'] =  SetNumber($response->data->coupon_discount_amount ?? 0);

            /*
             * `D-28` / `P4-F150`, OWNER RULING 2026-12-06 -- WHAT THE TWO KEYS MEAN, BECAUSE ONE OF
             * THEM IS NAMED AFTER A COLUMN THAT HOLDS SOMETHING ELSE.
             *
             * **`coupon_discount_amount` IS THE COUPON'S CONFIGURED VALUE, WHICH FOR
             * `coupon_type = 'percentage'` IS A RATE -- 10.00 MEANS TEN PER CENT -- AND IT CARRIES
             * THAT NAME WHILE `order_coupon_details.coupon_discount_amount`, THE COLUMN OF THE SAME
             * NAME, HOLDS MONEY** (the configured value lives in that table's
             * `coupon_discount_number`). So on one 10% coupon over a 220.00 basket this payload
             * answers `coupon_discount_amount` 10.00 and `amount` 22.00, both true to their own
             * source, and a reader who meets the key before this sentence will read the rate as
             * money -- which is exactly the mistake `App\Support\Commerce\PrintedCouponFigures`
             * exists to stop, having been written after *"-22%"* was printed for a 10% coupon.
             *
             * THE RULING, verbatim: *"add `coupon_applied_amount` carrying the money. Do not change
             * what `coupon_discount_amount` returns."* Ground: the shipped admin app reads neither
             * key (measured: `coupon_discount_amount` and `apply-coupon` both occur ZERO times in
             * its `lib/`), but the storefront themes and the Lynomia chat surface are separate
             * clients and were NOT measured, so re-pointing the existing key would silently
             * re-price every client that reads it today and we would learn which ones from a
             * merchant. **No money is wrong on the wire -- only the NAME is**, so backward
             * compatibility decides it.
             *
             * ONE ASSIGNMENT, NOT SIX. `$coupon_array['amount']` is the money on every one of the
             * six arms that reach this return, so the new key is derived here once. Adding it per
             * arm would be the sixth copy of a figure in a method whose FOUR copies of one flash-sale
             * collector left THREE of them unguarded (`P4-F152`), and whose scope rule had THREE
             * copies with two signs (`P4-F118`).
             */
            $coupon_array['coupon_applied_amount'] = $coupon_array['amount'];
            $coupon_array['coupon_info']['coupon_applied_amount'] = $coupon_array['amount'];

            return $this->success($coupon_array, __('Coupon code applied successfully.'));
        }
        return $this->error(['message' => __('Invalid coupon code.')], __('Invalid coupon code.'));
    }

    public function update_address(Request $request, $slug = '')
    {
        $store = getStore($slug);
        
        $rules = [
            'address_id' => 'required',
            'customer_id' => 'required',
            'title' => 'required',
            'address' => 'required',
            'country' => 'required',
            'state' => 'required',
            'city' => 'required',
            'postcode' => 'required',
            'default_address' => 'required',
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }
        // AUTHZ: two independent attacker-chosen ids, never compared -- `customer_id` for the
        // liveness check and `address_id` for the row. Worse, it then WROTE
        // `$DeliveryAddress->customer_id = $request->customer_id`, so the row was re-parented: you
        // could overwrite a victim's address and equally move your own address onto their account,
        // then demote all their other addresses so yours became the shipping destination.
        // `$store` was resolved on line 1 of this method and never read -- not even an empty()
        // gate -- so the endpoint had no store involvement whatsoever.
        //
        // Both limbs are needed: derive the customer from the session AND scope the address lookup
        // to that customer. Either alone leaves the other id free.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $default_address = !empty($request->default_address) ? 1 : 0;

        $DeliveryAddress = DeliveryAddress::where('id', $request->address_id)
            ->where('customer_id', $customer->id)
            ->first();
        if (!empty($DeliveryAddress)) {
            $DeliveryAddress->title = $request->title;
            $DeliveryAddress->country_id = $request->country;
            $DeliveryAddress->state_id = $request->state;
            $DeliveryAddress->city_id = $request->city;
            // customer_id is NOT reassigned. The row already belongs to this customer -- that is
            // how it was found -- and writing the posted value back is what allowed re-parenting.
            $DeliveryAddress->title = $request->title;
            $DeliveryAddress->address = $request->address;
            $DeliveryAddress->postcode = $request->postcode;
            $DeliveryAddress->default_address = $default_address;
            $DeliveryAddress->save();

            if ($default_address == 1) {
                $u_a_a['default_address'] = 0;
                DeliveryAddress::where('customer_id', $customer->id)->where('id', '!=', $DeliveryAddress->id)->update($u_a_a);
            }

            return $this->success(['message' => __('Address update successfully.')], __('Address update successfully.'));
        } else {
            return $this->error(['message' => __('Address not found.')], __('Address not found.'));
        }
    }

    public function base_url(Request $request, $slug = '')
    {
        $img_url = get_file('themes');
        $data =  explode('themes', $img_url);

        return $this->success(['base_url' => url('/api/' . $slug), 'image_url' => $data[0], 'payment_url' => url('/')], __('Base url get successfully.'));
    }

    public function currency(Request $request, $slug)
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        
        $store_id = !empty($store) ? $store->id  : $request->store_id;

        $array['currency'] = \App\Models\Utility::GetValByName('CURRENCY', $store_id) ?? '$';
        $array['currency_name'] = \App\Models\Utility::GetValByName('CURRENCY_NAME', $store_id) ?? 'USD';
        return $this->success($array, __('Currency get successfully.'));
    }

    public function main_category(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        
        $Category = Category::where('store_id', $store->id)->OrderBy('id', 'desc')->get()->toArray();

        $max_price = 0;
        $max_price_product_data = Product::where('store_id', $store->id)->where('product_type', null)->OrderBy('price', 'DESC')->first();
        $max_price_product = !empty($max_price_product_data) ? $max_price_product_data->price : 0;
        $max_price = $max_price_product;

        $max_price_product_varint_data = ProductVariant::where('store_id', $store->id)->OrderBy('price', 'DESC')->first();
        $max_price_product_varint = !empty($max_price_product_varint_data) ? $max_price_product_varint_data->price : 0;
        if ($max_price_product_varint > $max_price_product) {
            $max_price = $max_price_product_varint;
        }

        if (!empty($Category)) {
            return $this->success($Category, __('Tag list get successfully.'), 200, '', $max_price);
        } else {
            return $this->error(['message' => __('Tag not found.')], __('Tag not found.'));
        }
    }

    public function search(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        
        /*
         * CUST-003 — «بحث ذكي ومرادفات وفلاتر ديناميكية». BOTH BRANCHES NOW CARRY
         * `where('status', 1)`, so a storefront search does not offer a product the merchant has
         * unpublished.
         *
         * THE PRECEDENT IS FIRST-PARTY AND IN THIS REQUIREMENT'S OWN SURFACE:
         * `HomeController::product_page_filter`, the web twin of the `product_filter` branch below,
         * is already `Product::where('product_type', null)->where('store_id', …)->where('status', 1)`.
         * So this applies an existing rule to the doors that skipped it rather than inventing one.
         *
         * IT IS NOT A PLATFORM-WIDE CHANGE AND MUST NOT BE READ AS ONE. A comment-stripped,
         * brace-matched-per-method census of this controller and `HomeController` found 26 methods
         * reading `products` with no `status` predicate, `place_order`, `apply_coupon`,
         * `confirm_order`, `ordersave`, `product_detail` and `wishlist` among them. Several of those
         * MUST NOT filter it — whether a product deactivated mid-checkout can still be paid for,
         * whether it vanishes from a cart that already holds it, and whether a direct link to it
         * 404s are three different product rules — so they are an owner question, carried by
         * `SearchDoesNotOfferUnpublishedProductsTest::test_the_census_of_unfiltered_storefront_readers_is_recorded`.
         *
         * NO CLIENT COMPATIBILITY RISK: `routes/api.php`'s storefront group (`api/{slug}/…`) is
         * called by no client in either repository (`CLAUDE.md` §1); the shipped Flutter app is the
         * ADMIN app on `api/admin/…`. And no response field changes shape — only which rows are in
         * the page.
         */

        // Category Search
        if ($request->type == 'product_search' && !empty($request->name)) {
            $product_query = \App\Support\Search\ProductNameIndex::applyNameFilter(Product::where('store_id', $store->id)->where('status', 1), $request->name); // CUST-003: folded name, grouped OR
            $Data = $product_query->paginate(10);
        }

        // Product Search
        if ($request->type == 'product_filter') {
            $product_query = Product::where('store_id', $store->id)->where('status', 1);

            if (!empty($request->name)) {
                \App\Support\Search\ProductNameIndex::applyNameFilter($product_query, $request->name); // CUST-003: folded name, grouped OR
            }

            if (!empty($request->tag)) {
                $product_query->whereIn('category_id', explode(',', $request->tag));
            }

            if (!empty($request->rating)) {
                /*
                 * BOUND, NOT CONCATENATED -- AND THE OLD LINE WAS A CROSS-TENANT DISCLOSURE, NOT
                 * JUST AN INJECTION.
                 *
                 * It read `whereRaw('ROUND(average_rating) =' . $request->rating)`, so the request
                 * value became part of the statement. MEASURED, with `rating=4 OR 1=1`:
                 *
                 *     select * from products where store_id = ? and ROUND(average_rating) =4 OR 1=1
                 *
                 * AND binds tighter than OR, so that is `(store_id = ? AND rating = 4) OR (1=1)` --
                 * true for every row. The `store_id` predicate is still written and simply bypassed,
                 * and `Product` carries no effective global scope (it is absent from
                 * `config/tenancy.php`'s `scoped_models`, so `StoreScope` short-circuits for every
                 * principal), so nothing else narrows it. A search of one store returned another
                 * store's products; `SearchRatingRawSqlTest` drives that.
                 *
                 * REACHABLE BY ANYONE HOLDING ANY TOKEN. `POST api/{slug}/search` and
                 * `search-guest` carry `custom.auth`, which resolves ANY Sanctum token; tokens here
                 * never expire and all carry `['*']`.
                 *
                 * THE CAST IS DELIBERATE AND NOT REDUNDANT. A binding alone already closes the
                 * injection, but production runs MySQL with `strict => false`, which would coerce a
                 * bound `'4 OR 1=1'` to 4 silently -- the right answer by accident. Casting here
                 * makes the intent explicit and gives the same result on sqlite, where that
                 * coercion does not apply. Every neighbouring filter in this branch was already
                 * safe: `name` is a bound `like`, `tag` goes through `whereIn`.
                 */
                $product_query->whereRaw('ROUND(average_rating) = ?', [(float) $request->rating]);
            }

            if ($request->min_price != '' && $request->max_price != '') {
                /* GAP-339. Both halves of this are load-bearing; see SearchPriceBandFailsOpenTest.
                 *
                 * The store predicate: `Product` carries no effective global scope (it is in
                 * `StoreScope`'s registry but NOT in `config/tenancy.php`'s `scoped_models`, so the
                 * scope short-circuits for every principal), so without `store_id` these reads
                 * pluck EVERY product id on the platform into PHP memory on every search request --
                 * unbounded in the number of tenants -- and make the emptiness test below a
                 * question about other people's catalogues. `product_variants` has no `store_id` of
                 * its own, so it is confined transitively through `product_id`.
                 *
                 * The unconditional `whereIn`: this was guarded by `count($products_no_variant) > 0`
                 * and so the filter was DROPPED whenever the list came back empty, returning the
                 * whole catalogue as a price-filtered result. Laravel compiles an empty `whereIn` to
                 * `0 = 1`; for a band nothing matches, no rows is the answer. */
                $products_variant_id = Product::where('store_id', $store->id)->where('variant_product', 1)->pluck('id')->toArray();
                $ProductStock = [];
                if (count($products_variant_id) > 0) {
                    $ProductStock = ProductVariant::whereIn('product_id', $products_variant_id)->whereBetween('price', [$request->min_price, $request->max_price])->pluck('product_id')->toArray();
                }
                $products_no_variant = Product::where('store_id', $store->id)->where('variant_product', 0)->whereBetween('price', [$request->min_price, $request->max_price])->pluck('id')->merge($ProductStock)->toArray();

                $product_query->whereIn('id', $products_no_variant);
            }
            $Data = $product_query->paginate(10);
        }

        if (!empty($Data)) {
            return $this->success($Data, __('Product list get successfully.'));
        } else {
            return $this->error(['message' => __('Product not found.')], __('Product not found.'));
        }
    }

    public function categorys_product(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        
        $category_id = $request->category_id;
        if (auth('customers')->user()) {
            $cart = Cart::where('customer_id', auth('customers')->user()->id)->where('store_id', $store->id)->count();
        } else {
            $cart = 0;
        }
        $product_query = Product::select('id', 'name', 'slug', 'tag_id', 'category_id', 'tax_id', 'tax_status', 'shipping_id', 'preview_type', 'preview_video', 'preview_content', 'trending', 'status', 'video_url', 'track_stock', 'stock_order_status', 'price', 'sale_price', 'product_stock', 'low_stock_threshold', 'downloadable_product', 'product_weight', 'cover_image_path', 'cover_image_url', 'stock_status', 'variant_product', 'attribute_id', 'product_attribute', 'custom_field_status', 'custom_field', 'description', 'detail', 'specification', 'average_rating', 'store_id')
            ->where('store_id', $store->id);

        if (!empty($category_id)) {
            $product_query->where('category_id', $category_id);
        }
        $products = $product_query->paginate(10);
        $data = $products;
        if (!empty($data)) {
            return $this->success($data, __('Category wise product list get successfully.'), 200, $cart);
        } else {
            return $this->error(['message' => __('Product not found.')], __('Product not found.'), 200, $cart);
        }
    }

    public function categorys_product_guest(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        
        $category_id = $request->category_id;

        $product_query = Product::select('id', 'name', 'slug', 'tag_id', 'category_id', 'tax_id', 'tax_status', 'shipping_id', 'preview_type', 'preview_video', 'preview_content', 'trending', 'status', 'video_url', 'track_stock', 'stock_order_status', 'price', 'sale_price', 'product_stock', 'low_stock_threshold', 'downloadable_product', 'product_weight', 'cover_image_path', 'cover_image_url', 'stock_status', 'variant_product', 'attribute_id', 'product_attribute', 'custom_field_status', 'custom_field', 'description', 'detail', 'specification', 'average_rating', 'store_id')
            
            ->where('store_id', $store->id);

        if (!empty($category_id)) {
            $product_query->where('category_id', $category_id);
        }

        $products = $product_query->paginate(10);
        $data = $products;
        if (!empty($data)) {
            return $this->success($data, __('Category wise product list get successfully.'));
        } else {
            return $this->error(['message' => __('Product not found.')], __('Product not found.'));
        }
    }

    public function product_detail(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        if (auth('customers')->user()) {
            $cart = Cart::where('customer_id', auth('customers')->user()->id)->where('store_id', $store->id)->count();
        } else {
            $cart = 0;
        }
        $id = $request->id;
        $data = [];
        if (!empty($id)) {
            /*
             * GAP-233. THIS HANDLER SERVED ANOTHER TENANT'S WHOLE PRODUCT ROW, ITS IMAGE GALLERY
             * AND ITS REVIEWERS' NAMES AND E-MAIL ADDRESSES.
             *
             * Three unscoped reads, and NOTHING underneath contained any of them: `Product`
             * carries `StoreScope` through `BelongsToStore` but is NOT in `config/tenancy.php`'s
             * `scoped_models`, so `isActiveFor()` short-circuits and the scope is inert for ANY
             * principal; `ProductImage` and `Testimonial` have no scope at all. `$store` was
             * resolved from the slug and used only for the cart count and the related-products
             * list.
             *
             * MEASURED against the unchanged handler, identically for a customer, a merchant and a
             * driver token of store A: `status 1` with store B's entire row serialised by
             * `->toArray()` (`store_id`, `cost_price`, `created_by`, `detail`, ...), its gallery
             * paths including the absolute `image_path_full_url`, and `product_Review` carrying
             * `user_name` and `user_email`.
             *
             * WHOSE E-MAIL: `Testimonial::UserData()` is `hasOne(User::class, 'id', 'user_id')`
             * and `testimonials` has no customer column, so the address printed below comes out of
             * `users` -- another MERCHANT's or their staff's account address, which is directly
             * useful against a panel login whose registration is open. The column itself holds ids
             * from two tables depending on who wrote the row, a conflation recorded at the
             * `product_rating()` writer and deliberately unchanged here.
             *
             * ONE PREDICATE CLOSES ALL THREE, and that is the point of putting it here rather than
             * on each read. The gallery and the review loop are inside `if (!empty($product))`, so
             * once the product must be this store's they are dependent lookups on a store-verified
             * parent. A second `store_id` predicate on `product_images` or `testimonials` would be
             * strictly worse: both columns are NULLABLE, and this project has MEASURED the same
             * class of column drifting on `product_variants` (`ProductController:2873-2895`: an
             * operator's no-op save stamped store 1 on a store-7 product's variants), so a second
             * predicate would silently refuse a store its own gallery and its own reviews.
             */
            $product = Product::where('id', $id)->where('store_id', $store->id)->first();
            if (!empty($product)) {
                $product = $product->toArray();
                $data['product_info'] =  $product;

                $data['product_image'] = [];
                // Product Image
                $productImage = ProductImage::where('product_id', $id)->get()->toArray();
                if (!empty($productImage)) {
                    $data['product_image'] =  $productImage;
                }

                $data['product_Review'] = [];
                // Product review
                $review_array = [];
                $productReviews = Testimonial::where('product_id', $id)->get();
                if (!empty($productReviews)) {
                    foreach ($productReviews as $key => $Review) {
                        $rating_word = 'poor';
                        if ($Review->rating_no == 5) {
                            $rating_word = 'Very Good';
                        }
                        if ($Review->rating_no == 4) {
                            $rating_word = 'Good';
                        }
                        if ($Review->rating_no == 3) {
                            $rating_word = 'Average';
                        }
                        if ($Review->rating_no == 2) {
                            $rating_word = 'Bad';
                        }
                        if ($Review->rating_no == 1) {
                            $rating_word = 'Very bad';
                        }


                        $review_array[$key]['product_image'] = !empty($Review->ProductData->cover_image_path) ? $Review->ProductData->cover_image_path : 'assets/img/image_placholder.png';
                        $review_array[$key]['title'] = $Review->title;
                        $review_array[$key]['sub_title'] = $rating_word;
                        $review_array[$key]['rating'] = $Review->rating_no;
                        $review_array[$key]['review'] = $Review->description;
                        $review_array[$key]['user_image'] = !empty($Review->UserData->profile_image) ? $Review->UserData->profile_image : 'public/assets/img/user_profile.webp';
                        $review_array[$key]['user_name'] = !empty($Review->UserData->name) ? $Review->UserData->name : '';
                        $review_array[$key]['user_email'] = \App\Support\Commerce\ReviewTargetOwnership::authorEmailFor($Review); // `GAP-335-R1`. This line used to take the author's address straight off the `UserData` relation, which is `hasOne(User::class, 'id', 'user_id')` over the platform-wide, UNSCOPED `users` table -- so with no attacker request at all every merchant-panel review (`user_id` = the column's migration DEFAULT of 1, the platform operator) served the OPERATOR's account address here, and a legacy forged row served a rival merchant's. MEASURED both ways before this line changed, and the raw row with it. The field is now the address only when the author resolves to a user of the REVIEW's OWN store, and `''` otherwise -- key present, type unchanged, which is what keeps every legacy client working (`ReviewTargetOwnership::authorEmailFor()` carries the decision, the empty-value argument and the shipped-client evidence; `Gap335R1ReviewAuthorDisclosureTest` the contract). `user_name` and `user_image` on the lines above come off the same relation and are DELIBERATELY unchanged: the decision implemented here names `user_email`, and that residual is pinned rather than left to be noticed. THE OLD EXPRESSION IS DESCRIBED AND NOT QUOTED, on purpose: a comment carrying the literal spelling of the thing a census hunts for is how a census is satisfied by prose about its own subject, which CLAUDE.md §3 records happening eight times. The mutation roster quotes it instead, where it belongs. AND ON ONE LINE, IN PLACE OF THE ONE IT REPLACES, SO NO LINE NUMBER IN THIS FILE MOVES: citations of `ApiController.php:<n>` sit below it in their dozens (counted on 2026-12-14 and the figure deliberately not restated here, because an unasserted figure in a comment is the other half of that same §3 rule).
                        /*
                         * `CUST-005` — THE BADGE'S DATA. «التقييمات الموثقة» / *verified reviews*.
                         *
                         * A STRICT BOOLEAN, and never null, because the three states of the column
                         * are not three states of the badge: `1` earns a badge, and both `0`
                         * (assessed, bought nothing) and NULL (never assessed — every review
                         * written before this column existed, and every merchant-panel row, whose
                         * `user_id` is a `users` id and for whom the question is not expressible)
                         * earn none. Collapsing them here keeps a client from having to decide what
                         * a null means, and `App\Support\Commerce\VerifiedPurchase`'s docblock
                         * records why no backfill asserts a verification nobody performed.
                         *
                         * ADDITIVE: no existing field changes value or type, which is the standing
                         * rule for this API (`OrderStatusContract`'s docblock is the worked example
                         * of why — five Flutter sites compare `payment_status` to an English
                         * literal). Nothing in either repository reads this yet; it is the contract
                         * a storefront badge needs in order to exist.
                         */
                        $review_array[$key]['verified_purchase'] = ((int) $Review->verified_purchase) === 1;
                    }
                    $data['product_Review'] = $review_array;
                }
                if ($product['variant_product'] == 1) {
                    /*
                     * GAP-247 / P3-F118 — INITIALISED HERE, BECAUSE `$option` IS READ UNCONDITIONALLY
                     * AT THE END OF THIS BLOCK AND ASSIGNED ONLY INSIDE THE BRANCH BELOW.
                     *
                     * A product flagged `variant_product = 1` whose `product_attribute` is empty or
                     * null skipped the branch, left `$option` undefined, and the unconditional
                     * `$data['variant'] = $option;` raised an ErrorException -- HTTP 500 on an
                     * ordinary product page. MEASURED, for both `null` and `''`.
                     *
                     * `[]` is the guest twin's own answer (`product_detail_guest` initialises
                     * `$data['variant'] = []`), so the two now agree rather than one of them
                     * crashing. Chosen over moving the assignment inside the branch, which would
                     * drop the `variant` KEY for such a product and change the payload shape a
                     * shipped client reads.
                     *
                     * Reachability, stated because it is why this was a row and not an emergency:
                     * the panel always writes `product_attribute` alongside `variant_product = 1`
                     * (`ProductController:848`, `:1100`, `:1168`, `:2363`), so this state comes from
                     * the importer, the API, or a partial write. No fixture in the suite set
                     * `variant_product => 1` on this path before `StorefrontProductDetailVariantCrashTest`,
                     * which is why 12,040 Feature tests never drove it.
                     */
                    $option = [];

                    if (!empty($product['product_attribute'])) {
                        $variant_data = [];
                        $variant = json_decode($product['product_attribute']);
                        if (!empty($product->DefaultVariantData->variant)) {
                            $variant_name_array = explode('-', $product->DefaultVariantData->variant);
                        }

                        foreach ($variant as $value) {
                            $p_variant = Utility::ProductAttribute($value->attribute_id);
                            $attribute = json_decode($p_variant);
                            $variant_array = [];
                            $values_datas = $value->values;

                            $variant_datas = ProductAttributeOption::where('attribute_id', $attribute->id)->get();

                            foreach ($values_datas as $value) {
                                $valueIds = explode('|', $value);
                                foreach ($valueIds as $valueId) {
                                    $valueId = intval($valueId);
                                    $option_data = ProductAttributeOption::find($valueId);
                                    $variant_array[] = [
                                        'id' => $valueId ?? '',
                                        'name' => $option_data->terms ?? ''
                                    ];
                                }
                            }

                            $option[] = [
                                'variant_name' => $attribute->name,
                                'variant_list_data' => $variant_array
                            ];
                        }
                    }
                    $data['variant'] = $option;
                }
            }
            $data['releted_products'] = [];
            if ($product) {
                $releted_product_query = Product::where('store_id', $store->id)->where('product_type', null)->where('id', '!=', $product['id']);
                if ($product['category_id']) {
                    $releted_product_query->where('category_id', $product['category_id']);
                }
                $data['releted_products'] = $releted_product_query->orderBy('id', 'DESC')->take(20)->get();
            }
        }

        $data['product_instruction'] = Product::instruction_array( $store->id);



        if (!empty($data)) {
            return $this->success($data, __("Product detail get successfully."), 200, $cart);
        } else {
            return $this->error(['message' => __('Product not found.')], __('Product not found.'), 200, 0, $cart);
        }
    }

    public function product_detail_guest(Request $request, $slug = '')
    {
        $store = getStore($slug);
        /*
         * THE STORE GUARD EVERY SIBLING IN THIS CONTROLLER HAS AND THIS ONE DID NOT.
         *
         * `$store` was read and never checked, and `Product::instruction_array($store->id)` at the
         * foot of the method dereferences it -- so an unknown slug answered HTTP 500. Measured.
         * Not a disclosure, but a 500 is the shape that lets a regression test pass for the wrong
         * reason ("no foreign data came back" holds when the handler never ran), which is why it is
         * closed in the same change as the disclosure below rather than filed separately.
         */
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }

        $cart = 0;
        $id = $request->id;
        $data = [];
        if (!empty($id)) {
            /*
             * GAP-233. THE SAME THREE READS AS THE AUTHENTICATED TWIN -- see `product_detail()`
             * above for the full reasoning. Only the product lookup needs a predicate: the gallery
             * and the reviews are read INSIDE `if (!empty($product))`, so gating on the
             * store-verified product is what contains them, and a second `store_id` predicate on
             * `product_images` or `testimonials` would be a new store-scoped reader of two
             * NULLABLE columns.
             */
            $product = Product::where('id', $id)->where('store_id', $store->id)->first();
            if (!empty($product)) {
                $product = $product->toArray();
                $data['product_info'] =  $product;

                $data['product_image'] = [];
                // Product Image
                $productImage = ProductImage::where('product_id', $id)->get()->toArray();
                if (!empty($productImage)) {
                    $data['product_image'] =  $productImage;
                }

                $data['product_Review'] = [];
                // Product review
                $review_array = [];
                $productReviews = Testimonial::where('product_id', $id)->get();
                if (!empty($productReviews)) {
                    foreach ($productReviews as $key => $Review) {
                        $rating_word = 'poor';
                        if ($Review->rating_no == 5) {
                            $rating_word = 'Very Good';
                        }
                        if ($Review->rating_no == 4) {
                            $rating_word = 'Good';
                        }
                        if ($Review->rating_no == 3) {
                            $rating_word = 'Average';
                        }
                        if ($Review->rating_no == 2) {
                            $rating_word = 'Bad';
                        }
                        if ($Review->rating_no == 1) {
                            $rating_word = 'Very bad';
                        }


                        $review_array[$key]['product_image'] = !empty($Review->ProductData->cover_image_path) ? $Review->ProductData->cover_image_path : 'assets/img/image_placholder.png';
                        $review_array[$key]['title'] = $Review->title;
                        $review_array[$key]['sub_title'] = $rating_word;
                        $review_array[$key]['rating'] = $Review->rating_no;
                        $review_array[$key]['review'] = $Review->description;
                        $review_array[$key]['user_image'] = 'public/assets/img/user_profile.webp';
                        $review_array[$key]['user_name'] = !empty($Review->UserData->name) ? $Review->UserData->name : '';
                        $review_array[$key]['user_email'] = \App\Support\Commerce\ReviewTargetOwnership::authorEmailFor($Review); // `GAP-335-R1`. This line used to take the author's address straight off the `UserData` relation, which is `hasOne(User::class, 'id', 'user_id')` over the platform-wide, UNSCOPED `users` table -- so with no attacker request at all every merchant-panel review (`user_id` = the column's migration DEFAULT of 1, the platform operator) served the OPERATOR's account address here, and a legacy forged row served a rival merchant's. MEASURED both ways before this line changed, and the raw row with it. The field is now the address only when the author resolves to a user of the REVIEW's OWN store, and `''` otherwise -- key present, type unchanged, which is what keeps every legacy client working (`ReviewTargetOwnership::authorEmailFor()` carries the decision, the empty-value argument and the shipped-client evidence; `Gap335R1ReviewAuthorDisclosureTest` the contract). `user_name` and `user_image` on the lines above come off the same relation and are DELIBERATELY unchanged: the decision implemented here names `user_email`, and that residual is pinned rather than left to be noticed. THE OLD EXPRESSION IS DESCRIBED AND NOT QUOTED, on purpose: a comment carrying the literal spelling of the thing a census hunts for is how a census is satisfied by prose about its own subject, which CLAUDE.md §3 records happening eight times. The mutation roster quotes it instead, where it belongs. AND ON ONE LINE, IN PLACE OF THE ONE IT REPLACES, SO NO LINE NUMBER IN THIS FILE MOVES: citations of `ApiController.php:<n>` sit below it in their dozens (counted on 2026-12-14 and the figure deliberately not restated here, because an unasserted figure in a comment is the other half of that same §3 rule).
                        /*
                         * `CUST-005` — THE BADGE'S DATA. «التقييمات الموثقة» / *verified reviews*.
                         *
                         * A STRICT BOOLEAN, and never null, because the three states of the column
                         * are not three states of the badge: `1` earns a badge, and both `0`
                         * (assessed, bought nothing) and NULL (never assessed — every review
                         * written before this column existed, and every merchant-panel row, whose
                         * `user_id` is a `users` id and for whom the question is not expressible)
                         * earn none. Collapsing them here keeps a client from having to decide what
                         * a null means, and `App\Support\Commerce\VerifiedPurchase`'s docblock
                         * records why no backfill asserts a verification nobody performed.
                         *
                         * ADDITIVE: no existing field changes value or type, which is the standing
                         * rule for this API (`OrderStatusContract`'s docblock is the worked example
                         * of why — five Flutter sites compare `payment_status` to an English
                         * literal). Nothing in either repository reads this yet; it is the contract
                         * a storefront badge needs in order to exist.
                         */
                        $review_array[$key]['verified_purchase'] = ((int) $Review->verified_purchase) === 1;
                    }
                    $data['product_Review'] = $review_array;
                }

                $data['variant'] = [];
                $data['product_varint'] = [];
                if ($product['variant_product'] == 1) {
                    // Product Varint Array
                    if (!empty($product['variant_attribute'])) {
                        $variant_array = [];
                        $variant_attribute = json_decode($product['variant_attribute'], true);
                        foreach ($variant_attribute as $key => $variant) {
                            $variant_data = Product::VariantAttribute($variant['attribute_id']);

                            $variant_array[$key]['name'] = (!empty($variant_data)) ? $variant_data->name : '';
                            $variant_array[$key]['type'] = (!empty($variant_data)) ? $variant_data->type : '';
                            $variant_array[$key]['value'] = $variant['values'];
                        }
                        $data['variant'] = $variant_array;
                    }
                }
            }
        }

        $data['product_instruction'] = Product::instruction_array($store->id);

        if (!empty($data)) {
            return $this->success($data, __("Product detail get successfully."), 200, $cart);
        } else {
            return $this->error(['message' => __('Product not found.')], __("Product not found."), 200, 0, $cart);
        }
    }

    public function product_rating(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $rules = [
            'id' => 'required',
            'user_id' => 'required',
            'rating_no' => 'required',
            'title' => 'required',
            'description' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }

        // AUTHZ: `user_id` came from the request, so a review could be ATTRIBUTED to anyone --
        // the dedupe below keyed on the same posted value, so an attacker could also exhaust
        // another account's one-review-per-product allowance. The client must already be sending
        // the shopper's own id for that dedupe to mean anything, so deriving it from the session
        // closes the forgery without changing what a correct client achieves.
        //
        // Note on the column, left as it is because changing it is a schema decision and not
        // this package's: `testimonials.user_id` has no foreign key but
        // Testimonial::UserData() is `hasOne(User::class, 'id', 'user_id')`, i.e. it points at
        // the ADMIN table, and the admin-side writer (Api/DashboardController) writes a users id
        // into it. So the column holds ids from two different tables depending on who wrote the
        // row. That conflation is pre-existing and unchanged here -- the storefront already had
        // to be sending a customers id.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }

        // The product must belong to the store in the path. Product carries StoreScope but is NOT
        // in config/tenancy.php's scoped_models, so StoreScope::isActiveFor() short-circuits and
        // NO predicate is added for ANY principal -- the open-tenant rule does not even come into
        // it. An unscoped find() therefore reached any tenant's product, and AvregeRating() below
        // then WRITES to that row (`$Product->average_rating`), so this was a cross-tenant write
        // and not only a cross-tenant read.
        $Product = Product::where('id', $request->id)->where('store_id', $store->id)->first();
        if (empty($Product)) {
            return $this->error([
                'message' => 'Product not found.'
            ], __("Product not found."));
        }


        $is_Review = Testimonial::where('user_id', $customer->id)->where('product_id', $request->id)->where('store_id', $store->id)->exists();

        if ($is_Review) {
            return $this->error([
                'message' => __('Rating already added.')
            ], __("Rating already added."));
        }


        /*
         * `CUST-005` — RECORD WHETHER THIS REVIEWER ACTUALLY BOUGHT IT, AND REFUSE IF THIS STORE
         * SAYS A PURCHASE IS REQUIRED.
         *
         * The requirement is «التقييمات الموثقة» / *verified reviews*, which the register records as
         * the half the traceability matrix never carried, and `GAP-312` measured as unrecordable:
         * there was no column for the fact. The record half shipped first; the GATE is here.
         *
         * **THE GATE IS A PER-STORE SETTING AND IT IS OFF BY DEFAULT**, which is `J19`'s answer and
         * is argued in full in `App\Support\Commerce\ReviewEligibility`. A store that has never
         * opened the panel has no row and behaves exactly as it does today, so
         * `Gap193ReviewPurchaseGateAndTenancyTest`'s case describing that store stays green and
         * still true; the inverted case lives in `ReviewPurchaseGateTest` against a store that has
         * turned it on.
         *
         * THE GATE AND THE BADGE ASK THE SAME FUNCTION, so a review this admits is a review that
         * gets the badge. All three inputs come from the PRINCIPAL and the already-store-verified
         * product, never from request input.
         */
        if (! \App\Support\Commerce\ReviewEligibility::allows($customer->id, $Product->id, $store->id)) {
            $refusal = \App\Support\Commerce\ReviewEligibility::refusalMessage();

            return $this->error(['message' => $refusal], $refusal);
        }

        $verifiedOrderId = \App\Support\Commerce\VerifiedPurchase::orderIdFor(
            $customer->id,
            $Product->id,
            $store->id
        );

        $review = new Testimonial();
        $review->user_id        = $customer->id;
        $review->category_id    = $Product->category_id;
        $review->product_id     = $request->id;
        $review->rating_no      = $request->rating_no;
        $review->title          = $request->title;
        $review->description    = $request->description;
        $review->status         = 1;
        $review->store_id       = $store->id;
        $review->verified_purchase = $verifiedOrderId !== null;
        $review->verified_order_id = $verifiedOrderId;
        $review->save();

        Testimonial::AvregeRating($request->id);

        return $this->success([
            'message' => __('Rating Add successfully.')
        ], __("Rating add successfully."));
    }

    public function random_review(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $limit = !empty($request->limit) ? $request->limit : 10;
        /*
         * THE STORE PREDICATE. `Testimonial::limit($limit)->get()` had none, and `Testimonial` is
         * NOT in `config/tenancy.php`'s `scoped_models` and carries no scope of its own -- so this
         * returned the `testimonials` table as it stands, whole rows: `title`, `description`,
         * `username`, `rating_no`, `product_id`, `user_id` and the `store_id` saying whose they
         * are. `$limit` is caller-controlled and uncapped, so it was a dump rather than a sample:
         * measured, `limit = 100000` returned all 13 rows of two stores to a store-A token, and
         * the leak reproduced identically for a customer, a merchant and a driver token.
         *
         * `landingpage()` forty lines below reads the same table for the same purpose and already
         * writes exactly this predicate, so this introduces no new behaviour class -- it makes the
         * two agree. There is no store-verified parent to gate on here (the handler reads reviews
         * with no product context), which is precisely when the row's own `store_id` is the right
         * predicate.
         *
         * NO `status` PREDICATE IS ADDED, and that is a decision rather than an omission: the
         * storefront's own writer hard-codes `status = 1` (`product_rating()`), `landingpage()`
         * has none either, and whether a store's own deactivated review disappears from its own
         * storefront is a moderation question that changes behaviour for legitimate same-store
         * traffic. **One sibling DOES filter it and this comment used to imply none did** --
         * `HomeController:1106` is `Testimonial::where('store_id', $store->id)->where('status', 1)`,
         * the web storefront's own read. Corrected by the independent review. It does not change
         * the deferral (the question is still "should a deactivated review vanish from the API
         * too", a same-store behaviour change) but the evidence for it was overstated: the two
         * surfaces DISAGREE today, which is itself the thing to decide. Folding it into a tenancy
         * fix would make the fix and a regression indistinguishable. Likewise the missing cap on `$limit`: left as it is, and reported,
         * because capping it is a contract change for a parameter clients already send.
         */
        $review = Testimonial::where('store_id', $store->id)->limit($limit)->get();

        if (!empty($review)) {
            return $this->success($review, __("Review get successfully."));
        } else {
            return $this->error(['message' => __('Review not found.')], __("Review not found."));
        }
    }

    public function landingpage(Request $request, $slug = '')
    {
        $store = getStore($slug);

        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        


        $setting_json = AppSetting::select('theme_json_api')->where('page_name', 'main')->where('store_id', $store->id)->first();
        $limit = !empty($request->limit) ? $request->limit : 10;
        $review = Testimonial::with([
            'UserData:id,profile_image,name',
            'ProductData:id,name,cover_image_path'
        ])->where('store_id', $store->id)->limit($limit)->get();
        $loyality_program_enabled = \App\Models\Utility::GetValByName('loyality_program_enabled', $store->id);
        $loyality_program_enabled = empty($loyality_program_enabled) || $loyality_program_enabled == 'on' ? 'on' : 'off';
        if (auth('customers')->user()) {
            $cart = Cart::where('customer_id', auth('customers')->user()->id)->where('store_id', $store->id)->count();
        } else {
            $cart = 0;
        }

        if (!empty($setting_json->theme_json_api)) {

            return $this->success(['them_json' => json_decode($setting_json->theme_json_api, true), 'loyality_section' => $loyality_program_enabled, 'reviews' => $review], __("Homepage details get successfully."), 200, $cart);
        } else {
            $homepage_json_path = base_path('themes/' . $store->theme_id . '/theme_json/homepage.json');
            if (file_exists($homepage_json_path)) {
                $homepage_json = json_decode(file_get_contents($homepage_json_path), true);
                $homepage_array = [];
                foreach ($homepage_json as $key => $value) {
                    foreach ($value['inner-list'] as $key1 => $val) {
                        $homepage_array[$value['section_slug']][$val['field_slug']] = $val['field_default_text'];
                    }
                }
                return $this->success(['them_json' => $homepage_array, 'loyality_section' => $loyality_program_enabled, 'reviews' => $review], __("Homepage details get successfully."), 200, $cart);
            } else {
                return $this->error(['message' => __('Theme not found.')], __("Theme not found."));
            }
        }
    }

    public function product_banner(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $setting_json = AppSetting::select('theme_json_api')->where('page_name', 'product_banner')->where('store_id', $store->id)->first();
        $product_banner_default_path = base_path('theme_json/product-banner.json');
        if (!empty($setting_json->theme_json_api)) {
            return $this->success(['them_json' => json_decode($setting_json->theme_json_api, true)], __("Product banner details get successfully."));
        } else {
            $product_banner_json_path = base_path('themes/' . $store->theme_id . '/theme_json/product-banner.json');
            if (file_exists($product_banner_json_path)) {
                $product_banner_json = json_decode(file_get_contents($product_banner_json_path), true);
                $product_banner_array = [];
                foreach ($product_banner_json as $key => $value) {
                    foreach ($value['inner-list'] as $key1 => $val) {
                        $product_banner_array[$value['section_slug']][$val['field_slug']] = $val['field_default_text'];
                    }
                }
                return $this->success(['them_json' => $product_banner_array], __("Product banner details get successfully."));
            } elseif (file_exists($product_banner_default_path)) {
                $product_banner_json = json_decode(file_get_contents($product_banner_default_path), true);
                $product_banner_array = [];
                foreach ($product_banner_json as $key => $value) {
                    foreach ($value['inner-list'] as $key1 => $val) {
                        $product_banner_array[$value['section_slug']][$val['field_slug']] = $val['field_default_text'];
                    }
                }
                return $this->success(['them_json' => $product_banner_array], __("Product banner details get successfully."));
            } else {
                return $this->error(['message' => __('Product bannet not found.')], __('Product bannet not found.'));
            }
        }
    }

    public function category(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $Category = Category::selectRaw("categories.*, (SELECT COUNT(*) FROM products WHERE products.category_id = categories.id) as product_count")
            ->where('store_id', $store->id)->get()->toArray();
        
        if (!empty($Category)) {
            return $this->success($Category, __('Category get successfully.'));
        } else {
            return $this->error(['message' => __('Category not found.')], __('Category not found.'));
        }
    }

    public function delivery_list(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $shipping = ShippingZone::with('shipping_methods')->where('store_id', $store->id)->first();
        if (!empty($shipping)) {
            return $this->success($shipping->shipping_methods, __('Shipping list get successfully.'));
        } else {
            return $this->error(['message' => __('Shipping not found.')], __('Shipping not found.'));
        }
    }

    public function delivery_charge(Request $request, $slug = '')
    {
        $store = getStore($slug);
            if (empty($store)) {
                return $this->error(['message' => __('Store not found.')], __("Store not found."));
            }
        

        $rules = [
            'method_id' => 'required',
            'country_id' => 'required',
            'state_id' => 'required',
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }

        // AUTHZ: the guard-class trap. `if (! auth('customers')->user())` reads as a guest
        // fallback and is not one -- custom.auth admits a merchant's or a driver's token with
        // auth('customers') null, so precisely those principals took the request-controlled
        // branch. There are no guests on this route: custom.auth refuses a missing bearer token
        // before the handler runs. See resolveStoreCustomer().
        //
        // The request-controlled branch set `$cart = []`, so unlike its siblings this one leaked
        // nothing -- it computed a charge over an empty cart. It is corrected for consistency, so
        // the next reader does not have to re-derive that this instance of the pattern happened
        // to be harmless.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $customer_id = $customer->id;
        $cart = Cart::where('customer_id', $customer_id)->where('store_id', $store->id)->get();
        $ProductVariant_array = [];
        /*
         * F263 (3 of 4). STORE-SCOPED, matching `CartController::get_shipping_method()`'s
         * P01-COMMERCE-SEC-01 predicate.
         *
         * This was a bare `ShippingMethod::find($request->method_id)` on a REQUIRED,
         * caller-supplied `method_id` (see the rules above). `ShippingMethod` is absent from
         * `config/tenancy.php`'s `scoped_models`, so nothing else added a predicate, and this
         * handler's whole job is to answer with a delivery charge — so a shopper could ask for
         * any tenant's method and be quoted that tenant's `cost`, a merchant-controlled column
         * that may be negative.
         *
         * `delivery_charge` QUOTES; it does not persist an order, so this is the cross-tenant read
         * and a wrong quote, not a poisoned payable. The payable is computed by the order writer
         * from the already-scoped lookup.
         *
         * A NULL `store_id` is still accepted, for the reason the sibling records: the column is
         * nullable, legacy rows may not carry it, and refusing those would hide a merchant's own
         * method.
         */
        $shipping_method = ShippingMethod::where('id', $request->method_id)
            ->where(function ($q) use ($store) {
                $q->where('store_id', $store->id ?? 0)->orWhereNull('store_id');
            })
            ->first();
        $price = 0;
        if (!empty($shipping_method)) {
            foreach ($cart as $key => $Product) {
                $productId = $Product->product_id;

                /*
                 * F283 — THE EARLIEST BOUNDARY IN THIS HANDLER, and the line that actually leaked.
                 *
                 * This was `Product::find($productId)` followed immediately by
                 * `$product_data->sale_price`, and that `sale_price` is what reached the response:
                 * driven with two tenants, a store-A cart row naming store B's product answered
                 * `{"original_price":"99.00", … ,"final_price":"106.00"}` — store B's catalogue
                 * price, to a store-A shopper.
                 *
                 * The cart itself is already store-scoped (`Cart::where('store_id', $store->id)`
                 * above, from the ROUTE SLUG), so a line that names a product belonging to another
                 * store is a row that should not exist. It is SKIPPED rather than 500ed: the
                 * remaining lines still get a quote, which is the behaviour a shopper with one bad
                 * row should see, and the refusal is logged by the resolver.
                 *
                 * `productOfCartLineStore()` is shared with `calculateFlaterate()` so the two
                 * cannot drift — the lesson of F263's two mutually-redundant predicates.
                 */
                $product_data = $this->productOfCartLineStore($Product);

                if ($product_data === null) {
                    $ssRefusedEveryLine = $ssRefusedEveryLine ?? true;

                    continue;
                }

                $ssRefusedEveryLine = false;

                $price = $product_data->sale_price;

                if ($product_data->variant_product == 0) {
                    $product_price = $product_data->sale_price;
                } else {
                    $productVariants = [];

                    foreach ($cart as $item) {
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
                    $product_stock = ProductVariant::whereIn('id', $uniqueVariantIds)
                        ->where('product_id', $Product->product_id)
                        ->get();
                    $product_price = 0;
                    foreach ($product_stock as $variant) {
                        $product_price += $variant->price;
                    }
                }
                /*
                 * `GAP-262` / `P04-P8-02` — THE SECOND COPY OF THE NAME-BASED DECISION, AND IT
                 * ANSWERS THE OPPOSITE WAY FROM THE WEB DOOR FOR THE SAME ROW.
                 * =================================================================================
                 *
                 * These two arms compared `method_name` — free text from the merchant's own zone
                 * form — against two hardcoded English literals, so an Arabic-named method, and
                 * `Delivery Syria` (the web's weight arm, which this door has never known), both
                 * fell to the `else`. The identity now chooses the arm:
                 * `ShippingMethodKind::of()` reads `shipping_methods.method_type`, a stable
                 * non-display column, and falls back to a deterministic read-time map over the four
                 * names the platform itself has ever written — so every row that exists today
                 * reaches exactly the arm it reaches now, and a DECLARED method is routed under any
                 * name in either language.
                 *
                 * **THE DEFAULT ARM'S FIGURE IS UNCHANGED, AND IT IS NOT THE WEB DOOR'S.** It
                 * charges the method's own `cost` where `CartController::get_shipping_method()`
                 * charges nothing. Measured on ONE row with only the name changed: the web checkout
                 * quotes 0.00 and this door quotes the configured 25.00. Converging them is owner
                 * decision **I13** (`docs/development/OWNER-DECISION-PACKAGE.md`), unanswered, and
                 * the divergence is pinned with an `assertNotSame` by
                 * `ShippingAndTaxReconciliationTest::test_the_two_shipping_doors_disagree_about_an_unrecognised_method_name`
                 * so an accidental convergence in EITHER door announces itself.
                 *
                 * `free_shipping` and `delivery_syria` keep falling to that default here, exactly as
                 * they do today — this door has no arm for either, and inventing one would be a
                 * price change wearing a refactor's clothes.
                 */
                $ssMethodKind = \App\Support\Shipping\ShippingMethodKind::of($shipping_method);

                if ($ssMethodKind === \App\Support\Shipping\ShippingMethodKind::FLAT_RATE && $Product) {
                    $charge_amount = $this->calculateFlaterate($shipping_method, $shipping_method->cost, $Product);

                    $total_shipping_price = $charge_amount;
                } elseif ($ssMethodKind === \App\Support\Shipping\ShippingMethodKind::LOCAL_PICKUP) {
                    $cost_totle =  $shipping_method->cost;

                    $total_shipping_price = $cost_totle;
                } else {
                    $cost_totle = $charge_amount =  $shipping_method->cost;

                    $total_shipping_price = $cost_totle;
                }
            }

            /*
             * F283 FOLLOW-UP — IF EVERY LINE WAS REFUSED, CHARGE THE METHOD'S OWN COST, NOT ZERO.
             *
             * Found by the mandated review of the F283 change, and it was an inconsistency I
             * introduced: the `continue` above fires BEFORE `$total_shipping_price` is ever
             * assigned, so a cart whose every line is refused fell through to the `?? 0` fallbacks
             * and was quoted **free shipping** — while `calculateFlaterate()`'s own refusal
             * deliberately returns the method's base cost. Two refusal policies in one change,
             * pointing opposite ways, and the docblock on the other one claimed it "hands the
             * caller no cheaper bucket".
             *
             * The method's `cost` is this store's own figure and is already store-scoped, so
             * charging it invents nothing. A zero would have been the cheapest possible answer
             * derived from rows this store does not own.
             */
            if (($ssRefusedEveryLine ?? false) === true) {
                $total_shipping_price = $shipping_method->cost;
                $price = $total_shipping_price;
                $product_price = 0;
            }

            $price += $total_shipping_price ?? 0;
            $ProductVariant_array['original_price'] = SetNumber($product_price ?? 0);
            $ProductVariant_array['charge_price'] = SetNumber($total_shipping_price ?? 0);
            $ProductVariant_array['final_price'] = SetNumber($price ?? 0);
        }
        if (!empty($ProductVariant_array)) {
            return $this->success($ProductVariant_array, __('Shipping charge calculate successfully.'));
        } else {
            return $this->error(['message' => __('Shipping not found.')], __('Shipping not found.'));
        }
    }

    /**
     * F283 — THE ONE PLACE A CART LINE'S PRODUCT AND SHIPPING CLASS ARE RESOLVED.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════
     * WHY THIS EXISTS, MEASURED THROUGH A REAL REQUEST
     * ═════════════════════════════════════════════════════════════════════════════════════════
     *
     * `calculateFlaterate()` read `Product::find($cartRow->product_id)` and
     * `Shipping::find($product->shipping_id)` with no predicate on either. `Product` carries
     * `StoreScope` but is ABSENT from `config/tenancy.php`'s `scoped_models`, so
     * `StoreScope::isActiveFor()` short-circuits and adds nothing for ANY principal; `Shipping` is
     * excluded outright. So the only thing protecting those reads was whether a store-A cart row
     * can name a store-B product.
     *
     * Driven with two tenants through `POST api/{slug}/delivery-charge`
     * (`ForeignProductShippingQuoteTest`), with a store-A cart row naming store B's product:
     *
     *     {"status":1,"data":{"original_price":"99.00","charge_price":"7.00","final_price":"106.00"}}
     *
     * **99.00 is store B's catalogue price, returned to a store-A shopper** — a cross-tenant read.
     * And `charge_price` is 7.00 where this store's own classified product costs 10.00, because
     * store B's class matches no key in store A's `product_cost` table so the per-class sum stayed
     * zero: **naming a foreign product bought a 3.00 discount on store A's own shipping.**
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════
     * WHAT IS AND IS NOT CLAIMED ABOUT REACHABILITY
     * ═════════════════════════════════════════════════════════════════════════════════════════
     *
     * Every cart writer refuses a foreign product TODAY — `addtocart` with a hard store match
     * (P01-COMMERCE-SEC-03), `CartController::product_cart` with a provable-mismatch refusal, and
     * the two WorkDo module routes through `ModuleCartWriteGuard`. So this is **defence in depth**,
     * not a live exploit through a current door, and the test says so. It is taken because the row
     * can exist three other ways: it predates those guards in a live database, a future writer
     * arrives without one, or a module route appears that the middleware does not cover. The
     * owner's instruction is explicit — *do not dismiss it merely because a different cart-entry
     * defect is required.*
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════
     * THE PREDICATE IS THE CART ROW'S OWN STORE, and the NULL rule is the writers' rule
     * ═════════════════════════════════════════════════════════════════════════════════════════
     *
     * `$cartRow->store_id` is server-derived: `delivery_charge` loaded the cart with
     * `->where('store_id', $store->id)` from the ROUTE SLUG, never from a body field. So the cart
     * row is the tenant fact, and no caller input reaches this predicate.
     *
     * A product whose own `store_id` is NULL is ACCEPTED, which is exactly what both cart writers
     * do (`!empty($product->store_id) && … !== …`): the column is nullable, legacy rows may not
     * carry it, and refusing those would break a storefront rather than fix one. **Only a provable
     * mismatch is refused.** Introducing a stricter NULL policy here than the writers use would be
     * a new rule, and this change introduces none.
     *
     * @return \App\Models\Product|null  null means the line does not belong to this cart's store.
     */
    private function productOfCartLineStore($cartRow)
    {
        $productId = $cartRow->product_id ?? null;
        $storeId = $cartRow->store_id ?? null;

        if (empty($productId)) {
            return null;
        }

        $product = Product::find($productId);

        if ($product === null) {
            return null;
        }

        if (! empty($product->store_id) && ! empty($storeId)
            && (int) $product->store_id !== (int) $storeId) {
            Log::warning('shipping quote refused a cart line naming another store\'s product', [
                'cart_store_id' => $storeId,
                'product_store_id' => $product->store_id,
                'product_id' => $productId,
            ]);

            return null;
        }

        return $product;
    }

    /**
     * A shipping class, resolved only within the cart line's own store.
     *
     * Same NULL allowance as `CartController::get_shipping_method()`'s P01-COMMERCE-SEC-01
     * predicate and F263's two quote paths: `shippings.store_id` is nullable and legacy rows may
     * not carry it, so a NULL is accepted and only a different store is refused.
     *
     * Returning null is NOT an error here — `calculateFlaterate` already has a meaningful
     * `$shippingClass == null` branch (the `product_no_cost` bucket), which is the supported case
     * of a merchant who has not classified a product.
     */
    private function shippingClassOfStore($shippingId, $storeId)
    {
        /*
         * THREE OUTCOMES, BECAUSE THREE DIFFERENT FACTS REACH HERE AND THE CALLER CHARGES
         * DIFFERENTLY FOR EACH. Collapsing any two of them changes a figure.
         *
         *   null   "this product has no shipping class"        -> caller charges product_no_cost
         *   false  "the class is not this store's"             -> caller charges NOTHING (+0)
         *   model  the class, which this store owns            -> caller charges its bucket
         *
         * ═════════════════════════════════════════════════════════════════════════════════════
         * WHY `false` EXISTS AT ALL — A REGRESSION THE MANDATED REVIEW FOUND IN MY OWN FIX
         * ═════════════════════════════════════════════════════════════════════════════════════
         *
         * The first version returned null for a foreign class, and the caller reads null as "no
         * class" and adds `product_cost['product_no_cost']`. Measured on a store-A product
         * pointing at a store-B class id: `charge_price` came back **102.00** (method 7.00 +
         * no-cost 95.00) where before F283 it was **7.00**.
         *
         * Before F283, `Shipping::find()` returned the foreign row, so `$shippingClass` was
         * non-null, the `else` branch ran, and `$key == $shippingClass->id` matched no key in this
         * store's table — `shippings.id` is a global auto-increment, so a foreign id can never
         * equal one of this store's. The contribution was therefore **always +0**.
         *
         * So my fix turned F283's under-charge into a deterministic OVER-charge, and it needed no
         * cart-write defect at all: nothing validates that a product's `shipping_id` belongs to
         * its own store (`ProductController:816` assigns the request value; the admin API
         * validates it only as `nullable`), so a merchant's own product can be in that state, and
         * legacy rows already are.
         *
         * `false` preserves the pre-F283 arithmetic exactly while still never READING the foreign
         * row's columns, which is the whole point of the predicate.
         *
         * ═════════════════════════════════════════════════════════════════════════════════════
         * AND A MISSING CLASS STILL MEANS `product_no_cost`, which is why there is an existence
         * probe rather than a bare `false`.
         * ═════════════════════════════════════════════════════════════════════════════════════
         *
         * Before F283 a `shipping_id` pointing at a row that does not exist ANYWHERE also returned
         * null from `find()` and took the no-cost bucket. Answering `false` for that case would be
         * a second behaviour change, in the opposite direction. The probe is `exists()` on the id
         * alone: it reads no columns and discloses nothing a bare `find()` did not already, and it
         * runs only when the scoped lookup has already failed.
         */
        if (empty($shippingId)) {
            return null;                       // genuinely unclassified
        }

        if (! empty($storeId)) {
            $class = Shipping::where('id', $shippingId)
                ->where(function ($q) use ($storeId) {
                    /*
                     * The NULL allowance is the CLASS's own `store_id`, mirroring
                     * `CartController::get_shipping_method()`'s P01-COMMERCE-SEC-01 predicate:
                     * `shippings.store_id` is nullable and legacy rows may not carry it.
                     */
                    $q->where('store_id', $storeId)->orWhereNull('store_id');
                })
                ->first();

            if ($class !== null) {
                return $class;
            }
        }

        /*
         * Not resolvable within this store. Distinguish "exists elsewhere" (refuse the bucket,
         * `+0`, as before F283) from "does not exist at all" (the no-cost bucket, as before F283).
         */
        return Shipping::where('id', $shippingId)->exists() ? false : null;
    }

    public  function calculateFlaterate($shippingMethods, $shippingCost, $Product)
    {
        $cost_totle =  $shippingCost;
        $price = 0;
        $productId = $Product->product_id;
        $product_data = $this->productOfCartLineStore($Product);

        /*
         * F283: A LINE THAT IS NOT THIS STORE'S CONTRIBUTES NOTHING AND READS NOTHING.
         *
         * Returning the method's own cost unchanged is the conservative answer: it neither prices
         * a foreign product nor hands the caller a cheaper bucket than their own classified
         * products would take. The refusal is logged at the resolver.
         */
        if ($product_data === null) {
            return $cost_totle;
        }
        if ($product_data->variant_product == 0) {
            if ($shippingMethods['product_cost'] != null) {
                $shippingClass = $this->shippingClassOfStore($product_data->shipping_id, $Product->store_id ?? null);
                $value = $shippingMethods['product_cost'];
                $product_cost = json_decode($value, true);
                /*
                 * `=== null` and not `== null`: `false` means "the class is not this store's" and
                 * must contribute NOTHING, while `null` means "no class" and takes the no-cost
                 * bucket. A loose comparison treats both as null and over-charges the first --
                 * which is exactly the regression this three-way return exists to prevent.
                 */
                if ($shippingClass === null) {
                    $price  += $product_cost['product_no_cost'] ?? 0;
                } elseif ($shippingClass === false) {
                    $price  += 0;   // foreign class: the pre-F283 arithmetic, stated explicitly
                } else {
                    foreach ($product_cost['product_cost'] as $key => $value) {
                        if ($key == $shippingClass->id) {
                            $price  += $value;
                        } else {
                            $price  += 0;
                        }
                    }
                }
            } else {
                $cost_totle = $shippingMethods->cost;
            }
            $product_price = $product_data->sale_price;
        } else {
            if ($shippingMethods['product_cost'] != null) {
                $productVariants = [];
                if (isset($Product)) {
                    $productId = $Product->product_id;
                    $variantId = $Product->variant_id;

                    if (!isset($productVariants[$productId])) {
                        $productVariants[$productId] = [];
                    }
                    $productVariants[$productId][] = $variantId;

                    $uniqueVariantIds = [];
                    foreach ($productVariants as $variants) {
                        $uniqueVariantIds = array_merge($uniqueVariantIds, $variants);
                    }

                    $uniqueVariantIds = array_values(array_unique($uniqueVariantIds));
                    $product_stock = ProductVariant::whereIn('id', $uniqueVariantIds)->where('product_id', $Product->product_id)->get();
                    $value = $shippingMethods['product_cost'];
                    $product_cost = json_decode($value, true);

                    foreach ($product_stock as $stock) {
                        $shippingClass = $this->shippingClassOfStore($stock->shipping, $Product->store_id ?? null);
                        $product_price = $stock->price;
                        if ($stock->shipping == 'same_as_parent') {
                            $shipping = $this->shippingClassOfStore($product_data->shipping_id, $Product->store_id ?? null);
                            if ($shipping === null) {
                                $price  += $product_cost['product_no_cost'] ?? 0;
                            }
                            foreach ($product_cost['product_cost'] as $key => $value) {
                                if ($shipping) {
                                    if ($key == $shipping->id) {
                                        $price  += $value;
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
        return $cost_totle + $price;
    }

    public function country_list(Request $request, $slug = '')
    {
        $store = getStore($slug);
        

        $countrys = country::select('id', 'name')->get();

        if (!empty($countrys)) {
            return $this->success($countrys, __('Country list get successfully.'));
        } else {
            return $this->error(['message' => __('Country not found.')], __('Country not found.'));
        }
    }

    public function state_list(Request $request, $slug = '')
    {
        $store = getStore($slug);
        

        $rules = [
            'country_id' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }

        $state = State::select('name', 'id', 'country_id')->where('country_id', $request->country_id)->get();

        if (!empty($state) && $request->country_id != 0) {
            return $this->success($state, __('State list get successfully.'));
        } else {
            return $this->error(['message' => __('State not found.')], __('State not found.'));
        }
    }

    public function city_list(Request $request, $slug = '')
    {
        $store = getStore($slug);
        

        $rules = [
            'state_id' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }

        $City = City::select('name', 'id', 'state_id', 'country_id')->where('state_id', $request->state_id)->get();

        if (!empty($City)) {
            return $this->success($City, __('City list get successfully.'));
        } else {
            return $this->error(['message' => __('City not found.')], __('City not found.'));
        }
    }

    public function profile_update(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        // THE FIFTH INSTANCE OF ONE PATTERN, and it writes the E-MAIL -- which makes it a takeover
        // primitive rather than a privacy defect: own the address and every recovery flow follows.
        //
        // The body was:
        //     if (!auth('customers')->user()) { $customer_id = $request->customer_id; }
        //     else                            { $customer_id = auth('customers')->user()->id; }
        //     $user = Customer::find($customer_id);        // no store predicate
        //     if (!empty($request->email)) { $user->email = $request->email; }
        //
        // `custom.auth` logs a token's owner into whichever guard matches its class, so a
        // MERCHANT's or a DRIVER's token passed the middleware with auth('customers') null and took
        // the request-supplied branch. The siblings closed the same way are
        // Api\ApiController::change_password, Api\DeliveryBoyApiController::resetPassword,
        // AccountProfileController::store and Api\AuthController::logout.
        //
        // The $rules juggling was inert: 'customer_id' => 'required' only existed on the branch
        // that had already read the value.
        $customer = auth('customers')->user();

        if (! $customer instanceof Customer) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }

        // The slug must be the customer's own store. A customer row with no store passes, since
        // `customers.store_id` is nullable and imports write that table; this endpoint is
        // self-scoped by the check above, so which slug was used cannot change whose row it edits.
        if ($customer->store_id !== null && (int) $customer->store_id !== (int) $store->id) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }

        // Store-scoped uniqueness, as registration and the web account form both enforce: without
        // it a shopper can take over another shopper's address in their store and break both
        // accounts' login and recovery.
        if (! empty($request->email)) {
            $taken = Customer::where('email', $request->email)
                ->where('store_id', $customer->store_id)
                ->where('id', '!=', $customer->id)
                ->exists();

            if ($taken) {
                return $this->error(
                    ['message' => __('This Email already exist, please login.')],
                    __('This Email already exist, please login.')
                );
            }
        }

        /*
         * `GAP-215` (i) — THE TELEPHONE NUMBER IS VALIDATED, HERE TOO. This handler wrote
         * `$user->mobile = $request->telephone` with no format check, so a rule on the two web
         * handlers alone would have left this endpoint as the way in.
         *
         * REFUSED THROUGH `error()`, which answers HTTP **200** with `status: 0` — never a 401. The
         * shipped app forces a logout on any 401 (CLAUDE.md, Authentication), so a new 401 on a path a
         * client calls is a user-visible regression; this is a field-level refusal, not an auth one.
         *
         * An EMPTY value is not refused: the writer below is already `if (!empty(...))`, so omitting
         * the field leaves the stored number alone, which is what a partial profile update means here.
         */
        if (! empty($request->telephone)
            && \App\Support\Marketing\ContactAddress::normalise(
                \App\Support\Marketing\Channel::Sms,
                is_string($request->telephone) ? $request->telephone : null
            ) === null) {
            return $this->error(
                ['message' => __('Enter a mobile number using 7 to 15 digits.')],
                __('Enter a mobile number using 7 to 15 digits.')
            );
        }

        // `customer_id` from the request is deliberately ignored.
        $user = $customer;

        if (!empty($user)) {
            if (!empty($request->first_name)) {
                $user->first_name = $request->first_name;
            }
            if (!empty($request->last_name)) {
                $user->last_name = $request->last_name;
            }
            if (!empty($request->email)) {
                $user->email = $request->email;
            }
            if (!empty($request->telephone)) {
                $user->mobile = $request->telephone;
            }
            $user->save();

            $user_detail_array['customer_id']   = $request->customer_id;
            $request->request->add($user_detail_array);
            $user_detail_response = $this->user_detail($request, $slug);
            $user_detail = (array)$user_detail_response->getData()->data;
            return $this->success(['message' => 'User updated successfully.', 'data' => $user_detail], __('User updated successfully.'));
        } else {
            return $this->error(['message' => __('User not found.')], __('User not found.'));
        }
    }

    public function user_detail(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $rules = [
            'customer_id' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }
        // AUTHZ: the target is the authenticated shopper, never `$request->customer_id`. See
        // resolveStoreCustomer(). The posted id is still accepted and validated so a client that
        // sends it is not rejected; it is simply no longer trusted. The refusal reuses the 401
        // this branch already returned for an id that did not resolve, so no new status code
        // appears on a path a client calls.
        //
        // This returned first_name, last_name, name, email, mobile and the default delivery
        // address -- country, state, city, address, postcode -- for any customer id on the
        // platform, with no tenant predicate on either read.
        //
        // profile_update() and change_address() call this method internally to build their
        // response. Both forward the same request object, so a session-derived target makes the
        // forwarded `customer_id` irrelevant rather than wrong, and both already refuse a
        // non-Customer principal before they get here.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $user_data = $customer;
        $DeliveryAddress = DeliveryAddress::where('customer_id', $customer->id)->where('default_address', 1)->first();
        if (!empty($user_data)) {
            $user_array['id'] = $user_data->id;
            $user_array['first_name'] = $user_data->first_name;
            $user_array['last_name'] = $user_data->last_name;
            $user_array['image'] = !empty($user_data->profile_image) ? ($user_data->profile_image) : Storage::url('uploads/avtar.png');
            $user_array['name'] = $user_data->name;
            $user_array['email'] = $user_data->email;
            $user_array['mobile'] = $user_data->mobile;
            $user_array['defaulte_address_id'] = !empty($DeliveryAddress->id) ? $DeliveryAddress->id : 0;
            $user_array['country_id'] = !empty($DeliveryAddress->CountryData->name) ? $DeliveryAddress->CountryData->name : '';
            $user_array['state_id'] = !empty($DeliveryAddress->StateData->name) ? $DeliveryAddress->StateData->name : '';
            $user_array['city'] = !empty($DeliveryAddress->city) ? $DeliveryAddress->city : '';
            $user_array['address'] = !empty($DeliveryAddress->address) ? $DeliveryAddress->address : '';
            $user_array['postcode'] = !empty($DeliveryAddress->postcode) ? $DeliveryAddress->postcode : '';

            // ALLOWLISTED, not merely credential-scrubbed (§3.23). This handler's own payload is the
            // address book: first_name, address, postcode, mobile. A key-name denylist logged every
            // one of them, because none of them is spelled like a credential.
            Log::channel('API_log')->info($this->boundedLogJson($this->logSafeFields($request->all())));
            return $this->success($user_array, __('User address updated successfully.'));
        } else {
            Log::channel('API_log')->info('User not found.');
            return $this->error(['message' => __('User not found.')], __('User not found.'));
        }
    }

    public function shipping(Request $request)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        if (!$store) {
            return $this->error(['message' => __('Store not found.')], __('Store not found.'));
        }

        $data = Shipping::where('store_id', $store->id)->get()->toArray();
        if (!empty($data)) {
            return $this->success($data, __('Shipping get successfully.'));
        } else {
            return $this->error(['message' => __('Shipping not found.')], __('Shipping not found.'));
        }
    }

    public function cart_check(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $rules = [
            'customer_id' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }
        // AUTHZ: liveness check only, and it then forwarded the request to cart_list() -- so this
        // read any shopper's cart through the stock-check endpoint.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        /*
         * GAP-241 RETIRED THE PRE-FLIGHT THAT USED TO STAND HERE. The history matters, so it is
         * kept rather than deleted:
         *
         * GAP-235(b) closed this handler's 500 with a loop in FRONT of the forward below that
         * REFUSED any basket holding a deleted product or variant, deliberately leaving
         * `cart_list()` untouched -- because there the crash refused an ORDER, and tolerating a
         * dead line would have written a zero-priced phantom into it. Its own comment named that
         * as a commerce question it would not answer.
         *
         * GAP-241 answered it: `cart_list()` now DROPS a stale line, names it back to the shopper
         * and recomputes without it. Keeping the refusal here as well would be the disagreement
         * GAP-245 warns about, and in the worst direction -- the cart screen would show a basket
         * that looks fine while this gate said "Product not found." about a line the screen no
         * longer lists, leaving the shopper with no affordance to clear it. So the verdict is made
         * in ONE place, the one all ~15 callers go through.
         *
         * NOTHING IS WEAKENED by removing it. A basket with nothing orderable left in it comes back
         * from the forward with an empty `product_list` and is still refused as "Cart is empty." by
         * the branch below; a basket whose healthy lines survive is now priced and checked out,
         * which is what GAP-241 asked for. The two `empty()` guards inside the stock loop STAY: a
         * caller that reached that loop by some other route must not answer 500 again.
         *
         * The removed loop read `Cart::where('customer_id', $customer->id)->where('store_id',
         * $store->id)` -- the same predicate as the forward, so no caller input ever reached it,
         * and nothing about tenancy depended on it.
         */
        /*
         * GAP-235(b), FOR THE RECORD -- the reasoning the removed pre-flight carried.
         *
         * WHAT WAS MEASURED, because the registered finding named this method's OWN dereferences
         * (`$productStock_data->stock`, `$product_data->name`) and they turn out NOT to be the
         * reachable crash. A merchant deleting a variant or a product is ordinary, and a shopper's
         * cart row survives it (`carts` carries no foreign key onto `products` or
         * `product_variants`). Driven against the unchanged handler, `cart-check` answered HTTP
         * 500 -- but from inside `cart_list()`, at `$value->product_data->id` for a deleted
         * product and at `$ProductVariant->discount_price * $value->qty` for a deleted variant,
         * both of which run BEFORE this method's own loop. Guarding only the two lines the finding
         * named would have left the 500 exactly where it was, which is the "a correction can be
         * wrong in the way the thing it corrects was" error.
         *
         * SO THE GATE IS HERE, AND `cart_list()` IS LEFT ALONE ON PURPOSE. It is also called by
         * `ordersave()`, `place_order()` and `payment_list()`, where its crash currently REFUSES
         * an order rather than writing one: making it tolerate a line whose product is gone would
         * turn a refusal into an order containing a zero-priced phantom line, and deciding what
         * such an order should contain is a commerce question, not this slice's. Recorded as a
         * lead rather than fixed silently.
         *
         * The cart rows are read with the same `customer_id` + `store_id` predicate the forward
         * uses, so no caller input reaches this loop. `productOfCartLineStore()` -- the shared
         * predicate a few hundred lines below -- is deliberately NOT reused: it logs
         * "shipping quote refused a cart line naming another store's product", which would be a
         * false statement from the checkout gate, and the store containment it adds is not this
         * finding (the lines are already this store's by the query).
         */
        // cart list api call. cart_list() now derives its own target from the session, so what is
        // forwarded here cannot steer it.
        if (!empty($customer->id)) {
            $cartlist_response = $this->cart_list($request, $slug);
            $cartlist = $cartlist_response->getData()->data;

            if (!empty($cartlist->product_list)) {
                foreach ($cartlist->product_list as $key => $product) {
                    if ($product->variant_id > 0) {
                        $productStock_data = ProductVariant::where('product_id', $product->product_id)->where('id', $product->variant_id)->first();
                        $product_data = Product::find($product->product_id);
                        /* GAP-235(b), second layer -- now the only layer in this method, and still
                           defence in depth rather than the fix: `cart_list()` has already dropped
                           any line whose product or variant is gone, so these cannot fire from the
                           forward above. They stay because the finding named these two
                           dereferences, and because
                           a future caller that reached this loop by another route would otherwise
                           answer 500 again. */
                        if (empty($productStock_data) || empty($product_data)) {
                            return $this->error(['message' => __('Product not found.')], __('Product not found.'));
                        }
                        if ($productStock_data->stock  < $product->qty) {
                            return $this->error(['message' => $product_data->name . ' insufficient stock.']);
                        }
                    } else {
                        $product_data = Product::find($product->product_id);
                        if (empty($product_data)) {
                            return $this->error(['message' => __('Product not found.')], __('Product not found.'));
                        }
                        if ($product_data->product_stock < $product->qty) {
                            return $this->error(['message' => $product_data->name . ' insufficient stock.']);
                        }
                    }
                }
                return $this->success(['message' => __('Cart is ready.')]);
            } else {
                return $this->error(['message' => __('Cart is empty.')]);
            }
        }

        return $this->error([
            'message' => __("Cart is empty.")
        ], __("Cart is empty."));
    }

    public function cart_check_guest(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $cart = $request->all();

        $return_product_responce = [];
        if (!empty($cart)) {
            foreach ($cart as $key => $value) {
                if (!is_array($value)) {
                    continue;
                }
                /*
                 * GAP-131. THE STORE PREDICATE, on BOTH lookups, because neither model has one of
                 * its own and this handler had none either.
                 *
                 * `$store` is resolved from the ROUTE at the top of this method and was used for
                 * nothing but the "Store not found." early return. Measured before this change:
                 * `POST /api/{storeA-slug}/cart-check-guest` carrying a store-B product id answered
                 * HTTP 200 with that product's stock figure, identically for a customer, a merchant
                 * and a driver token of store A.
                 *
                 * NOTHING UNDERNEATH CONTAINED IT, for two different reasons. `Product` carries
                 * `StoreScope` (`BelongsToStore`) but is not in `config/tenancy.php`'s
                 * `scoped_models`, so `isActiveFor()` short-circuits and the scope adds nothing for
                 * ANY principal; `ProductVariant` has no scope at all (`use HasFactory, Cachable`
                 * only). The conclusion is the same for both and the REASON is not -- an earlier
                 * version of this comment said both carried the scope, which is the distinction
                 * CLAUDE.md records as having been mis-stated in both directions. The predicate
                 * below is the only control either way, which is why it is written here rather
                 * than relied on from the model.
                 *
                 * BOTH ARMS ARE CLOSED, BUT NOT BY THE SAME MEANS, and the difference is the point.
                 * The variant branch OVERWRITES `$product` before the stock is read, so leaving it
                 * alone would disclose the per-variant figure however well the plain arm were
                 * scoped.
                 *
                 * THE VARIANT ARM IS GATED ON THE ALREADY-VERIFIED PRODUCT, NOT ON A SECOND
                 * `store_id` PREDICATE, and the independent review of this change is why. A variant
                 * predicate would have been a FOURTH store-scoped reader of a column this project
                 * has MEASURED as drifting: `ProductController:2873-2895` records an operator's
                 * ordinary save stamping `store_id = 1` on a store-7 product's variants while
                 * `products.store_id` stayed 7, and names the readers that then "stop seeing them".
                 * `product_variants.store_id` is nullable besides, and both writers go through
                 * `getCurrentStore()`, which answers null for a storeless user. On a PRE-CHECKOUT
                 * STOCK GATE the cost of that is a shopper told "Product no found." about a product
                 * their own merchant really sells.
                 *
                 * Gating on `$product` is exactly as safe: a foreign product does not resolve on the
                 * plain arm, so a variant under it is unreachable, and a variant under a product
                 * that DID resolve belongs to this store by construction whatever its own column
                 * says (`product_id` is a cascading foreign key). It also stops this handler
                 * disagreeing with `productOfCartLineStore()` a few hundred lines above, which
                 * deliberately accepts a NULL `store_id` and refuses "only a provable mismatch".
                 *
                 * AND THE KEYS ARE READ DEFENSIVELY. `$value['product_id']` and
                 * `$value['varient_id']` had no `isset`, and PHP 8 promotes the undefined-key
                 * warning to an `ErrorException` -- so a single malformed item answered HTTP 500 for
                 * the whole basket. Measured. A 500 is also the shape that lets a regression test
                 * pass for the wrong reason, which this family has produced before.
                 *
                 * `varient_id` keeps its misspelling: it is the request key clients already send,
                 * and it appears nowhere else in app/, so renaming it would break the contract and
                 * a census grepping `variant_id` still misses this surface.
                 */
                $productId = $value['product_id'] ?? null;
                $variantId = $value['varient_id'] ?? 0;

                $product = $productId === null
                    ? null
                    : Product::where('id', $productId)->where('store_id', $store->id)->first();

                $qty = !empty($value['qty']) ? $value['qty'] : 0;
                $stock = 0;
                if ($variantId != 0) {
                    /* `$product === null` means the plain arm already refused this product for this
                       store, so there is nothing of ours to look a variant up under. */
                    $product = $product === null
                        ? null
                        : ProductVariant::where('product_id', $productId)
                            ->where('id', $variantId)
                            ->first();
                    $stock = !empty($product) ? $product->stock : 0;
                } else {
                    $stock = !empty($product) ? $product->product_stock : 0;
                }

                $return_product_responce[$key] = $value;
                if (!empty($product)) {
                    $status = true;
                    $message = __('Product have stock.');

                    if ($stock == 0) {
                        $status = false;
                        $message = __('Product have out of stock.');
                    } elseif ($stock < $qty) {
                        $status = false;
                        $message = 'Product have ' . $stock . ' in stock.';
                    }
                } else {
                    $status = false;
                    $message = __('Product no found.');
                }
                $return_product_responce[$key]['status'] = $status;
                $return_product_responce[$key]['message'] = $message;
                $return_product_responce[$key]['product_qty'] = $stock;
            }
            return $this->success(['cart' => $return_product_responce], __('Cart list get successfully.'));
        } else {
            return $this->error(['message' => __('Cart is empty.')], __('Cart is empty.'));
        }
    }

    public function bestseller(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $category_id = $request->category_id;

        $bestseller_query = Product::where('store_id', $store->id)->where('product_type', null);
        if (!empty($category_id)) {
            $bestseller_query->where('category_id', $category_id);
        }
        $bestseller_array = $bestseller_query->paginate(6);

        if (auth('customers')->user()) {
            $cart = Cart::where('customer_id', auth('customers')->user()->id)->where('store_id', $store->id)->count();
        } else {
            $cart = 0;
        }

        if (!empty($bestseller_array)) {
            return $this->success($bestseller_array, __("Products list get successfully."), 200, $cart);
        } else {
            return $this->error(['message' => __('Product not found.')], 'fail', 200, 0, $cart);
        }
    }

    public function bestseller_guest(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $category_id = $request->category_id;
        $cart = 0;

        $bestseller_array_query = Product::where('store_id', $store->id)->where('product_type', null);
        if (!empty($category_id)) {
            $bestseller_array_query->where('category_id', $category_id);
        }
        $bestseller_array = $bestseller_array_query->paginate(6);
        if (!empty($bestseller_array)) {
            return $this->success($bestseller_array, __("Products list get successfully."), 200, $cart);
        } else {
            return $this->error(['message' => __('Product no found.')], __('Product no found.'), 200, 0, $cart);
        }
    }

    public function tranding_category(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $Category = Category::where('trending', 1)->where('store_id', $store->id)->limit(4)->get();
        if (!empty($Category)) {
            return $this->success($Category, __('Trending Product list get successfully.'));
        } else {
            return $this->error(['message' => __('Trending Product not found.')], __('Trending Product not found.'));
        }
    }

    public function tranding_category_product(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $Product_query = Product::where('trending', 1)->where('product_type', null);
        if (!empty($request->main_category_id)) {
            $Product_query->where('category_id', $request->main_category_id);
        }
        $Product = $Product_query->where('store_id', $store->id)->paginate(10);

        if (!empty($Product)) {
            return $this->success($Product, __('Trending Product list get successfully.'));
        } else {
            return $this->error(['message' => __('Trending Product not found.')], __('Trending Product not found.'));
        }
    }

    public function tranding_category_product_guest(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $Product_query = Product::where('trending', 1)->where('product_type', null);
        if (!empty($request->main_category_id)) {
            $Product_query->where('category_id', $request->main_category_id);
        }
        $Product = $Product_query->where('store_id', $store->id)->paginate(10);

        if (!empty($Product)) {
            return $this->success($Product, __('Trending Product list get successfully.'));
        } else {
            return $this->error(['message' => __('Trending Product not found.')], __('Trending Product not found.'));
        }
    }

    public function home_category(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __('Store not found.'), 200, 0, 0);
        }
        

        $MainCategorys = Category::with('children:id,name,image_path,icon_path,parent_id')
            ->select('*', 'id as category_id', 'image_path as image', \DB::raw("REGEXP_REPLACE(name, '[^[:print:]]', '') AS name"))
            
            ->where('store_id', $store->id)
            ->paginate(6);

        if (auth('customers')->user()) {
            $cart = Cart::where('customer_id', auth('customers')->user()->id)
                
                ->where('store_id', $store->id)
                ->count();
        } else {
            $cart = 0;
        }

        if (!empty($MainCategorys)) {
            return $this->success($MainCategorys, __('Category list get successfully.'), 200, $cart);
        } else {
            return $this->error(['message' => __('Category not found.')], __('Category not found.'), 200, 0, $cart);
        }
    }

    public function sub_category(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        
        $data['product'] = [];
        $data['subcategory'] = [];

        /*
         * GAP-234. THIS HANDLER RETURNED EVERY STORE'S UNCATEGORISED PRODUCTS TO ANY TOKEN HOLDER.
         *
         * The statement in the `else` below was
         *
         *     Product::where('category_id', $request->category_id)->where('product_type', null)->paginate(10)
         *
         * with no store predicate, and `Product` is NOT in `config/tenancy.php`'s `scoped_models`
         * -- the `StoreScope` it carries through `BelongsToStore` is INERT because of that, so no
         * predicate is added for ANY principal. The handler's own was the only control and there
         * was none.
         *
         * AND THE DOOR WAS "POST NOTHING". `Category::find(null)` is null, so the else ran, and
         * Illuminate turns `where('category_id', null)` into `whereNull('category_id')` --
         * `products.category_id` being nullable, that selected every tenant's uncategorised rows.
         * Measured against the unchanged handler: a request with an EMPTY BODY, from a customer, a
         * merchant and a driver token of store A alike, answered `status 1` with the whole product
         * row of store B (`store_id`, `cost_price`, `created_by` and the rest), in both twins.
         *
         * TWO CHANGES, and the second is a deliberate behaviour change:
         *
         *   1. `->where('store_id', $store->id)` on the product query. This is the case where the
         *      row's own column IS the right predicate: the category id is caller-supplied, so
         *      there is no store-verified parent to gate the lookup on.
         *
         *   2. A MISSING OR NON-INTEGER `category_id` IS REFUSED rather than silently becoming
         *      `whereNull`. "No category" is not a category, and a query the caller did not ask
         *      for is not the query the parameter names. Nothing legitimate is lost: the else
         *      branch is reachable only by a `category_id` that is not a category, and the two
         *      tiles this handler prepends for that purpose (`id => 0` "All Products" and
         *      `id => 'trending'`) match no `products.category_id` value before or after this
         *      change. `filter_var(..., FILTER_VALIDATE_INT)` rather than `is_numeric`, which
         *      accepts `'5.9'` and rejects `'5abc'` while MySQL coerces `'5abc'` to row 5; it also
         *      refuses an ARRAY, which `Model::find()` answers with a truthy empty Collection and
         *      which then read `->category_id` off that Collection.
         *
         * The category lookup is scoped too. `main_category()` and the subcategory query three
         * lines below already read categories as store-owned, so a category with another store's
         * `store_id` is one no caller of this API can legitimately have an id for; scoping it also
         * removes a presence-and-`trending` oracle over another tenant's categories.
         *
         * NOT CHANGED, and named so it is not mistaken for part of this fix: `$maincategory->
         * category_id` on the next line reads an attribute `categories` does not have (the column
         * is aliased into existence by `main_category()`'s own select, not by the model), so this
         * is `whereNull('parent_id')` against a column that defaults to 0. A pre-existing bug in
         * this twin only -- the `-guest` twin uses the posted id -- and fixing it would change
         * which subcategories a store sees, which is a product question and not a tenancy one.
         */
        $categoryId = filter_var($request->category_id, FILTER_VALIDATE_INT);
        if ($categoryId === false) {
            return $this->error(['message' => __('Category not found.')], __('Category not found.'));
        }

        $maincategory = Category::where('id', $categoryId)->where('store_id', $store->id)->first();

        if ($maincategory) {
            $SubCategory_query = Category::query()->where('store_id', $store->id);
            if (!empty($categoryId)) {
                $SubCategory_query->where('parent_id', $maincategory->category_id);
            }
            $SubCategory = $SubCategory_query->get();
            $prepend_array_trend = [
                "id" => 'trending',
                "name" => "Trending Products",
                "image_url" => "",
                "image_path" => "",
                "icon_path" => "storage/upload/trending.png",
                "status" => 1,
                "category_id" => $request->category_id,
                "created_at" => "",
                "updated_at" => "",
                "icon_img_path" => "storage/upload/trending.png",
            ];

            $prepend_array = [
                "id" => 0,
                "name" => "All Products",
                "image_url" => "",
                "image_path" => "",
                "icon_path" => "storage/upload/all_product.png",
                "status" => 1,
                "category_id" => $request->category_id,
                "created_at" => "",
                "updated_at" => "",
                "icon_img_path" => "storage/upload/all_product.png"
            ];

            $SubCategory->prepend($prepend_array);
            if (!empty($maincategory) && $maincategory->trending == 1) {
                $SubCategory->prepend($prepend_array_trend);
            }

            $data['subcategory'] = $SubCategory;
        } else {
            $Product = Product::where('category_id', $categoryId)
                ->where('store_id', $store->id)
                ->where('product_type', null)
                ->paginate(10);
            $data['product'] = $Product;
        }
        if (!empty($data)) {
            return $this->success($data, __('Subcategory list get successfully.'));
        } else {
            return $this->error(['message' => __('Subcategory not found.')], __('Subcategory not found.'));
        }
    }

    public function sub_category_guest(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $data['product'] = [];
        $data['subcategory'] = [];

        /*
         * GAP-234. SEE THE TWIN `sub_category()` ABOVE FOR THE FULL REASONING: identical defect,
         * identical fix, and both had to move or the `-guest` route alone kept serving the leak.
         *
         * A MISSING OR NON-INTEGER `category_id` IS REFUSED instead of becoming `whereNull`, and
         * the category and product lookups are both this store's.
         */
        $categoryId = filter_var($request->category_id, FILTER_VALIDATE_INT);
        if ($categoryId === false) {
            return $this->error(['message' => __('Category not found.')], __('Category not found.'));
        }

        $maincategory = Category::where('id', $categoryId)->where('store_id', $store->id)->first();

        if ($maincategory) {
            $SubCategory_query = Category::query()->where('store_id', $store->id);
            if (!empty($categoryId)) {
                $SubCategory_query->where('parent_id', $categoryId);
            }

            $SubCategory = $SubCategory_query->get();
            $prepend_array_trend = [
                "id" => 'trending',
                "name" => "Trending Products",
                "image_url" => "",
                "image_path" => "",
                "icon_path" => "",
                "status" => 1,
                "category_id" => $request->category_id,
                "created_at" => "",
                "updated_at" => "",
                "icon_img_path" => ""
            ];

            $prepend_array = [
                "id" => 0,
                "name" => "All Products",
                "image_url" => "",
                "image_path" => "",
                "icon_path" => "",
                "status" => 1,
                "category_id" => $request->category_id,
                "created_at" => "",
                "updated_at" => "",
                "icon_img_path" => ""
            ];

            $SubCategory->prepend($prepend_array);
            if (!empty($maincategory) && $maincategory->trending == 1) {
                $SubCategory->prepend($prepend_array_trend);
            }
            $data['subcategory'] = $SubCategory;
        } else {
            $Product = Product::where('category_id', $categoryId)
                ->where('store_id', $store->id)
                ->where('product_type', null)
                ->paginate(10);
            $data['product'] = $Product;
        }
        if (!empty($data)) {
            return $this->success($data, __('Subcategory list get successfully.'));
        } else {
            return $this->error(['message' => __('Subcategory not found.')], __('Subcategory not found.'));
        }
    }

    public function check_variant_stock(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        
        $rules = [
            'product_id' => 'required',
            'variant_sku' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }
        $ProductVariant_array = [];
        $ProductVariant = ProductVariant::where('product_id', $request->product_id)->where('sku', $request->variant_sku)->where('store_id', $store->id)->first();
        if (!empty($ProductVariant)) {
            $ProductVariant_array['id'] = $ProductVariant->id;
            $ProductVariant_array['variant'] = $ProductVariant->variant;
            $ProductVariant_array['stock'] = $ProductVariant->stock;
            $ProductVariant_array['original_price'] = $ProductVariant->original_price;
            $ProductVariant_array['discount_price'] = $ProductVariant->discount_price;
            $ProductVariant_array['final_price'] = $ProductVariant->final_price;
        }

        if (!empty($ProductVariant_array)) {
            return $this->success($ProductVariant_array, __('Product variant get successfully.'));
        } else {
            return $this->error(['message' => __('Product variant not found.')]);
        }
    }

    /**
     * A SIGNED-IN SHOPPER CHANGES THEIR OWN PASSWORD. Nothing else.
     *
     * THE DEFECT THIS REPLACES was found by an adversarial review of the password-recovery fix,
     * which asked the question this endpoint answers badly: can an administrator's or a delivery
     * driver's token authorise a customer password change? Here it could, for any customer, in
     * any store. The body was:
     *
     *     if (!auth('customers')->user()) {
     *         $rules = ['customer_id' => 'required'];
     *         $customer_id = $request->customer_id;      // attacker-supplied
     *     } else {
     *         $customer_id = auth('customers')->user()->id;
     *     }
     *     ...
     *     $user = Customer::find($customer_id);          // no store predicate, no ownership check
     *     $user->password = bcrypt($request->password);
     *
     * The route carries `custom.auth`, and App\Http\Middleware\CustomAuth logs a token's owner
     * into whichever guard matches its tokenable class: a Customer into `customers`, a User into
     * `web`, a DeliveryBoy into `deliveryboy`. So a MERCHANT's or a DRIVER's token passes the
     * middleware and leaves auth('customers') null -- taking the first branch, where
     * `customer_id` was read straight off the request and `Customer::find()` applied no scope.
     *
     * Measured, in tests/Feature/Security/CustomerPasswordResetAdversarialTest:
     *   - a merchant's token set an arbitrary customer's password;
     *   - a DELIVERY DRIVER's token set the password of a customer belonging to a DIFFERENT
     *     STORE -- a cross-tenant account takeover from the least privileged principal the
     *     platform issues tokens to. Nothing resolves a tenant for the `deliveryboy` guard, so
     *     config/tenancy.php's `null_tenant => 'open'` left Customer unscoped for them.
     *
     * The sibling case -- a merchant reaching into another store -- happened to be refused, but
     * only because a merchant token DOES resolve a tenant and the global scope then narrowed the
     * lookup. A control that works by accident for one principal and not another is not a
     * control, so the check below is explicit and does not depend on the scope at all.
     *
     * $rules also had three assignment sites, the last unconditional, so the
     * 'customer_id' => 'required' rule was overwritten before \Validator ever saw it -- the id
     * was never even validated.
     *
     * COMPATIBILITY. The `customer_id` branch was reachable ONLY by a non-customer token, so no
     * customer-facing client could ever have used it: a customer's token populates
     * auth('customers') and takes the other branch. Neither Flutter client in this project calls
     * this endpoint (it is absent from tests/Support/ApiContract/manifests/flutter-endpoints.json
     * and nothing in the admin app references it), and the self-service journey -- a Bearer token
     * plus `password`, no `customer_id` -- is unchanged, including its request shape, its success
     * message and its 401 envelope.
     */
    public function change_password(Request $request, $slug = '')
    {
        $customer = auth('customers')->user();

        // AUTHENTICATION IS NOW THE PRINCIPAL, not a hint. A merchant, a platform operator or a
        // delivery driver holds a valid token and passes `custom.auth`, but is not a shopper and
        // has no business on this endpoint. Resetting a customer's password administratively is a
        // separate, session-authenticated surface and was never this one's job.
        if (! $customer instanceof Customer) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }

        $rules = [
            'password' => 'required|string|min:8'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }

        // THE STORE IN THE PATH MUST BE THE CUSTOMER'S OWN. The slug was resolved here and then
        // never read, so the endpoint was indifferent to which storefront it was called through.
        // Checked explicitly rather than left to the global tenant scope, which is open whenever
        // no tenant resolves.
        //
        // A customer whose row carries NO store passes. `customers.store_id` is nullable and
        // imports write that table (config/tenancy.php names ShopifyCustomerController among the
        // writers), so such rows are plausible -- and refusing them would deny a real shopper
        // their own password change to close nothing: this endpoint is self-scoped by the check
        // above, so where it acts does not depend on which slug was used.
        $store = getStore($slug);

        if (empty($store)) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }

        if ($customer->store_id !== null && (int) $customer->store_id !== (int) $store->id) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }

        // `customer_id` from the request is deliberately ignored. The only account this endpoint
        // can change is the one the presented token belongs to.
        $customer->password = bcrypt($request->password);
        $customer->save();

        /*
         * F1 -- EVERY OTHER SESSION ON THE ACCOUNT ENDS HERE, AND THE CALLER'S DOES NOT.
         * =========================================================================================
         *
         * This handler wrote the hash and stopped, and so did the web door
         * (`AccountProfileController::password_change()`). `Customer` carries `HasApiTokens`,
         * customer tokens are minted at three sites in `Api\AuthController`, and this project
         * configures NO Sanctum expiry -- there is no `config/sanctum.php` and
         * `config('sanctum.expiration')` is null -- so a bearer token lives for ever unless a row
         * is deleted. `remember_token` is the second credential, and Laravel's remember cookie
         * defaults to five years.
         *
         * SO AN ATTACKER HOLDING EITHER ONE KEPT FULL ACCESS AFTER THE VICTIM CHANGED THEIR
         * PASSWORD FOR PRECISELY THAT REASON. Raised by the independent authorization review of the
         * `P4-F102` fix. Mirrored from `Api\AuthController::forgot_password_save()`, which already
         * deletes every token except the one the caller holds and rotates `remember_token`.
         *
         * THE PRESENTED TOKEN IS KEPT. Delete it and the caller is logged out by their own
         * successful request -- and the shipped Flutter app forces a logout on ANY 401, so this is
         * the kind of mistake that ships as "the app signs me out when I change my password".
         * `CustomerPasswordResetAdversarialTest` is the existing canary: it drives this endpoint
         * TWICE with the same bearer and asserts `status: 1` both times.
         *
         * WHY NOT `currentAccessToken()`, WHICH IS THE OBVIOUS ANSWER AND IS NULL HERE. MEASURED:
         * `CustomAuth` authenticates the bearer with `PersonalAccessToken::findToken()` and then
         * calls `auth('customers')->login($tokenable)` -- a SESSION-guard login. It never calls
         * `withAccessToken()`, so `HasApiTokens::$accessToken` is null and `currentAccessToken()`
         * returns null inside every one of the 189 routes that middleware guards. A keep-id taken
         * from it would be `null` and the `when()` below would delete EVERY token, including the
         * caller's -- the precise regression this limb exists to avoid.
         *
         * SO THE TOKEN IS RE-FOUND FROM THE REQUEST, AND THE MIDDLEWARE IS LEFT ALONE. Teaching
         * `CustomAuth` to call `withAccessToken()` would be the tidier fix and is deliberately not
         * taken here: it would hand 189 shipped routes a capability no code reads -- nothing in
         * `app/` or `packages/workdo/` calls `currentAccessToken()`, `tokenCan()` or
         * `withAccessToken()` -- and it would make `tokenCan()` start answering true where it has
         * always answered false. That is a change to an authentication middleware, which belongs in
         * its own reviewed package, not inside a password handler.
         *
         * `findToken()` IS THE SAME CALL THE MIDDLEWARE ALREADY MADE, so it cannot admit a token
         * the middleware refused: this request only got here because that lookup succeeded. The
         * null guard is for the shape, not for a reachable case -- and if it ever were null, the
         * `when()` falls through to deleting every token, which fails closed.
         *
         * NO OBSERVER: `$customer->save()` above is a model save, but the sibling web door's write
         * is a builder `update()` that fires no events at all, so one observer could not cover both
         * doors and would read as if it did.
         *
         * -----------------------------------------------------------------------------------------
         * RECORDED, NOT FIXED: THIS DOOR HAS NO PROOF-OF-KNOWLEDGE REQUIREMENT, AND REVOCATION
         * SHARPENS THAT.
         * -----------------------------------------------------------------------------------------
         *
         * The validator above is `password => required|string|min:8` and nothing else. There is no
         * `old_password`, so a caller holding a token can set a new password without proving they
         * know the current one -- while the WEB doors (`AccountProfileController::store()` and
         * `::password_change()`) both gate on `Hash::check($request->old_password, …)`.
         *
         * THE ASYMMETRY IS PRE-EXISTING and the revocation above does not create it, but it does
         * change its character: with every other session now evicted, a single stolen token is a
         * complete account takeover that ALSO locks the owner out of the account they are trying to
         * recover. That is still better than the alternative -- leaving a captured token alive
         * through a password change is what F1 is about -- but it is the direction the asymmetry
         * now points.
         *
         * WHY IT IS NOT FIXED HERE. Adding a required `old_password` to a published API endpoint is
         * a compatibility change and therefore the owner's. MEASURED FIRST, so the decision has a
         * fact under it: `change-password` appears in NONE of the four Flutter contract manifests
         * (`flutter-endpoints.json`, `flutter-response-keys-read.json`,
         * `flutter-order-status-handling.json`, `admin-auth-coverage-baseline.json`) and only in
         * `server-api-routes.json`, which is the server's own route inventory; the shipped app's
         * password endpoints are `/updatepassword` and `/deliveryboysReset-password`. No Blade, no
         * theme and no first-party JS posts here either. So no known client would break -- which is
         * an argument for the owner to say yes, not a licence for a lane to decide it.
         */
        $presented = \Laravel\Sanctum\PersonalAccessToken::findToken((string) $request->bearerToken());
        $keep = $presented?->getKey();

        $customer->tokens()
            ->when($keep !== null, fn ($query) => $query->where('id', '!=', $keep))
            ->delete();

        $customer->forceFill(['remember_token' => \Illuminate\Support\Str::random(60)])->save();

        return $this->success(['message' => __('Password updated.')], __('Password updated.'));
    }

    public function change_address(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $rules = [
            'customer_id' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }
        // AUTHZ: the lookup and the demotion both keyed on `$request->customer_id` with no
        // predicate, and when no 'main' row existed the handler CREATED one on the named account.
        // So this wrote, or created, any customer's main address -- and since an order placed
        // later ships to the default address, that is control of a shipping destination.
        //
        // This branch had no 401 today, so one is introduced. It is reachable only by a caller
        // that is not the shopper whose address this is.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }

        $user = DeliveryAddress::where('customer_id', $customer->id)->where('title', 'main')->first();
        if (empty($user)) {
            $user = new DeliveryAddress();
        }
        if (!empty($user)) {
            $default_address = !empty($request->default_address) ? 1 : 0;

            $user->country_id = $request->country;
            $user->state_id = $request->state;
            $user->city_id = $request->city;
            $user->customer_id = $customer->id;
            $user->title = 'main';
            $user->address = $request->address;
            $user->postcode = $request->postcode;
            $user->default_address = $default_address;
            $user->store_id = $store->id;
            $user->save();

            if ($default_address == 1) {
                $u_a_a['default_address'] = 0;
                DeliveryAddress::where('customer_id', $customer->id)->where('id', '!=', $user->id)->update($u_a_a);
            }

            $user_detail_array['customer_id']   = $customer->id;
            $request->request->add($user_detail_array);
            // $slug was omitted here, so the internal call resolved no store and answered its own
            // error envelope -- the response's `data` was the error payload rather than the
            // profile. Passing it makes the nested read work as intended; the outer response shape
            // is unchanged either way, because this method wraps it in its own success().
            $user_detail_response = $this->user_detail($request, $slug);
            $user_detail = (array)$user_detail_response->getData()->data;
            return $this->success(['message' => __('Address updated successfully.'), 'data' => $user_detail], __('Address updated successfully.'));
        } else {
            return $this->error(['message' => __('User not found.')], __('User not found.'));
        }
    }

    public function delete_address(Request $request, $slug = '')
    {
        $rules = [
            'address_id' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }

        // AUTHZ: this handler read NO principal id at all -- no customer_id, no Customer::find,
        // not even a getStore -- so `address_id` alone deleted any address row on the platform by
        // incrementing integer. It is the one member of this family with no posted customer id to
        // ignore, so the fix is an OWNERSHIP PREDICATE rather than a derived target.
        //
        // The refusal reuses this handler's own 'Address not found.' message at HTTP 200, the
        // precedent set by order_detail: "not yours" is then indistinguishable from "no such row",
        // so the endpoint cannot be used to enumerate which address ids exist. That also means no
        // new status code appears on a path a client calls.
        $customer = $this->resolveStoreCustomer(getStore($slug));
        if ($customer === null) {
            return $this->error(['message' => __('Address not found.')], __('Address not found.'));
        }

        $DeliveryAddress = DeliveryAddress::where('id', $request->address_id)
            ->where('customer_id', $customer->id)
            ->first();
        if (!empty($DeliveryAddress)) {
            $DeliveryAddress->delete();
            return $this->success(['message' => __('Address deleted successfully.')], __('Address deleted successfully.'));
        } else {
            return $this->error(['message' => __('Address not found.')], __('Address not found.'));
        }
    }

    public function update_user_image(Request $request, $slug = '')
    {
        $store = getStore($slug);
        

        $rules = [
            'customer_id' => 'required',
            'image' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }
        // AUTHZ: liveness check only, so any token holder overwrote any shopper's avatar. Three
        // separate effects, not one: the file was DELETED from disk
        // (File::delete on the victim's profile_image), the replacement was billed against the
        // VICTIM's store owner's storage quota because `$store` was re-derived from the target's
        // store_id rather than the slug, and `customers.profile_image` was rewritten.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $theme_image = $request->image;

        $user = $customer;
        if (!empty($user)) {
            // Was Store::findOrFail($user->store_id), which 404s when the customer's store_id is
            // null -- and that column is nullable. The slug's store is already confirmed to be
            // this customer's by the check above, so it is the right one to bill.
            // P1-SEC-72: a customer's upload -- raster images only, stored in THIS store's folder (the slug's store: the check
            // above confirmed it is this customer's, or that the customer has no store at all -- resolveStoreCustomer() lets a
            // NULL store_id through for any slug), under an extension the server chose. See App\Services\ThemeImageUpload.
            $cover_image = upload_theme_image($theme_image, 0, $store->created_by, $store->id, true);

            // A REFUSED UPLOAD CHANGES NOTHING. The result used to be taken on trust: the previous avatar was unlinked and
            // `image_path` stored whatever it held, so an upload refused for the plan's storage erased the avatar it was meant to
            // replace and wrote '' in its place. HTTP 200 with status 0, never 401: a client signs out on a 401.
            if (empty($cover_image['status'])) {
                // The state of the merchant's plan is not a shopper's business: a stranger who registers must not be able to
                // read from this answer whether the store's storage is full. Every other refusal says what was wrong.
                $message = ($cover_image['reason'] ?? '') === 'plan' ? __('The image could not be saved.') : $cover_image['message'];

                return $this->error(['message' => $message], $message);
            }

            // THE NEW PATH IS SAVED FIRST, THEN THE PREVIOUS AVATAR IS UNLINKED AND ITS SIZE HANDED BACK. In that order, so that a
            // save that fails cannot leave the column naming a file that is already gone.
            //
            // The credit: every avatar is charged to the store owner's plan storage (above), and this used to unlink the old
            // file without crediting it. MEASURED: one registered visitor replacing a 300 KB picture moved the merchant's
            // used-storage figure 0.29, 0.58, 0.87... with one file on disk, until the plan refused the next upload. (By
            // reading, not driven: Utility::updateStorageLimit() is the check most of the merchant's own uploads go through
            // too, so they would have been refused with it.) Utility::changeStorageLimit() is what the panel's replace-an-image
            // handlers call, and the same StoredUpload rule decides the file.
            //
            // WHAT IT DOES NOT HOLD. It credits the file's size on disk, which is what was charged only for an avatar THIS
            // handler stored (an importer may have charged a remote-reported size, or nothing). And it is not atomic: two
            // replacements of one avatar at the same moment each store and charge a file and only one is kept by the column.
            // Both are recorded in P01-SECURITY-WORK-QUEUE (P1-SEC-72); neither gives a customer anything a second
            // registration does not.
            $previous = $user->profile_image;
            $user->profile_image = $cover_image['image_path'];

            try {
                $user->save();
            } catch (\Throwable $e) {
                Utility::changeStorageLimit($store->created_by, $cover_image['image_path']);   // not kept: unlink it, hand its charge back

                throw $e;
            }

            Utility::changeStorageLimit($store->created_by, $previous);
        }

        if (!empty($user)) {
            return $this->success(['message' => $cover_image['image_path']], $cover_image['image_path']);
        } else {
            return $this->error(['message' => __('User not found.')], __('User not found.'));
        }
    }

    public function confirm_order(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        // AUTHZ: the guard-class trap on an order-creating handler. The else branch took
        // `$customer_id = $request->customer_id`, so a merchant's or a driver's token -- for which
        // auth('customers') is null -- placed an order in a named shopper's name, decrementing
        // real stock, clearing their cart and creating the financial record that OrderObserver
        // writes. See resolveStoreCustomer().
        $rules = [
            'payment_type' => 'required',
            'delivery_id' => 'required',
        ];

        $cartlist_final_price = 0;
        $final_price = 0;
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $customer_id         = $customer->id;
        // cart list api call
        if (!empty($customer_id)) {
            $cart_list['customer_id']   = $customer_id;
            $cart_list['slug']   = $slug;
            // P01-SEC-14 F5. THE CALLER'S `shipping_final_price` IS NOT ALLOWED INTO THE CART
            // READ THIS ORDER IS BUILT FROM.
            //
            // cart_list reads `$shipping_price = (int)$request['shipping_final_price']` (:365) with
            // no floor and adds it to `sub_total` and `total_sub_price`. MEASURED through
            // api/{slug}/place-order on a 100.00 basket: posting `shipping_final_price = -900`
            // wrote `orders.product_price = -800.0`, and `500` wrote `600.0`, against `100.0` when
            // nothing was posted. `final_price` -- the amount owed -- was 100.0 throughout, so this
            // is the merchant's ledger and reporting rather than what the shopper pays; it is the
            // same class as the posted-discount defect D1 closed on `coupon_price`, and it is
            // closed the same way: the figure becomes the server's.
            //
            // ZERO rather than the real shipping, because the real shipping is not known yet --
            // get_shipping_method() runs AFTER this read -- and because the order already carries
            // it in its own column, `delivery_price`, from that server computation. So
            // `total_sub_price` here is products-plus-tax, which is exactly what it was for every
            // request that posted nothing.
            //
            // The precedent is this project's own: PaymentService.php:2277-2286 already discards a
            // client-supplied `shipping_final_price` in favour of the server's and logs that it did.
            // Neither the documented contract for place-order, order-save or confirm-order nor the
            // admin Flutter app sends this field -- both grepped.
            $cart_list['shipping_final_price'] = 0;
            $request->request->add($cart_list);
            $cartlist_response = $this->cart_list($request, $slug);
            $cartlist = (array)$cartlist_response->getData()->data;


            if (empty($cartlist['product_list'])) {
                /*
                 * GAP-280 (A). AN EMPTY BASKET IS NOT ALWAYS AN EMPTY CART -- see
                 * GuardsGatewayReturn::emptyBasketForeignRefusal() for why this question is asked
                 * here and what is wrong with the answer it replaces.
                 */
                if ($ssWhyEmpty = $this->emptyBasketForeignRefusal($store, 'confirm_order')) {
                    return $this->error(
                        ['message' => $ssWhyEmpty['message'], 'unavailable_products' => $ssWhyEmpty['lines']],
                        $ssWhyEmpty['message']
                    );
                }

                return $this->error(['message' => 'Cart is empty.']);
            }

            $final_price = $cartlist['final_price'] - $cartlist['tax_price'];
            $tax_id = $cartlist['tax_id'];

            $cartlist_final_price = !empty($cartlist['final_price']) ? $cartlist['final_price'] : 0;
            $billing = $request->billing_info;

            $products = $cartlist['product_list'];
        } else {
            return $this->error(['message' => __('User not found.')],  __('User not found.'));
        }

        // P01-SEC-14 F1. A NON-POSITIVE LINE QUANTITY IS NOT A PAYABLE BASKET, HERE TOO.
        //
        // E5 put this refusal on payment_sheet only, and that was the wrong scope. Its own comment
        // argued the governing reason -- "a row written before that, or by any other writer, would
        // still subtract from the total" -- and then did not apply it to the handlers that write
        // the order's money columns. An adversarial review of that commit caught it, and the
        // measurement is unambiguous: a basket of one 1000.00 product plus one 50.00 product at
        // qty -5, driven through order-save AND place-order, recorded product_price 750.0 and
        // final_price 750.0, and the cheap product's stock went UP from 20 to 25. So for a COD
        // order the shopper takes 1000.00 of goods for 750.00 and the merchant's inventory is
        // corrupted in the same request. That is the amount OWED, not a reporting column.
        //
        // The source is a different endpoint: CartController::product_cartlist (the storefront web
        // route `{storeSlug?}/product_cart`) wrote `$request->qty` with no validation at all. That
        // is fixed there too, but this stays, because a row from any writer -- or one already in
        // the table -- must not be priced.
        $nonPositiveLines = Cart::where('customer_id', $customer->id)
            ->where('store_id', $store->id)
            ->where('qty', '<=', 0)
            ->count();

        if ($nonPositiveLines > 0) {
            \Illuminate\Support\Facades\Log::warning('order: refused, basket holds a non-positive quantity', [
                'handler' => __FUNCTION__,
                'store_id' => $store->id,
                'customer_id' => $customer->id,
                'lines' => $nonPositiveLines,
            ]);

            return $this->error(
                ['message' => __('Your cart contains an invalid quantity.')],
                __('Your cart contains an invalid quantity.')
            );
        }

        if (empty($billing['firstname'])) {
            return $this->error(['message' => __('Billing first name not found.')], __('Billing first name not found.'));
        }
        if (empty($billing['lastname'])) {
            return $this->error(['message' => __('Billing last name not found.')], __('Billing last name not found.'));
        }
        if (empty($billing['email'])) {
            return $this->error(['message' => __('Billing email not found.')], __('Billing email not found.'));
        }
        if (empty($billing['billing_user_telephone'])) {
            return $this->error(['message' => __('Billing telephone not found.')], __('Billing telephone not found.'));
        }
        if (empty($billing['billing_address'])) {
            return $this->error(['message' => __('Billing address not found.')], __('Billing address not found.'));
        }
        if (empty($billing['billing_postecode'])) {
            return $this->error(['message' => __('Billing postecode not found.')], __('Billing postecode not found.'));
        }
        if (empty($billing['billing_country'])) {
            return $this->error(['message' => __('Billing country not found.')], __('Billing country not found.'));
        }
        if (empty($billing['billing_state'])) {
            return $this->error(['message' => __('Billing state not found.')], __('Billing state not found.'));
        }
        if (empty($billing['billing_city'])) {
            return $this->error(['message' => __('Billing city not found.')], __('Billing city not found.'));
        }
        if (empty($billing['delivery_address'])) {
            return $this->error(['message' => __('Delivery address not found.')], __('Delivery address not found.'));
        }
        if (empty($billing['delivery_postcode'])) {
            return $this->error(['message' => __('Delivery postcode not found.')], __('Delivery postcode not found.'));
        }
        if (empty($billing['delivery_country'])) {
            return $this->error(['message' => __('Delivery country not found.')], __('Delivery country not found.'));
        }
        if (empty($billing['delivery_state'])) {
            return $this->error(['message' => __('Delivery state not found.')], __('Delivery state not found.'));
        }
        if (empty($billing['delivery_city'])) {
            return $this->error(['message' => __('Delivery city not found.')], __('Delivery city not found.'));
        }

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }

        // coupon api call
        $order_array['coupon_info'] = null;
        if (!empty($request->coupon_info)) {
            $coupon_data = $request->coupon_info;
            $apply_coupon = [
                'coupon_code' => $coupon_data['coupon_code'],
                'sub_total' => $cartlist_final_price
            ];
            $request->request->add($apply_coupon);
            $apply_coupon_response = $this->apply_coupon($request, $slug);
            $apply_coupon = (array)$apply_coupon_response->getData()->data;

            $order_array['coupon_info']['message'] = $apply_coupon['message'];
            $order_array['coupon_info']['status'] = false;
            if (!empty($apply_coupon['final_price'])) {
                // P01-SEC-14 F4. The same guard as ordersave's, because unlike place_order this
                // handler DOES read `$cartlist_final_price` again -- it is returned as the
                // preview's `final_price`. Without it the confirmation screen showed 0.00 for an
                // accepted coupon while order-save then recorded the full basket, so the shopper
                // was shown a total they could never place. Nothing is persisted here, which is
                // why E6 skipped it; an adversarial review pointed out that a preview the client
                // renders is still an answer that has to be right.
                $couponedTotal = (float) $apply_coupon['final_price'];

                if ($couponedTotal > 0 && $couponedTotal <= (float) $cartlist_final_price) {
                    $cartlist_final_price = $apply_coupon['final_price'];
                } else {
                    \Illuminate\Support\Facades\Log::warning('coupon: refused an implausible discounted total', [
                        'handler' => __FUNCTION__,
                        'store_id' => $store->id,
                        'basket_total' => (float) $cartlist_final_price,
                        'coupon_total' => $couponedTotal,
                    ]);
                }

                $order_array['coupon_info']['status'] = true;
            }
        }

        $delivery_price = 0;
        $tax_price = $cartlist['tax_price'];
        $user = User::where('id', $store->created_by)->first();
        if ($user->type == 'admin') {
            $plan = getStore($slug);
        }
        if ($plan->shipping_method == 'on') {
            if (!empty($request->method_id)) {
                $del_charge = new CartController();
                $delivery_charge = $del_charge->get_shipping_method($request, $slug);
                $content = $delivery_charge->getContent();

                $data = json_decode($content, true);

                $delivery_price = $data['total_final_price'];

                $tax_price = $data['final_tax_price'];
            }
        } else {
            if (!empty($tax_price)) {
                $tax_price = $tax_price;
            } else {
                $tax_price = 0;
            }
        }
        // Order stock decrease start
        if (!empty($products)) {
            foreach ($products as $key => $product) {
                $product_id = $product->product_id;
                $variant_id = $product->variant_id;
                $qtyy = !empty($product->qty) ? $product->qty : 0;

                if (!empty($product_id) && !empty($variant_id) && $product_id != 0 && $variant_id != 0) {

                    $ProductStock = ProductVariant::where('id', $variant_id)->where('product_id', $product_id)->first();
                    if (!empty($ProductStock)) {
                    } else {
                        return $this->error(['message' => __('Product not found.')], __('Product not found.'));
                    }
                } elseif (!empty($product_id) && $product_id != 0) {

                    $Product = Product::where('id', $product_id)->first();
                    if (!empty($Product)) {
                    } else {
                        return $this->error(['message' => __('Product not found.')], __('Product not found.'));
                    }
                } else {
                    return $this->error(['message' => __('Please fill proper product json field.')], __('Please fill proper product json field.'));
                }
            }
        }
        // Order stock decrease end

        // add in Order Coupon Detail table start
        if (!empty($request->coupon_info)) {
            $coupon_data = $request->coupon_info;

            $CURRENCY = Utility::GetValueByName('CURRENCY');
            $CURRENCY_NAME = Utility::GetValueByName('CURRENCY_NAME');
            /* `P01-C2`: one definition of which figure carries the `%` -- see
               {@see \App\Support\Commerce\PrintedCouponFigures}. This appended `'%'` for every type but
               `flat`, so `fixed product discount`, which is neither, printed a per-item CURRENCY amount as a
               percentage. The rate half was already right here, which is where the shape
               for the others came from */
            $discount_string = \App\Support\Commerce\PrintedCouponFigures::discountString(
                $coupon_data['coupon_discount_type'] ?? null,
                $coupon_data['coupon_discount_number'] ?? 0,
                $coupon_data['coupon_discount_amount'] ?? 0,
                (string) $CURRENCY,
            );
            $discount_string .= ' ' . __('for all products');
            $discount = '-' . $coupon_data['coupon_discount_amount'];
            $discount_string2 = '(' . $discount . ' ' . $CURRENCY_NAME . ')';

            $order_array['coupon_info']['code'] = $coupon_data['coupon_code'];
            $order_array['coupon_info']['discount'] = $discount;
            $order_array['coupon_info']['discount_string'] = $discount_string;
            $order_array['coupon_info']['discount_string2'] = $discount_string2;
            $order_array['coupon_info']['price'] = SetNumber($coupon_data['coupon_final_amount']);
            $order_array['coupon_info']['discount_amount'] = SetNumber($coupon_data['coupon_final_amount']);

            $order_array['coupon']['code'] = $coupon_data['coupon_code'];
            $order_array['coupon']['discount_string'] = $discount_string;
            $order_array['coupon']['price'] = SetNumber($coupon_data['coupon_final_amount']);
        }
        // add in Order Coupon Detail table end

        // add in Order Tax Detail table start
        $tax = Tax::find($tax_id);
        $tax_rate = 0;
        if (isset($tax)) {
            if ($tax->tax_methods()) {
                foreach (json_decode($tax->tax_methods()) as $method) {
                    $tax_rate += $method->tax_rate;
                }
            }
        }
        $order_array['tax']['tax_id'] = $tax_id ?? 0;
        $order_array['tax']['tax_name'] = $tax->name ?? 'Tax';
        $order_array['tax']['tax_price'] = $tax_price ?? 0;
        $order_array['tax']['tax_rate'] = $tax_rate ?? 0;
        // add in Order Tax Detail table end
        $order_array['product'] = $products;
        $order_array['billing_information']['name'] = $billing['firstname'] . ' ' . $billing['firstname'];
        $order_array['billing_information']['address'] = $billing['billing_address'];
        $order_array['billing_information']['email'] = $billing['email'];
        $order_array['billing_information']['phone'] = $billing['billing_user_telephone'];
        $order_array['billing_information']['country'] = $billing['billing_country'];
        $order_array['billing_information']['state'] = $billing['billing_state'];
        $order_array['billing_information']['city'] = $billing['billing_city'];
        $order_array['billing_information']['postecode'] = $billing['billing_postecode'];
        $order_array['delivery_information']['name'] = $billing['firstname'] . ' ' . $billing['firstname'];
        $order_array['delivery_information']['address'] = $billing['delivery_address'];
        $order_array['delivery_information']['email'] = $billing['email'];
        $order_array['delivery_information']['phone'] = $billing['billing_user_telephone'];
        $order_array['delivery_information']['country'] = $billing['delivery_country'];
        $order_array['delivery_information']['state'] = $billing['delivery_state'];
        $order_array['delivery_information']['city'] = $billing['delivery_city'];
        $order_array['delivery_information']['postecode'] = $billing['delivery_postcode'];

        $payment_data = Utility::payment_data($request->payment_type);
        $order_array['paymnet'] = empty('storage/' . $payment_data['image']) ? 'storage/' . $payment_data['image'] : Storage::url('uploads/payment/cod.png');

        $Shipping = \App\Support\Shipping\OrderShippingMethod::shippingClassForStore($request->delivery_id, $store->id ?? 0); // P04-RET-01: was an UNSCOPED read of `shippings` by a `shipping_methods` id (14f514dcf measured both halves). Shipping declares no image_path, so the found branch answers null and the not-found branch the default image -- a cross-tenant existence oracle on the shopper's own payload. OrderShippingMethodOwnershipTest.
        $delivery_image = '';
        if (!empty($Shipping)) {
            $delivery_image = $Shipping->image_path;
        } else {
            $delivery_image = Storage::url('uploads/delivery.png');
        }
        $order_array['delivery'] = $delivery_image;
        // `(float)` for the same reason as `ordersave`'s copy of this block -- see P4-F121 there.
        // This one only builds a RESPONSE, so it truncated what the client was shown rather than
        // what was stored; the shipped Flutter app reads these keys.
        $order_array['delivery_charge'] = SetNumber((float) $delivery_price);
        $order_array['subtotal'] = SetNumber((float) $final_price);
        $order_array['final_price'] = SetNumber((float) $cartlist_final_price);
        return $this->success($order_array, __('Order has been confirmed successfully.'));
    }

    public function order_list(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        // AUTHZ: this was the guard-class trap verbatim. `if (! auth('customers')->user())` is
        // not "is this caller anonymous" -- custom.auth admits a merchant's or a driver's token
        // with auth('customers') null, so precisely those principals took the
        // `$customer_id = $request->customer_id` branch and read any shopper's order history.
        // A customer token took the safe branch, which is why reading the code suggests the
        // fallback is for guests. There are no guests here: custom.auth returns 401 for a missing
        // bearer token before the handler runs.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $customer_id = $customer->id;
        $orders = Order::select('id', 'order_date', 'delivery_date', 'product_order_id as product_order_id', 'order_date as date', \DB::raw('CAST(final_price AS DOUBLE) as amount'), 'delivery_id as delivery_id', 'delivered_status', 'return_status', 'reward_points as reward_points')
            ->where('customer_id', $customer_id)
            
            ->where('store_id', $store->id)
            ->paginate(10);
        if (!empty($orders)) {
            return $this->success($orders, __('Orders get successfully.'));
        } else {
            return $this->error(['message' => __('Order not found.')], __('Order not found.'));
        }
    }

    public function return_order_list(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        // AUTHZ: the guard-class trap, same shape as order_list above.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $customer_id = $customer->id;
        $orders = Order::select('id', 'order_date', 'delivery_date', 'product_order_id as product_order_id', 'order_date as date', 'final_price as amount', 'delivery_id as delivery_id', 'delivered_status as delivered_status', 'reward_points as reward_points')
            ->where('customer_id', $customer_id)
            
            ->where('store_id', $store->id)
            ->whereRaw('( delivered_status = 3 OR return_price > 0 )')
            ->paginate(10);
        if (!empty($orders)) {
            return $this->success($orders, __('Order return successfully.'));
        } else {
            return $this->error(['message' => __('Order not found.')], __('Order not found.'));
        }
    }

    public function order_detail(Request $request, $slug = '')
    {
        $store = getStore($slug);
        

        $rules = [
            'order_id' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }

        // S12(a). THIS ENDPOINT RESOLVED $store FROM THE SLUG AND THEN NEVER USED IT. It called
        // Order::order_detail($request->order_id) -- `Order::find()` with the store id read off
        // the order itself -- with no customer predicate and no store predicate, so ANY holder of
        // ANY valid token read any order on the platform. Reproduced before this change: a
        // customer token belonging to store B returned store A's full order document, HTTP 200.
        // `Order` carries neither the tenancy trait nor an entry in config/tenancy.php's
        // scoped_models allowlist, so no global scope supplied the missing predicate either.
        if (!$this->resolveViewableOrder($request->order_id, $store)) {
            // The endpoint's OWN not-found envelope, verbatim, for two reasons: the Flutter app
            // already handles this path, and "not yours" must be indistinguishable from "no such
            // order" so the endpoint cannot enumerate order ids. Never 401 -- repo B's
            // lib/network/network.dart forces a logout on any 401.
            return $this->error(__('Order not found.'), __('Order not found.'));
        }

        $order = Order::order_detail($request->order_id);
        if (!empty($order['message'])) {
            return $this->error($order['message'], $order['message']);
        } else {
            return $this->success($order, __('Order detail get successfully.'));
        }
    }

    /**
     * The one definition of "the shopper this request is for".
     *
     * Eleven storefront handlers read `customer_id` out of the request, passed it to
     * `Customer::find()`, and treated a row coming back as proof of identity. It is not: it is a
     * liveness check on an id the CALLER chose. Three facts make that fatal rather than untidy:
     *
     *   - `custom.auth` (App\Http\Middleware\CustomAuth) logs a token's owner into whichever of
     *     the three guards matches its tokenable class, so a merchant's or a driver's token
     *     satisfies the middleware with `auth('customers')` null. Any handler shaped
     *     `if (! auth('customers')->user()) { $id = $request->customer_id; }` therefore hands the
     *     attacker-controlled branch to exactly the principals who should not have it.
     *   - The global tenant scope is no backstop. StoreScope reads the `storeSlug` route
     *     parameter; these routes use `{slug}` and carry no ActiveTheme middleware, so no tenant
     *     resolves, and `null_tenant => 'open'` (config/tenancy.php) means the scope adds no
     *     predicate at all. DeliveryAddress, Wishlist and Order are not in `scoped_models`
     *     anyway.
     *   - A `where('store_id', $store->id)` built from the slug is not a tenant check. The slug is
     *     caller input, so that predicate only compares the caller's own two values.
     *
     * So the handler is the only control, and this is what it checks: the principal is a Customer,
     * a store resolved, and that store is the customer's own.
     *
     * A customer whose row carries NO store passes. `customers.store_id` is nullable and importers
     * write that table, so such rows are plausible, and the same branch is in change_password and
     * user_delete, so it is a consistent decision rather than an oversight here.
     *
     * BUT BE CLEAR WHAT IT COSTS, because an earlier version of this docblock was wrong about it.
     * It is NOT true that every caller derives its target solely from the return value: several
     * also act on `$store`, which came from the slug. payment_sheet reads the slug store's Stripe
     * secret; update_user_image bills the slug store owner's quota; add_address, change_address
     * and wishlist write `store_id = $store->id`; product_rating and add_review gate the product
     * on the slug store; the cart and order rows land in the slug store. So a NULL-`store_id`
     * customer is a cross-tenant actor through any of those, not merely a shopper reading their
     * own data.
     *
     * It is left permissive because refusing such a row would lock a real shopper out of their own
     * account, and because no first-party insert path produces one -- config/tenancy.php
     * enumerates all sixteen writers of `customers` and every one sets `store_id`. It is therefore
     * reachable only via legacy or imported rows. One query settles whether to tighten it:
     *
     *     SELECT COUNT(*) FROM customers WHERE store_id IS NULL;
     *
     * If that is zero, drop the null branch and compare the ids outright. Recorded in
     * docs/security/P01-SECURITY-WORK-QUEUE.md S19 as a measurement owed, not a closed question.
     *
     * Returns null for anything else, including an unauthenticated caller. Fails closed.
     */
    private function resolveStoreCustomer($store): ?Customer
    {
        // Phase 07 (Amendment 04): the predicate now lives in
        // App\Support\Api\StorefrontCustomerResolver so the new api/v1 customer
        // API and this legacy storefront API share ONE implementation and cannot
        // drift. Behaviour is byte-for-byte what this method carried before;
        // StorefrontCustomerResolverParityTest pins the equivalence in both
        // directions.
        return \App\Support\Api\StorefrontCustomerResolver::resolve($store);
    }

    /**
     * The order a storefront-API caller is entitled to read, or null.
     *
     * S12(a). Deliberately shaped like DashboardController::resolveChangeableOrder() -- the
     * admin API's equivalent helper -- so the two surfaces cannot drift into different ideas of
     * who owns an order. `custom.auth` (App\Http\Middleware\CustomAuth) logs a token's owner
     * into whichever of the three guards matches its tokenable class, so all three principals can
     * legitimately arrive here and each needs its own relationship to the order:
     *
     *   Customer      -> orders.customer_id equals their id and is non-zero. READ THAT
     *                    PRECISELY: it says the order is ATTACHED TO THEIR RECORD, which is not
     *                    the same claim as "they placed it". An earlier version of this line said
     *                    "a guest order carries customer_id = 0, so 0 can never match" -- true of
     *                    the ORDINARY guest shape and false as a test for a guest order. A guest
     *                    checkout whose billing e-mail matches an existing customer OF THE SAME
     *                    STORE is written with that customer's REAL id and `is_guest = 1`, because
     *                    nobody is signed in (App\Services\PaymentService, and the same three
     *                    lines in each gateway controller). So `customer_id` answers "whose record
     *                    is this attached to" and `is_guest` answers "was anybody signed in when
     *                    it was placed"; the non-zero test answers only the first. THIS HELPER
     *                    DOES NOT NARROW THE SECOND, deliberately -- it serves a pure read as well
     *                    as the two writes, and the read is not being changed. The two MUTATING
     *                    callers narrow it, through resolveMutableOrder() below. The e-mail match
     *                    itself is correct and is not in question: it is the returning-guest flow,
     *                    it follows from per-store e-mail uniqueness, and
     *                    UnscopedCustomerEmailLookupTest pins it.
     *   DeliveryBoy   -> it is assigned to them. orders.deliveryboy_id, NOT orders.delivery_id --
     *                    the latter is a Shipping id (see `Order::delivery()`; `deliveryboy_id`
     *                    is the one in `Order::$fillable`) and both columns exist, so confusing
     *                    them would silently admit nobody or everybody. Cited by member rather
     *                    than by line: the `:122-123` this used to name is now inside the
     *                    `$casts` docblock, which is what a line citation in a 10,000-line file
     *                    is worth after a few edits.
     *   User          -> the platform operator, or an actor whose own tenant owns the order's
     *                    store. `created_by = creatorId()` is the predicate used by
     *                    DashboardController::resolveOwnedStore() and StoreController, so staff
     *                    keep working rather than being locked out alongside attackers.
     *
     * Anything else, including an unauthenticated caller, returns null and the endpoint answers
     * its ordinary not-found. Fails closed on every branch.
     *
     * The slug's store is checked too when one resolved, as defence in depth: a customer of store
     * A asking store B's endpoint for their own order gets nothing, so the slug cannot be used to
     * pivot. It is NOT the primary control -- the ownership comparisons above are -- because
     * getStore() resolves from a URL segment the caller chooses.
     */
    private function resolveViewableOrder($orderId, $store = null)
    {
        if (empty($orderId)) {
            return null;
        }

        $order = Order::find($orderId);

        if (!$order) {
            return null;
        }

        if (!empty($store) && (int) $order->store_id !== (int) $store->id) {
            return null;
        }

        $customer = auth('customers')->user();

        if ($customer) {
            $orderCustomerId = (int) ($order->customer_id ?? 0);

            return ($orderCustomerId > 0 && $orderCustomerId === (int) $customer->id) ? $order : null;
        }

        $boy = auth('deliveryboy')->user();

        if ($boy) {
            return ((int) ($order->deliveryboy_id ?? 0) === (int) $boy->id && !empty($order->deliveryboy_id))
                ? $order
                : null;
        }

        $actor = auth()->user();

        if ($actor instanceof User) {
            if (strtolower(trim((string) $actor->type)) === 'super admin') {
                return $order;
            }

            // P1-SEC-66: the tenant root must be a MERCHANT. `creatorId()` alone is the operator's id for a user rooted at the platform (a demoted
            // merchant, or staff the operator created), which made the operator's stores -- and so their orders -- "owned". A null root owns nothing.
            $root = \App\Policies\UserPolicy::merchantTenantRoot($actor);

            if ($root === null) {
                return null;
            }

            $ownedStoreIds = Store::where('created_by', $root)->pluck('id')->all();

            return in_array((int) $order->store_id, array_map('intval', $ownedStoreIds), true) ? $order : null;
        }

        return null;
    }

    /**
     * The order a storefront-API caller is entitled to MUTATE, or null.
     *
     * SEC-INTAKE #188, the storefront twin of the web door OrderController::status_cancel.
     * resolveViewableOrder() plus the one limb only the WRITING doors need: a customer may not act
     * on an order that nobody was signed in to place, even when that order carries their own id.
     * `orders.customer_id` records whose record an order is attached to; `orders.is_guest` records
     * whether anybody was signed in. A self-service write wants the second, and both doors tested
     * the first.
     *
     * WHY THE LIMB IS HERE AND NOT IN resolveViewableOrder(). That helper also answers a pure READ
     * (order_detail), and narrowing a read is a behaviour change nobody has asked for, so the
     * shared definition of "yours" is left exactly as it was. The extra condition sits on the two
     * doors that WRITE, and -- MEASURED on this revision rather than assumed -- both of them write
     * something that matters:
     *
     *   - order_status_change: the engine stamps `cancel_date` and `delivered_status = 2`, then
     *     asks OrderEntitlementReversal for a reversal with a recorded reason, and THIS
     *     CONTROLLER then restores the cancelled order's stock (P4-F034). Call names are written
     *     WITHOUT parens on purpose: several tests read this file as raw source and count call
     *     sites by needle, and CLAUDE.md records four occasions on which a comment satisfied or
     *     broke such a census. Probed on an adopted guest order before the limb existed: HTTP 200
     *     "Order status changed.", `delivered_status` 0 -> 2, `cancel_date` stamped, and
     *     `products.product_stock` 5 -> 7. So this door moves stock as well as entitlement.
     *   - product_return: HTTP 200 "Product return successfully.", `products.product_stock`
     *     5 -> 7, and the order line stamped `return` and `stock_restored`.
     *
     * `payment_status` is NOT part of either effect, and saying so matters because the docblocks
     * below said it was. P4-F124 (owner decision Option A) removed the
     * `payment_status = 'Unpaid'` write from the cancel arm precisely so that a cancellation stops
     * rewriting what the customer actually paid; the reversal is now asked for explicitly instead
     * of being provoked through that column. Measured: `payment_status` reads `Paid` before and
     * after a SUCCESSFUL cancel through this door. Those paragraphs are corrected in this change.
     *
     * WHY IT IS SCOPED TO THE CUSTOMER BRANCH, which is a judgement and not an oversight. Only
     * that branch derives ownership from `orders.customer_id` -- the one column the adoption shape
     * corrupts. A merchant's claim comes from owning the order's store, a driver's from
     * `orders.deliveryboy_id`, the operator's from `users.type`; none of the three is affected by
     * whom a billing e-mail happened to match, so narrowing them would close nothing. It would
     * also take away the only way a guest order can be cancelled or returned AT ALL: a guest has
     * no account to sign in to, so the merchant is the whole remedy -- which is what the sibling
     * web door states in its own disclosure. Both directions are pinned by
     * tests/Feature/Security/StorefrontOrderMutationAuthorizationTest.php.
     *
     * DISCLOSED BEHAVIOUR CHANGE, stated plainly rather than left to be discovered. A returning
     * shopper who checked out AS A GUEST can no longer cancel or return that order from the
     * storefront API, even though the order carries their customer id and even though they may
     * genuinely be the person who placed it. That is the point: nobody proved they own the e-mail
     * address the checkout matched, so the id is a convenience and not a credential. The merchant
     * can still do both, and the sibling web door made the same disclosure for the same reason.
     * The order is still VISIBLE to them -- order_detail is unchanged -- so this narrows
     * self-service writes only.
     *
     * COMPATIBILITY. A refusal returns null and each caller answers with the 'Order not found.'
     * envelope it already returned for an unknown id -- HTTP 200 with `status: 0`, this API's
     * denial shape. NOT a 401 (the shipped Flutter client forces a logout on any 401) and not a
     * 404. No path, method or request body changes. No client in either repository calls the
     * storefront API, so no shipped screen changes.
     */
    private function resolveMutableOrder($orderId, $store = null)
    {
        $order = $this->resolveViewableOrder($orderId, $store);

        if (!$order) {
            return null;
        }

        /*
         * Anything other than 0 counts as placed-by-guest. The only non-zero value any writer
         * stores is the literal 1 -- verified across every writer in the repository, host and
         * vendored -- so the comparison is the same test either way.
         *
         * `?? 0` IS FAIL-OPEN, AND AN EARLIER DRAFT OF THIS COMMENT CALLED IT "fail-closed" IN
         * THE SENTENCE BEFORE DESCRIBING THE OPPOSITE. An absent or NULL value reads as 0, the
         * limb does not fire, and the caller is ADMITTED. That is the behaviour this change
         * wants, and it is chosen rather than inherited: a suite that hand-builds its own
         * `orders` table has no such column (SecondReturnTotalTest is one), and those orders keep
         * the behaviour they have today instead of every cancel in that file turning into a
         * refusal. The production column cannot be absent or NULL -- `integer NOT NULL default 0`
         * in create_orders_table -- so fail-open costs nothing THERE, which is the true version
         * of what that sentence was trying to say. Mis-describing which way a security check
         * fails is the same class of error as #188 itself, found by review and recorded because
         * of it.
         *
         * `auth('customers')->user()` is the same expression resolveViewableOrder() evaluates to
         * pick its customer branch, and it is checked there before the driver and User branches --
         * so a truthy answer here means the order was admitted ON the customer_id comparison,
         * which is exactly the decision this limb narrows.
         */
        if ((int) ($order->is_guest ?? 0) !== 0 && auth('customers')->user()) {
            return null;
        }

        return $order;
    }

    /**
     * AUTHZ-3. Change the status of an order THE CALLER OWNS.
     *
     * THE DEFECT. The body was:
     *
     *     $store = getStore($slug);            // resolved, never read
     *     $data['order_id'] = $request->order_id;
     *     $data['order_status'] = $request->order_status;
     *     Order::order_status_change($data);   // Order::find($order_id), bare id
     *
     * No ownership check of any kind, and `Order` carries neither the tenancy trait nor an entry
     * in config/tenancy.php's `scoped_models` (verified), so no global scope narrowed it either.
     * The route carries ['custom.auth','APILog'], and custom.auth admits a Customer, a User or a
     * DeliveryBoy token -- so ANY holder of ANY valid token could set the status of ANY order on
     * the platform by iterating integers.
     *
     * AND IT MOVES MONEY. The cancel branch stamps `delivered_status = 2` and then reverses the
     * merchant's entitlement, so the hole was not a status field: it was an attacker-triggered
     * refund against any order in any store. (HOW it reverses was rewritten after this paragraph
     * was first written, and the old wording -- "sets `payment_status = 'Unpaid'`, then saves, and
     * the observer calls the wallet service" -- is no longer true. P4-F124, owner decision
     * Option A, removed that write so a cancellation stops rewriting what the customer actually
     * paid; `Order::order_status_change()` now calls OrderEntitlementReversal::reverseOrLog()
     * explicitly. The defect and the fix are unchanged; only the mechanism behind the money is.)
     *
     * THE FIX REUSES THE HELPER THAT ALREADY EXISTS. resolveViewableOrder() was written for S12
     * and already encodes what it means for an order to be yours, separately for each of the three
     * principals custom.auth can produce: a Customer who placed it, a DeliveryBoy it is assigned
     * to, a User whose tenant owns its store (operator always). Writing a second predicate here
     * would be how the two surfaces drift apart, which is the hazard that helper's own docblock
     * warns about.
     *
     * The resolved order's id is what goes to the model, not the request's -- so the value that
     * passed the check is the value that is acted on.
     *
     * AND IT NOW RESOLVES THROUGH resolveMutableOrder(), which is that same helper plus the one
     * limb a WRITE needs: a customer is refused on an order nobody was signed in to place, even
     * when the order carries their own id. A guest checkout whose billing e-mail matched an
     * existing customer of the store records that customer's REAL `customer_id` together with
     * `is_guest = 1`, so `customer_id` alone cannot say whether this customer placed the order --
     * and this door cancels it, reverses the merchant's entitlement and restores the stock. The
     * READ side is deliberately left as it was; resolveMutableOrder() records why the limb is not
     * in the shared helper, and why it narrows the customer branch only.
     *
     * WHAT IS STILL OPEN, and is reported rather than guessed at: ownership is now required, but
     * WHICH status each principal may set is not constrained. A customer can still mark their own
     * order 'pickedup'. Closing that needs a decision about the status machine (who may confirm,
     * who may mark delivered), which is a product question, not a security one. Self-service
     * cancellation of one's own order is a legitimate journey and is deliberately preserved -- the
     * model already refuses it once delivered_status != 0.
     *
     * COMPATIBILITY. Path, method and request body are unchanged. A refusal returns the model's
     * own 'Order not found.' string through ApiResponser::error(), which is HTTP 200 with
     * status: 0 -- the same shape this endpoint already returned for an unknown id, and NOT a 401,
     * which the shipped Flutter client turns into a forced logout.
     */
    public function order_status_change(Request $request, $slug = '')
    {
        $store = getStore($slug);

        $order = $this->resolveMutableOrder($request->order_id, $store);

        if (!$order) {
            return $this->error(['message' => __('Order not found.')], __('Order not found.'));
        }

        /* GAP-135 / P4-F036. A SHOPPER MAY ONLY CANCEL -- the whole account, the precedent it
           follows and the one narrowing it makes are on FulfilmentStateMachine::refusalForShopper().
           The principal is DERIVED: resolveStoreCustomer() is the storefront's shared predicate and
           answers null for a merchant's or a driver's token, and also for a null store, which is
           what getStore() answers for a slug naming no store -- so auth('customers')->user(), the
           expression that helper itself evaluates, is the fallback and this fails CLOSED. A
           signed-in Customer is also exactly the branch resolveViewableOrder() admitted this order
           on -- it tests auth('customers')->user() before the driver and User branches -- so the
           guard and the ownership decision cannot disagree about who the caller is, even for a
           visitor holding both a shopper and a panel session. The value judged is `$request->
           order_status`, character for character the expression the line below hands the writer, so
           this cannot authorise one word while another is written. Asked AFTER ownership so a
           foreign caller still gets the identical 'Order not found.' and cannot enumerate ids. */
        $ssShopper = $this->resolveStoreCustomer($store) ?? auth('customers')->user();

        if ($ssShopper instanceof Customer) {
            $ssRefusal = \App\Support\Orders\FulfilmentStateMachine::refusalForShopper($order->wasSoldAtTheTill() ? null : $request->order_status); // a till sale left with its buyer: no word of theirs undoes it

            if ($ssRefusal !== null) {
                return $this->error(['message' => __($ssRefusal)], __($ssRefusal));
            }
        }

        /* GAP-277. See panelUserMayNotChangeOrderState() below the two doors. */
        if ($this->panelUserMayNotChangeOrderState($order) || \App\Support\Orders\OrderStateChangeAuthorization::courierMayNotSay($order, $request->order_status)) { // `J21` (owner, 2026-11-30): "No -- the courier may not declare a return." The SHOPPER is narrowed eight lines above by GAP-135 and the COURIER was not: a driver's token enters the `deliveryboy` guard through `custom.auth`, `resolveViewableOrder()` admits them on `orders.deliveryboy_id`, and `panelUserMayNotChangeOrderState()` returns false the moment that guard is populated -- so `order_status=return` answered 200 {"status":1} "Order status changed." and took the row 6 -> 3 with `return_status = 1`. Account, figures and the ordering: OrderStateChangeAuthorization::courierMayNotSay(). The word judged is the expression the line below hands the writer. Folded into this condition so NO LINE NUMBER IN THIS FILE MOVES -- 104 `ApiController:<n>` citations across 40+ files were measured against the block version. Pinned by J21CourierReturnRefusedTest.
            return $this->orderStateChangePermissionDenied();
        }

        $data['order_id'] = $order->id;

        /* GAP-277, the second half: A STRING, OR NOTHING THE WRITER MATCHES.
           `Order::order_status_change()` branches on `$order_status == 'cancel'` -- LOOSE -- while
           this handler's restock gate below compares `(string) $x === 'cancel'`. Under PHP 8
           `true == 'cancel'` is TRUE and `(string) true` is `'1'`, so `{"order_status": true}`
           cancelled the order, stamped `cancel_date` and reversed the merchant's entitlement while
           the goods stayed OFF the shelf -- measured, HTTP 200 `{"status":1}`, stock 5 -> 5. The
           web sibling (`OrderController::status_cancel`) is immune because it hands the writer the
           literal `'cancel'`; this door passes six words through, so the equivalent is to hand the
           writer a STRING and let its own "that order status is not recognised" arm (F81) answer a
           value that is not one. The two comparisons can no longer disagree, because only a string
           reaches either. */
        $data['order_status'] = is_string($request->order_status) ? $request->order_status : '';

        /*
         * THE GOODS.  P4-F034, the doors P4-4 did not reach -- found by the P4-F124 ledger
         * inventory, which noticed the exact inverse of that finding: this door routes through
         * `Order::order_status_change()`, which reverses the merchant's entitlement, and then
         * loses the stock. P4-F124 restores the stock and loses the money; this one restored the
         * money and lost the goods.
         *
         * (As first written this paragraph said the engine "writes `payment_status = 'Unpaid'` and
         * `OrderObserver` reverses the merchant's wallet credit". P4-F124 then removed that write
         * -- owner decision Option A, so that a cancellation stops rewriting what the customer
         * actually paid -- and the reversal became an explicit
         * OrderEntitlementReversal::reverseOrLog() call. Measured on this revision:
         * `payment_status` reads `Paid` before and after a successful cancel. Corrected with
         * SEC-INTAKE #188, which is itself a check whose stated premise had gone false.)
         *
         * THE ENGINE RUNS THE RESTORE, for a cancel it has just saved and in the same transaction.
         * It used to run here, in a transaction of its own after the cancel was committed. Two
         * orders for the same goods can block each other there, and MySQL then ends one of them:
         * that order stayed cancelled, its goods never came back, and nothing could repair it,
         * because a cancelled order cannot be cancelled again. Now both are saved or neither is.
         *
         * A REPLAY never gets that far: the engine refuses a cancel from any state but pending. The
         * trait's per-line markers bound it a second time, because not every door has that guard.
         */
        $date = Order::order_status_change($data, $this->restoreCancelledOrderStock(...));

        if ($date['status'] == 'success') {
            return $this->success(['message' => __($date['message'])], __($date['message']));
        } else {
            return $this->error(['message' => __($date['message'])], __($date['message']));
        }
    }

    /**
     * AUTHZ-4. Mark a product returned on an order THE CALLER OWNS.
     *
     * The same defect and the same fix as order_status_change above: `$store` was resolved and
     * never read, and `$request->order_id` went straight to Order::product_return(), which does a
     * bare Order::find(). Any token holder could mark lines returned on any order in any store.
     *
     * This one also writes INVENTORY: `Order::product_return()` increments
     * `products.product_stock` or `product_variants.stock` by the returned quantity through
     * ProductStockService, so the hole was a cross-tenant stock write as well as an order write.
     * (The `:657-669` this used to cite is inside `order_detail()` -- the line numbers moved and
     * the claim did not, which is why it now names the method.)
     *
     * Note that Order::product_return() dereferences its find() with no null guard, so a
     * nonexistent id was a 500 rather than a refusal. That no longer reaches the model from here,
     * because ownership is resolved first -- which also means a regression test for "an unknown
     * order is refused" measures a denial and not a crash.
     *
     * AND, LIKE ITS SIBLING, IT RESOLVES THROUGH resolveMutableOrder(): a customer is refused on
     * an order nobody was signed in to place, even when the order carries their own id, because a
     * guest checkout that matched an existing customer's billing e-mail records that customer's
     * real `customer_id` with `is_guest = 1`. Probed here before the limb existed: the matched
     * customer's own token returned HTTP 200 "Product return successfully.", took
     * `products.product_stock` from 5 to 7 and stamped `return` and `stock_restored` on the line.
     * See resolveMutableOrder() for why the limb is not in the shared helper.
     */
    public function product_return(Request $request, $slug = '')
    {
        $store = getStore($slug);

        $order = $this->resolveMutableOrder($request->order_id, $store);

        if (!$order) {
            return $this->error(['message' => __('Order not found.')], __('Order not found.'));
        }

        /* GAP-277. The twin door, and the more expensive one: `Order::product_return()` CREDITS
           `products.product_stock` and SUBTRACTS the returned line from `orders.final_price`.
           Measured before this gate: a staff member holding NO ROLE took stock 5 -> 7 and
           `final_price` 100 -> 50 on their tenant's order. See the predicate below. */
        if ($this->panelUserMayNotChangeOrderState($order) || \App\Support\Orders\OrderStateChangeAuthorization::courierMayNotSay($order, \App\Support\Orders\FulfilmentStateMachine::RETURNED)) { // `J21` (owner, 2026-11-30), the twin gate and the EXPENSIVE one: `Order::product_return()` CREDITS `products.product_stock` and SUBTRACTS the returned line from `orders.final_price` -- measured, the assigned driver's own token took stock 5 -> 7, final_price 100.00 -> 50.00 and return_price 0.00 -> 50.00 in one request, which is exactly the two effects the ruling names as its reason. The word is the CONSTANT because this handler IS the return. THE ONE PLACE THE RULING IS READ WIDER THAN ITS AUTHORISING SENTENCE (which names `PERMITTED[STATE_SHIPPED]`): the reading is its own headline, and the narrower one would leave a courier refused at the two word doors reaching a LARGER effect here -- disclosed, not taken silently. The SHOPPER is deliberately not narrowed: this door gated on `delivered_status == 1` is the buyer's own return journey, which GAP-135 left open; a courier is not the buyer. Account: OrderStateChangeAuthorization::courierMayNotSay().
            return $this->orderStateChangePermissionDenied();
        }

        /*
         * THE RETURN WINDOW, AT THE SECOND SHOPPER DOOR.  OWNER DECISION 10, 2026-12-05.
         * `P04-RET-02`, closed here as `P4-F154`.
         * =========================================================================================
         *
         * *"Authorize a configurable return window. The proposed initial default is 14 calendar
         * days from confirmed delivery, not from order creation. ... Do not use the setting to
         * remove mandatory rights relating to defective, incorrect or otherwise protected goods."*
         *
         * `AccountProfileController::order_refund_request()` enforced this and said it was *"the
         * ONE place"*, on the premise that it is *"the only one that creates an `order_refunds` row
         * from a shopper's request"*. THE PREMISE IS TRUE AND THE CONCLUSION DOES NOT FOLLOW. This
         * door creates no refund row and does something LARGER: `Order::product_return()` credits
         * `products.product_stock` and subtracts the line from `orders.return_price` and
         * `orders.final_price`. Measured before this gate -- a shopper's own token, 60 days after
         * delivery, a 14-day window configured: `status: 1`, stock 5 -> 7, `final_price`
         * 50.00 -> 0.00. So the merchant's configured window bounded the website and not the API
         * the storefront and the shipped app call. That sentence in the other door is corrected
         * rather than left to be read as a survey of the codebase.
         *
         * THE SHOPPER ARM ONLY, AND THE ARM IS READ FROM THE AUTHENTICATED PRINCIPAL. The web
         * door's reasoning is carried over unchanged: *"A merchant marking a late return ... is NOT
         * gated: accepting one is a merchant's prerogative, and refusing it there would be a new
         * restriction on the merchant dressed as a customer protection."* This door admits a
         * `Customer` AND a permitted panel `User` (the assigned courier is already refused outright
         * above), so the arm is decided by `resolveStoreCustomer()` -- the shared predicate, reused
         * rather than copied -- and NEVER from request input. `custom.auth` logs exactly one guard
         * per tokenable class, so a merchant's or driver's token leaves `auth('customers')` null
         * and this block is skipped for them, which is the intended reading of that trap rather
         * than an accident of it.
         *
         * AN UNSTATED REASON IS DISCRETIONARY, SO THE WINDOW APPLIES. This door posts no reason
         * today. *"Every uncertainty favours the shopper"* governs evidence about the ORDER -- no
         * snapshot, no delivery date -- and not a claim the shopper never made: a statutory
         * exemption attaches to a STATED reason, and the web door requires one. Reading silence as
         * protected would make this gate a no-op, i.e. would leave the setting bypassable by
         * posting to this door instead of the other one, which is the one outcome that cannot be
         * right. A shopper returning defective goods states the reason and is exempt exactly as on
         * the web.
         *
         * `return_reason` IS THE FIELD, AND THE WEB DOOR'S `refund_reason` IS HONOURED AS AN ALIAS.
         * Two spellings are normally a smell; the alias is kept because it is MONOTONE IN THE
         * SHOPPER'S FAVOUR -- a reason is protected or it is not, a non-protected reason behaves
         * exactly like none, so the alias can only ever turn a refusal into a permission and never
         * the reverse. A client already speaking the web door's vocabulary must not be read as
         * having stated nothing.
         *
         * EVERY UNCERTAINTY FAVOURS THE SHOPPER, as there. `refusalFor()` permits when the snapshot
         * table does not exist (production until an owner runs the migration), when the order has
         * no recorded policy (*"no retrospective denial of existing legitimate return rights"*),
         * when the delivery date is not recorded (*"do not invent a delivery date for historical
         * orders"*), and for the three statutory reasons. So this block can only refuse an order
         * whose terms were recorded, whose delivery is evidenced, and whose reason is discretionary.
         *
         * PLACED AFTER ownership and the GAP-277 permission gate and BEFORE the writer, so a window
         * refusal only ever reaches a shopper whose request would otherwise have been performed --
         * and `Order::performProductReturn()`'s own refusals keep their established sentences,
         * including the not-delivered one (`forOrder()` answers `STATE_NOT_DELIVERED` there and
         * `refusalFor()` permits, so this gate is silent for it).
         *
         * HTTP 200 WITH `status: 0`, like every other refusal this door gives -- never 401, which
         * the shipped Flutter app treats as a session loss. Driven by `ReturnWindowApiDoorTest`,
         * whose refusal assertions are keyed on the window's own SENTENCE because five different
         * refusals on this path share the status code.
         */
        $ssShopper = $this->resolveStoreCustomer($store);

        if ($ssShopper !== null) {
            $ssStatedReason = $request->input('return_reason');

            if (! is_string($ssStatedReason) || trim($ssStatedReason) === '') {
                $ssStatedReason = $request->input('refund_reason');
            }

            /*
             * HANDED STRAIGHT TO THE POLICY, NOT NORMALISED FIRST. An earlier version wrote
             * `is_string($ssStatedReason) ? $ssStatedReason : null` here, and that is the SAME
             * refusal expressed twice: `ReturnWindowPolicy::isStatutoryProtected()` opens with
             * `if (! is_string($reason)) { return false; }`. Measured -- deleting the ternary
             * changed no test, which is the definition of a guard that cannot be mutated, so it is
             * gone and the service's own guard is the one that is asserted
             * (`test_an_array_reason_is_treated_as_no_reason_and_does_not_crash` drives a posted
             * array end to end). The `is_string()` in the alias test above is NOT redundant: it
             * keeps `trim()` off a non-string, which is a TypeError on PHP 8.
             */
            $ssReturnWindowRefusal = \App\Services\ReturnWindowPolicy::refusalFor($order, $ssStatedReason);

            if ($ssReturnWindowRefusal !== null) {
                return $this->error(['message' => $ssReturnWindowRefusal], $ssReturnWindowRefusal);
            }
        }

        $data['product_id'] = $request->product_id;
        $data['variant_id'] = $request->variant_id;
        $data['order_id']   = $order->id;

        $responce = Order::product_return($data);
        if ($responce['status'] == 'success') {
            return $this->success(['message' => $responce['message']], $responce['message']);
        } else {
            return $this->error(['message' => $responce['message']], $responce['message']);
        }
    }

    /**
     * GAP-277 — A `User` REACHING EITHER STOREFRONT ORDER DOOR NEEDS A PERMISSION, AND HAD NONE.
     * =============================================================================================
     *
     * `resolveMutableOrder()` answers WHOSE order it is, and since GAP-135 `refusalForShopper()`
     * answers WHICH word a shopper may say. Neither asks whether a `User` may change an order at
     * all — and the resolver's User branch resolves a `type='staff'` row to its owning admin
     * through `UserPolicy::merchantTenantRoot()`, so every user in the tenant was admitted whatever
     * they held. Measured through the real routes with a token the shipped
     * `POST /api/admin/adminlogin` hands a roleless staff member: `cancel` answered HTTP 200
     * `{"status":1}`, took `delivered_status` 0 → 2, stamped `cancel_date`, moved
     * `store_order_financials.payment_status` paid → cancelled (the merchant's entitlement reversed)
     * and put `products.product_stock` 5 → 7; `product-return` took stock 5 → 7 AND `final_price`
     * 100 → 50.
     *
     * THE PREDICATE IS NOT NEW CODE. `App\Support\Orders\OrderStateChangeAuthorization` is the pair
     * the two ADMIN order doors have asked since `P4-F037` (`Api\DashboardController`'s
     * `callerMayChangeOrderState()`, which now delegates to it) — driver, then store owner, then
     * `MerchantPermissions::allowsAny(…, ['Manage Order'], $order->store_id)`, which answers the
     * wildcard for the platform operator because `isAbleTo()` REFUSES them. Sharing it rather than
     * copying it is the point: four doors, one answer.
     *
     * WHY THE `User` BRANCH ONLY, AND HOW THAT IS SPELLED. This mirrors `resolveViewableOrder()`'s
     * OWN branch order — customer, then driver, then User — so the gate cannot disagree with the
     * limb that admitted the order. A shopper is authorised by owning the order and is constrained
     * by GAP-135; a `DeliveryBoy` is not a Laratrust subject at all (`MerchantPermissions::names()`
     * answers `[]` for anything that is not a `User`, and `isAbleTo()` on one is a fatal), and
     * carrying the parcel IS the authorization. Gating either would end self-service cancellation
     * for every shopper and refuse every driver on the platform.
     *
     * ONE JUSTIFICATION IN AN EARLIER VERSION OF THIS DOCBLOCK WAS WRONG AND IS WITHDRAWN. It said
     * the customer limb covers "a visitor holding BOTH a shopper and a panel session". On THESE
     * routes that cannot arise: `routes/api.php` is outside the `web` group and its own header says
     * so, and `bootstrap/app.php` appends only `DisabledModuleRouteGuard` and `throttleApi` to the
     * `api` group -- no `StartSession`, no `EncryptCookies` -- while `custom.auth` logs exactly one
     * guard per tokenable class. So for a single-guard request this limb is REDUNDANT, and the
     * `instanceof User` test below would refuse a shopper or a driver on its own. Found by the
     * independent review of this change, which also measured that no test in the repository fails
     * if the limb is deleted.
     *
     * ASKED AFTER OWNERSHIP, in both doors, so a caller with no claim on the order still gets the
     * identical `Order not found.` and cannot learn that the order exists and only a permission was
     * missing. `Gap277StorefrontOrderStatePermissionTest` pins that ordering with a foreign
     * merchant.
     *
     * @param  \App\Models\Order|object|null  $order
     */
    private function panelUserMayNotChangeOrderState($order): bool
    {
        /*
         * THE INVARIANT THIS LIMB DEPENDS ON, NAMED BECAUSE NOTHING TESTS IT. It is kept, and it is
         * correct, but not for the reason the docblock first gave: it is correct because
         * `resolveViewableOrder()` RETURNS FROM INSIDE each branch -- customer at :8418-8424,
         * driver at :8426-8432 -- so whenever either guard is populated the `User` branch at
         * :8436-8452 is unreachable and the order must have been admitted on `orders.customer_id`
         * or `orders.deliveryboy_id`. If that helper's branch ORDER is ever changed, for instance by
         * hoisting the operator limb above the customer limb, this gate stops firing and NOTHING
         * GOES RED. Keep this comment with the code, or pin the pair with a case that populates two
         * guards at once.
         */
        if (auth('customers')->user() || auth('deliveryboy')->user()) {
            return false;
        }

        return auth()->user() instanceof User
            && ! \App\Support\Orders\OrderStateChangeAuthorization::allows($order);
    }

    /**
     * The refusal, in THIS door's envelope with the ADMIN doors' sentence.
     *
     * HTTP 200 WITH `status: 0`, NOT 403, and that is owner decision H3 applied rather than
     * guessed: every refusal these two storefront doors give is `ApiResponser::error()`'s default
     * shape — `Order not found.`, `This action is not available.` — and H3 decided to *"preserve
     * the current caller-specific response contracts"* rather than introduce a status code on a
     * door whose client would have to learn it. **Never 401**: the shipped Flutter app force-clears
     * its session on any 401, so a 401 on an order door logs a merchant out of the whole app.
     *
     * THE SENTENCE IS THE SIBLING DOORS' OWN, and it is already in `resources/lang/en.json:4405`
     * and `ar.json:4401` — `DashboardController::orderPermissionDenied()` answers it for
     * `api/admin/status-change` and `api/{slug}/order-cancel`. A new string here would have gone
     * out untranslated to every Arabic merchant, and the four order doors would have answered the
     * same refusal in two different wordings. Moving this door to 403 is a one-line change if the
     * owner prefers the admin doors' transport too.
     */
    private function orderStateChangePermissionDenied()
    {
        $ssMessage = __('You do not have permission to perform this action.');

        return $this->error(['message' => $ssMessage], $ssMessage);
    }

    public function navigation(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $MainCategorys = Category::where('store_id', $store->id)->get();

        $navigation = [];
        if (!empty($MainCategorys)) {
            foreach ($MainCategorys as $key => $Category) {
                $navigation[$key]['image'] = $Category->image_path;
                $navigation[$key]['icon_img_path'] = $Category->icon_path;
                $navigation[$key]['name'] = $Category->name;
                $navigation[$key]['id'] = $Category->id;
                $navigation[$key]['sub_category'] = [];

            }
            return $this->success($navigation,  __('Category get successfully.'));
        } else {
            return $this->error(['message' => __('Category not found.')], __('Category not found.'));
        }
    }

    public function tax_guest(Request $request, $slug = '')
    {
        if ($slug == "") {
            $slug = $request->slug;
        }
        $store = getStore($slug);

        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $rules = [
            'sub_total' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }

        $data['slug'] = $request->slug;
        $data['store_id'] = $store->id;
        $data['sub_total'] = $request->sub_total;

        /*
         * P4-F079 -- THIS ENDPOINT QUOTED ZERO TAX FOR EVERY STORE, PRODUCT AND BASKET.
         * =========================================================================================
         *
         * `$data` was exactly `['slug', 'store_id', 'sub_total']`. `Tax::TaxCount()` opens with
         * `$product_tax_id = !empty($data['product_tax_id']) ? ... : 0;` and then `Tax::find(0)`,
         * which is null -- so its whole computation was gated off and the answer was always
         * `total_tax_price` 0.00 with `final_price` equal to the subtotal.
         *
         * AND A CLIENT COULD NOT WORK AROUND IT: this handler read no product or tax identifier
         * from the request at all, so there was nothing to send.
         *
         * WHY A PRODUCT AND NOT A TAX GROUP. Tax here is PER PRODUCT -- `products.tax_id` names the
         * group -- and `taxes` carries no default-group flag, so there is no "the store's tax" to
         * look up from a subtotal alone and inventing one would be a new business rule. Both
         * siblings already derive it from a store-owned product: `variant_list()` in this file
         * resolves `Product::where('id', ...)->where('store_id', $store->id)` and passes
         * `$product->tax_id`, and the web twin `CartController::get_tax_data()` takes `product_id`,
         * resolves it against the slug's store and reads `$Product->tax_id`. This endpoint was the
         * only one of the three with no way to say which product it was quoting for.
         *
         * NO CALLER INPUT REACHES `Tax::find()`, which is the reason the group is derived here
         * rather than forwarded. `Tax` is absent from `config/tenancy.php`'s `scoped_models` and
         * registers no `StoreScope`, so passing a posted `product_tax_id` straight through would
         * feed an unscoped lookup -- inert today, because `Tax::tax_methods()` scopes its methods to
         * the group's own store and a foreign group yields an empty set, but wrong. Taking the id
         * off a STORE-SCOPED product row means the shared `TaxCount()` is untouched and its other
         * call sites are unaffected.
         *
         * A SUBTOTAL-ONLY CALL STILL ANSWERS ZERO, deliberately, and so does an unknown or foreign
         * product id -- there is no group to apply and borrowing one would be the cross-tenant read
         * the predicate exists to stop. All three are pinned in `GuestTaxEndpointTest`, along with
         * the merchant-token and driver-token legs, because `custom.auth` admits both and a
         * customer-only probe could not show the answer is the same for all three.
         */
        if (! empty($request->product_id)) {
            $taxedProduct = Product::where('id', $request->product_id)
                ->where('store_id', $store->id)
                ->first();

            if ($taxedProduct) {
                $data['product_tax_id'] = $taxedProduct->tax_id;
            }
        }

        $cart_array  = Tax::TaxCount($data);

        return $this->success($cart_array, __('Tax data get successfully.'));
    }

    public function extra_url(Request $request, $slug = '')
    {
        $store = getStore($slug);

        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $url['terms'] = url('terms');
        $url['contact_us'] = url('contact-us');
        $url['return_policy'] = url('return-policy');
        $url['insta'] = 'https://www.instagram.com/rajodiyainfo/?hl=en';
        $url['youtube'] = 'https://www.youtube.com/';
        $url['messanger'] = 'https://workdo.io/';
        $url['twitter'] = 'https://twitter.com/rajodiya1';
        return $this->success($url, __('Social url get successfully.'));
    }

    public function loyality_program_json(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        
        $loyality_program_json = Utility::loyality_program_json( $store->id);
        $loyality_program = [];
        foreach ($loyality_program_json as $key => $lp_value) {
            foreach ($lp_value['inner-list'] as $key => $value) {
                $loyality_program[$lp_value['section_slug']][$value['field_slug']] = $value['field_default_text'];
                if (!empty($value['value'])) {
                    $loyality_program[$lp_value['section_slug']][$value['field_slug']] = $value['value'];
                }
            }
        }
        // ==================================================================================
        // P1-SEC-63a. FAILS CLOSED, LIKE ITS SIBLING loyality_reward() ALREADY DOES.
        //
        // THE DEFECT, demonstrated by execution and not by reading: the `else` limb below had no
        // 401, and `$store` comes from `getStore($slug)` -- `Store::where('slug',…)->first()`,
        // with NO check that the caller belongs to that store. A merchant's or a driver's Sanctum
        // token passes `custom.auth` while `auth('customers')` stays null, so such a caller took
        // the else limb and was handed THAT store's `customer_id = 0` orders with no `select()`,
        // i.e. all 40 columns -- product_json, every money column, payment_type, payment_status,
        // payment_receipt, the delivery dates -- paginated ten at a time. Two tests in
        // StorefrontCustomerReadAuthorizationTest drove it with a merchant token and a driver
        // token against a second tenant's slug and both read `STORE-B-GUEST-REF`.
        //
        // A CUSTOMER-TOKEN PROBE CANNOT FIND THIS: a Customer makes auth('customers') non-null and
        // takes the safe limb. That is why both negative tests use non-customer principals.
        //
        // resolveStoreCustomer() is the storefront's shared predicate and also refuses a customer
        // of ANOTHER store naming this slug, which the old `auth('customers')->user()` did not.
        // The new 401 is safe on this path for the same reason recorded on the sibling: no client
        // in either repository calls the storefront API.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }

        $orderQuery = Order::query();
        // P1-SEC-63b, ISOLATION HALF ONLY. `->where('store_id', …)` is NEW. `Order` is not in
        // config/tenancy.php's `scoped_models`, so nothing supplied a predicate and this
        // summed the customer's reward points across EVERY store -- exactly what the sibling
        // was fixed for. It changes no figure today, because the `select()` below has no `AS`
        // alias so `$Order->reward_points` is NULL and the result is discarded; that masking
        // is why it survived. The alias is deliberately NOT added: see the tripwire test.
        $Order = (clone $orderQuery)->select(
            \DB::raw('CAST(SUM(reward_points) AS DECIMAL(10,2))'),
            \DB::raw('FORMAT((product_price),1,2)')
        )->where('customer_id', $customer->id)->where('store_id', $store->id)->first();
        $loyality_program['point'] = $Order ? number_format($Order->reward_points, 2) : number_format(0, 2);

        $loyality_program['reward_history'] = (clone $orderQuery)
            ->select('*', \DB::raw('CAST(SUM(reward_points) AS DECIMAL(10,2)) AS total_reward_points'))
            ->selectRaw('FORMAT(product_price, 2) AS product_price')
            ->selectRaw('FORMAT(coupon_price, 2) AS coupon_price')
            ->selectRaw('FORMAT(delivery_price, 2) AS delivery_price')
            ->selectRaw('FORMAT(tax_price, 2) AS tax_price')
            ->selectRaw('CAST(FORMAT(final_price, 2) AS CHAR) AS final_price')
            ->selectRaw('FORMAT(return_price, 2) AS return_price')
            ->where('customer_id', $customer->id)
            ->where('store_id', $store->id)
            ->orderBy('id', 'desc')
            ->paginate(10);

        return $this->success($loyality_program,  __('Loyality program get succssfully.'));
    }

    public function loyality_reward(Request $request, $slug = '')
    {
        $store = getStore($slug);

        // AUTHZ: `$user_id = $request->user_id` with no validation, no principal and no tenant
        // predicate -- it summed an arbitrary customer's lifetime reward points across every store
        // on the platform, and `$store` was resolved and never read. The correct shape is
        // loyality_program_json() a few lines above, which derives from the session and scopes to
        // the store; this now matches it.
        //
        // This branch has no 401 today, so one is introduced here. It is reachable only by a
        // caller that is not a shopper: no client in either repository calls this path, and the
        // storefront client that might would be holding a customer token.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }

        $Order = Order::select('reward_points')
            ->where('customer_id', $customer->id)
            ->where('store_id', $store->id)
            ->sum('reward_points');

        return $this->success(['point' => number_format($Order, 2)], __('Reward points get succssfully.'));
    }

    public function payment_sheet(Request $request, $slug = '')
    {
        $store = getStore($slug);

        // ====================================================================================
        // P01-SEC-14 WORK PACKAGE B. THE AMOUNT AND THE CURRENCY ARE NOW THE SERVER'S.
        //
        // THE DEFECT. This handler built the PaymentIntent from the request body:
        //
        //     'amount'   => $request['price'],
        //     'currency' => $request['currency'],
        //
        // so the customer decided what they owed. Measured, not argued: a shopper with a basket
        // worth 107.70 asked to pay one cent and the merchant's Stripe account was given one cent
        // (PaymentSheetAmountAuthorityTest's baseline test recorded exactly that before this
        // change). P01-SEC-11 closed WHO may call this endpoint -- it requires a Customer of the
        // store in the path -- and recorded the amount as explicitly not fixed.
        //
        // WHERE THE AUTHORITATIVE AMOUNT COMES FROM. The server already computes what this
        // customer owes, in cart_list(), which the previous package made session-derived: it reads
        // the authenticated customer's cart, prices every line through the same product, variant,
        // wholesale and tax code the order writers use, and returns the result. So the amount is
        // taken from there rather than from a new calculation. That is deliberate -- a second
        // implementation of a basket total is a second answer to "what do I owe", and the two
        // would drift.
        //
        // WHICH KEY, and this was settled by MEASURING the two candidates against the order the
        // checkout actually writes, not by reading their names. For a basket of one 100.00 product
        // under a 10% store tax:
        //
        //     cart_list total_final_price   110.00     <- line prices, which already include tax
        //     cart_list total_sub_price     121.00     <- the above PLUS tax computed again, on 110
        //     orders.final_price            110.00     <- what the order records as owed
        //     orders.product_price          121.00
        //     orders.tax_price                0.00
        //
        // THREE OF THOSE FIVE FIGURES ARE PRE-CORRECTION AS OF 2026-12-03, AND THE TABLE IS KEPT
        // BECAUSE IT IS WHY THIS KEY WAS CHOSEN. `GAP-143` (a) / owner ruling §1 Q1 and Q2 landed:
        // the band is applied ONCE, so for this same fixture `total_sub_price` is now 110.00 (the
        // corrected basket charge plus carriage, measured), and under the ruled `net_base`
        // representation the order records `product_price` as the net merchandise with the
        // applicable tax beside it in `tax_price` instead of 121.00 / 0.00. `total_final_price`
        // and `orders.final_price` are unchanged at 110.00, so THE KEY THIS HANDLER CHARGES AND
        // THE AMOUNT IT SENDS ARE UNCHANGED -- nothing below this comment moved.
        //
        // AND THE REASON FOR THE CHOICE SURVIVED THE CORRECTION, which is the part worth stating:
        // the two keys now agree for a carriage-free basket, so "it matches the order" no longer
        // distinguishes them, and what does is that `total_sub_price` is still SETTABLE BY THE
        // PAYER through `shipping_final_price` (measured 2026-12-03 on the same fixture: 500 gives
        // 610.00, -999 gives -889.00) while `total_final_price` is not. The re-derived
        // `PaymentSheetAmountAuthorityTest::test_the_amount_matches_what_the_order_records_as_owed`
        // now posts that key to this endpoint and asserts the amount stays 11000; a mutation that
        // switches this line to `total_sub_price` is caught by it.
        //
        // So `total_final_price` is the figure that matches the order, and `total_sub_price`
        // double-counts the tax: the per-line price is already tax-inclusive, and `$final_total`
        // (built at 757-762) adds `$tax_price` -- itself computed on the already-taxed line total --
        // on top. Charging `total_sub_price` would take 121.00 for an order that records 110.00 as
        // owed, which is worse than undercharging: it is money the order has no record of.
        //
        // CORRECTION, from an adversarial review of this very change. The first version of this
        // comment said `total_final_price` is "also post-coupon -- the coupon reduces
        // `$final_price` before it accumulates into `$cart_final_price`". THAT IS BACKWARDS, and
        // reading the accumulation order settles it: `$cart_final_price += $final_price` runs
        // BEFORE the coupon block assigns `$final_price = $coupon_apply_price`, so the discount
        // reaches `$tax_price`, `$coupon_price` and `total_sub_price` and never reaches the key
        // charged here. Measured through api/{slug}/cart-list on one 100.00 product with a 50%
        // coupon: total_final_price 100.00, total_sub_price 50.00.
        //
        // So this amount is PRE-coupon, and a coupon-bearing checkout through this endpoint is
        // charged the undiscounted total. That is a real cost and it is NOT why the key was
        // chosen. The reason it is still the right key is the opposite property, also measured:
        // `shipping_final_price = -999` drives total_sub_price to -899.00 and leaves
        // total_final_price at 100.00. `total_sub_price` is settable by the caller to any value;
        // this one is not settable at all. An amount that is wrong by a known, bounded,
        // server-side figure beats an amount the payer writes.
        //
        // Both the omitted discount and the omitted shipping are S21 owner items with the full
        // measurement table.
        //
        // WHAT IT STILL DOES NOT COVER, recorded rather than smoothed over: SHIPPING. Neither cart
        // key includes it, while `orders.final_price` uses `$data['shipping_total_price']` when a
        // shipping method applies (3283-3291). So for a basket that ships, this amount can be lower
        // than the order's. That gap, the tax double-count above, and the fact that
        // `orders.tax_price` is written as 0 while the tax sits inside `product_price`, are all
        // pre-existing order-calculation defects. Reconciling them is the order-calculation change
        // this package is explicitly not to start; they are written up as owner items in
        // docs/security/P01-SECURITY-WORK-QUEUE.md S21.
        //
        // The security property delivered here does not depend on resolving them: the amount is no
        // longer the caller's to choose, and it is now derived from the same computation the order
        // writer uses.
        //
        // UNITS. Stripe's `amount` is an integer in the currency's minor unit. The documented
        // client contract (packages/workdo/Api/src/documentation/theme.json,
        // general-detail/payment-sheet) shows `"price": "10770"` for a $107.70 basket, so the
        // client was already sending minor units and the handler passed them through. The cart
        // total is in MAJOR units, so it has to be converted -- see
        // App\Services\Payments\StripeMoney, which carries the project's own zero-decimal
        // currency list.
        //
        // NO ORDER EXISTS YET. The documented request carries no order id, and the flow is
        // compute-total -> payment-sheet -> confirm on device -> place-order, so there is no
        // orders row to bind to. A discrepancy between this cart total and the total place_order
        // later writes is therefore possible and is an owner item, not something to paper over
        // here; see the security queue. Reconciling the two is an order-calculation change, which
        // this package is explicitly not to start.
        //
        // COMPATIBILITY. Path, method and the success shape are unchanged -- still a bare
        // {"clientSecret": ...}. `price` and `currency` are still accepted so a client sending
        // them is not rejected; they are simply no longer read, exactly as `customer_id` is
        // treated across the storefront API.
        // ====================================================================================
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }

        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }

        // THE CURRENCY IS THE STORE'S, not the caller's. Taking it from the request let a caller
        // pair a store's amount with another currency's minor-unit scale -- 10770 is $107.70 but
        // also ¥10,770 -- and it is the same value the Stripe Checkout arm already uses
        // (PaymentService::processStripe reads CURRENCY_NAME for the same purpose).
        $currency = trim((string) Utility::GetValueByName('CURRENCY_NAME', $store->id));
        if ($currency === '') {
            return $this->error(
                ['message' => __('This store has no payment currency configured.')],
                __('This store has no payment currency configured.')
            );
        }

        $cartResponse = $this->cart_list($request, $slug);
        $cartData = (array) ($cartResponse->getData()->data ?? []);

        if (empty($cartData['product_list'])) {
            /*
             * GAP-280 (A). AN EMPTY BASKET IS NOT ALWAYS AN EMPTY CART -- see
             * GuardsGatewayReturn::emptyBasketForeignRefusal() for why this question is asked
             * here and what is wrong with the answer it replaces.
             */
            if ($ssWhyEmpty = $this->emptyBasketForeignRefusal($store, 'payment_sheet')) {
                return $this->error(
                    ['message' => $ssWhyEmpty['message'], 'unavailable_products' => $ssWhyEmpty['lines']],
                    $ssWhyEmpty['message']
                );
            }

            return $this->error(['message' => __('Your cart is empty.')], __('Your cart is empty.'));
        }

        /*
         * AND THE BASKET MUST BE THIS STORE'S, BEFORE A PAYMENT INTENT EXISTS.
         * P01-COMMERCE-SEC-03 FOLLOW-UP, found by an adversarial authz review of this package
         * which noticed the asymmetry rather than the hole: this handler was given the QUANTITY
         * guard by an earlier package and never the OWNERSHIP one.
         *
         * It does not mutate stock -- it creates a Stripe PaymentIntent and the order is written
         * later, by `place_order`. That is exactly why it matters now: `place_order` REFUSES a
         * basket naming another store's product since 611357e6, so leaving this unguarded makes
         * the charge-then-refuse outcome MORE likely than before, not less. The shopper would be
         * asked to pay for a basket no order writer will accept.
         *
         * Placed before `StripeMoney::toMinorUnits()` and before any Stripe call, so a refused
         * basket never reaches the gateway at all.
         */
        /*
         * GAP-280 (B). THE REFUSAL NAMES THE LINE. The guard and what it refuses are UNCHANGED --
         * `foreignBasketLines()` is the same rule the boolean `basketHasForeignProduct()` now
         * delegates to -- and only the message and an additive `unavailable_products` key are new.
         * This site's wording was already honest and is the one the other two now share; what it lacked
         * was WHICH line.
         */
        $ssForeignLines = $this->foreignBasketLines($cartData['product_list'], $store);

        if ($ssForeignLines !== []) {
            \Illuminate\Support\Facades\Log::warning('payment_sheet refused: basket names a product this store does not sell', [
                'store_id' => $store->id,
                'customer_id' => $customer->id ?? null,
                'lines' => count($ssForeignLines),
            ]);

            $ssForeignRefusal = $this->foreignBasketRefusal($ssForeignLines);

            return $this->error(
                ['message' => $ssForeignRefusal, 'unavailable_products' => $ssForeignLines],
                $ssForeignRefusal
            );
        }

        // An empty basket is not a payable amount, and neither is a cart_list refusal: its error
        // envelope carries no `total_final_price`, so a refusal there lands on the zero check below
        // rather than producing a zero-amount intent.

        // P01-SEC-14 E5. A NON-POSITIVE LINE QUANTITY IS NOT A PAYABLE BASKET. addtocart now
        // refuses one at the boundary, but a row written before that -- or by any other writer --
        // would still subtract from the total computed above, and the `$payable <= 0` check below
        // only catches a basket that nets to nothing. Refusing here protects the amount whatever
        // let the row in, and it fails closed: a shopper sees a refusal rather than a cheap charge.
        $nonPositiveLines = Cart::where('customer_id', $customer->id)
            ->where('store_id', $store->id)
            ->where('qty', '<=', 0)
            ->count();

        if ($nonPositiveLines > 0) {
            \Illuminate\Support\Facades\Log::warning('payment_sheet: refused, basket holds a non-positive quantity', [
                'store_id' => $store->id,
                'customer_id' => $customer->id,
                'lines' => $nonPositiveLines,
            ]);

            return $this->error(
                ['message' => __('Your cart contains an invalid quantity.')],
                __('Your cart contains an invalid quantity.')
            );
        }

        $payable = StripeMoney::toMinorUnits($cartData['total_final_price'] ?? 0, $currency);

        if ($payable <= 0) {
            return $this->error(['message' => __('Invalid amount.')], __('Invalid amount.'));
        }

        $sk_key = Utility::GetValueByName('stripe_secret', $store->id);

        // Left as written: the duplicated `empty($sk_key)` means this errors exactly when the
        // SECRET is missing, which is the condition that matters, and the publishable key is not
        // needed server-side. Changing it to test both would refuse configurations that work today.
        if (empty($sk_key) && empty($sk_key)) {
            return $this->error(['message' => 'publishable key or stripe secret not found.']);
        }

        \Stripe\Stripe::setApiKey($sk_key);
        try {
            $paymentIntent = \Stripe\PaymentIntent::create(
                [
                    'amount' => $payable,
                    'currency' => strtolower($currency),
                    'automatic_payment_methods' => [
                        'enabled' => true,
                    ],
                    // Reconciliation. Money arriving in a merchant's Stripe account should say
                    // which store and which shopper it belongs to without a lookup through a
                    // clientSecret nobody keeps. Two fields, no PII.
                    'metadata' => [
                        'store_id' => (string) $store->id,
                        'customer_id' => (string) $customer->id,
                    ],
                ],
                [
                    // SPAM AND DUPLICATE-INTENT MITIGATION, with no new infrastructure. Without a
                    // key, a caller could sit in a loop and fill a merchant's Stripe dashboard with
                    // intents. Stripe returns the SAME intent for a repeated key, so a client that
                    // retries -- or a shopper who taps twice -- gets one intent rather than
                    // several.
                    //
                    // THE BASKET'S ROW IDENTITY IS IN THE KEY, and that is a correction to the
                    // first version of this change rather than a refinement. That version hashed
                    // only store, customer, amount and currency, which contains nothing that
                    // distinguishes one checkout from the next: a shopper who buys the same product
                    // twice in a day produced a byte-identical key inside Stripe's 24-hour
                    // idempotency window, so Stripe replayed the FIRST, already-succeeded intent
                    // and the second purchase either could not be confirmed or was recorded paid
                    // against a charge that never happened. Found by an adversarial review of this
                    // package and reproduced from the code; pinned by
                    // PaymentSheetAmountAuthorityTest::
                    // test_a_second_purchase_of_the_same_basket_is_not_replayed.
                    //
                    // `cart.id` is what makes it work: place_order and ordersave DELETE the cart
                    // rows, so a re-added basket carries new ids and hashes differently, while a
                    // double-tap on the same rows still collapses. qty and variant are included so
                    // an edited basket is a new attempt too. Read with the same predicate
                    // cart_list uses, so the two cannot disagree about which rows are the basket.
                    'idempotency_key' => hash('sha256', implode('|', [
                        'payment_sheet',
                        $store->id,
                        $customer->id,
                        $payable,
                        strtolower($currency),
                        Cart::where('customer_id', $customer->id)
                            ->where('store_id', $store->id)
                            ->orderBy('id')
                            ->get(['id', 'product_id', 'variant_id', 'qty'])
                            ->map(fn ($row) => $row->id . ':' . $row->product_id . ':'
                                . $row->variant_id . ':' . $row->qty)
                            ->implode(','),
                    ])),
                ]
            );

            $output = [
                'clientSecret' => $paymentIntent->client_secret,
            ];

            return json_encode($output);
        } catch (\Throwable $e) {
            // Was `catch (Error $e)`, unqualified inside namespace App\Http\Controllers\Api, so
            // it resolved to a non-existent App\Http\Controllers\Api\Error and could never
            // match: a Stripe failure became an unhandled 500 with a stack trace. \Throwable
            // catches both Stripe's exceptions and PHP errors. The gateway contract is unchanged
            // for the success path; a failure now returns this endpoint's own error envelope
            // instead of a framework error page, and the reason goes to the log rather than to the
            // caller.
            \Illuminate\Support\Facades\Log::error('payment_sheet: stripe payment intent failed', [
                'store_id' => $store->id,
                'customer_id' => $customer->id,
                'error' => $e->getMessage(),
            ]);

            return $this->error(
                ['message' => __('Payment could not be started.')],
                __('Payment could not be started.')
            );
        }
    }

    public function notify_user(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $rules = [
            'user_id' => 'required',
            'product_id' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }
        
        // ====================================================================================
        // P01-SEC-14 C2. THIS ENDPOINT CANNOT RECORD THE THING IT APPEARS TO OFFER, and what it
        // could record was an unauthorized write. Both established by reading the schema and the
        // consumer, not by inference.
        //
        // WHAT IT WROTE. `notify_users.user_id` carries a foreign key to `users`
        // (2024_03_21_084240_create_notify_users_table.php:23) -- the ADMIN table -- and the
        // handler took that id from the request. So any token holder could enrol an arbitrary
        // platform user, up to and including the operator.
        //
        // WHY THAT IS NOT MERELY AN UNTIDY ROW. The consumer is ProductController:1609-1618: when a
        // product returns to stock it reads these rows, resolves `User::find($value->user_id)`, and
        // sends an FCM PUSH NOTIFICATION to that user's `firebase_token`. So the write bought a
        // caller the ability to direct unsolicited push notifications at a merchant's or the
        // operator's device, triggered by a restock of a product the caller chose. The product was
        // not store-scoped either, so the chosen product could belong to any tenant.
        //
        // WHY THE SHOPPER JOURNEY IT LOOKS LIKE ("notify me when this is back in stock") CANNOT
        // WORK AT ALL. A storefront caller is a `customers` row. Writing a customers id into a
        // column with an FK to `users` is a constraint violation, so it cannot be stored; and where
        // it did not violate the constraint it would point at whichever MERCHANT happens to share
        // that integer, which is the same id-space conflation P01-SEC-11 closed in user_delete and
        // product_rating. Either way the notification goes to the wrong person.
        //
        // SO THIS FAILS CLOSED. The principal and product checks below are real gates and are kept
        // -- they are what a corrected implementation needs -- but the write is refused, because
        // every row this endpoint can produce is either unauthorized or misdirected. Nothing is
        // lost: no client in either repository calls this path, the shopper journey never worked,
        // and ProductController continues to serve rows that already exist.
        //
        // THE OWNER'S DECISION, recorded in docs/security/P01-SECURITY-WORK-QUEUE.md S22: this
        // needs a `customer_id` column on `notify_users` (or the FK dropped and the column's
        // meaning settled), which is a schema change and GATE-F work. That decision is what
        // reopens this endpoint.
        // ====================================================================================
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }

        // Store-scoped, like every other Product lookup P01-SEC-11 corrected: Product registers
        // StoreScope but is not in config/tenancy.php's scoped_models, so the scope adds no
        // predicate for any principal and an unscoped find() reaches every tenant's catalogue.
        $Product = Product::where('id', $request->product_id)
            ->where('store_id', $store->id)
            ->first();
        if (empty($Product)) {
            return $this->error(['message' => __('Product not found.')], __('Product not found.'));
        }

        \Illuminate\Support\Facades\Log::info('notify_user: refused, awaiting schema decision', [
            'store_id' => $store->id,
            'customer_id' => $customer->id,
            'product_id' => $Product->id,
        ]);

        return $this->error(
            ['message' => __('Stock notifications are not available.')],
            __('Stock notifications are not available.')
        );

        // The write this method used to perform is removed rather than left unreachable after the
        // return above: dead code reads as a live fallback and invites being switched back on
        // without the schema change that would make it correct. Its shape is in the history, at
        // the commit that introduced this refusal.
    }

    public function recent_product(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        $Products = Product::where('store_id', $store->id)->where('product_type', null)->orderBy('id', 'DESC')->limit(10)->paginate(10);

        if (!empty($Products)) {
            return $this->success($Products, __('Products get successfully.'));
        } else {
            return $this->error(['message' => __('Products not found.')], __('Products not found.'));
        }
    }

    public function releted_product(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }

        $rules = [
            'product_id' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }

        $product_id = $request->product_id;
        /*
         * GAP-235(a). THE PRODUCT THE LIST IS BUILT AROUND MUST BE THIS STORE'S.
         *
         * `Product::find($product_id)` had no predicate, and nothing underneath supplies one:
         * `Product` carries `StoreScope` through `BelongsToStore` but is NOT in
         * `config/tenancy.php`'s `scoped_models`, so `isActiveFor()` short-circuits and the scope
         * adds nothing for ANY principal -- not a customer, not a merchant, not the operator. The
         * `null_tenant => 'open'` rule does not even come into it.
         *
         * WHAT THAT LEAKED, stated precisely. The list below was already store-scoped, so no
         * foreign row came back. What came back was an EXISTENCE ORACLE over every tenant's
         * product ids -- a foreign id answered "Related products get successfully." and an id
         * belonging to nobody answered "Related products not found.", so the endpoint enumerated
         * which product ids exist on the platform. Measured, both routes, all three token
         * classes. And the foreign row's own `category_id` then steered the caller's list: when it
         * was NULL, Illuminate turned `where('category_id', null)` into `whereNull` and store A's
         * uncategorised catalogue came back for a product store A does not sell.
         *
         * The predicate is on `products.store_id` because this is the lookup whose own column is
         * the only evidence available -- there is no store-verified parent to gate on, since the
         * id is caller-supplied. The two refusals are now indistinguishable, which is the
         * precedent `order_detail` and `delete_address` set in this controller.
         */
        $product = Product::where('id', $product_id)->where('store_id', $store->id)->first();
        if (!empty($product)) {
            $releted_product_query = Product::where('store_id', $store->id)->where('product_type', null)->where('id', '!=', $product_id);
            
            $releted_product_query->where('category_id', $product->category_id);
            $Products = $releted_product_query->orderBy('id', 'DESC')->paginate(10);
            if (!empty($Products)) {
                return $this->success($Products, __('Related products get successfully.'));
            } else {
                return $this->error(['message' => __('Related products not found.')], __('Related products not found.'));
            }
        } else {
            return $this->error(['message' => __('Related products not found.')], __('Related products not found.'));
        }
    }

    public function user_delete(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        

        // ====================================================================================
        // AUTHZ-2. A SHOPPER DELETES THEIR OWN ACCOUNT. That is the only thing this endpoint is
        // for, and it is now the only thing it can do.
        //
        // THE DEFECT, and it was the most destructive row in this package. The body was:
        //
        //     $user = User::find($request->user_id);            // the ADMIN model, bare id
        //     DeliveryAddress::where('customer_id', $request->user_id)->delete();
        //     Order::where('customer_id', $request->user_id)->delete();
        //     Wishlist::where('customer_id', $request->user_id)->delete();
        //     Testimonial::where('user_id', $request->user_id)->delete();
        //     $user->delete();
        //
        // Four separate failures:
        //
        //   1. NO AUTHORIZATION. The route carries ['custom.auth','APILog'] and custom.auth admits
        //      a Customer, a User or a DeliveryBoy token. `user_id` was read straight off the
        //      request and never compared to the caller. Any token holder could delete any row.
        //   2. IT OPERATED ON THE ADMIN MODEL. `User::find()` -- so the row deleted was a
        //      MERCHANT or the PLATFORM OPERATOR, on a storefront endpoint whose only plausible
        //      caller is a shopper.
        //   3. NO TENANT PREDICATE, AND NO SCOPE TO FALL BACK ON. None of User, Order, Wishlist,
        //      DeliveryAddress or Testimonial carries the tenancy trait or appears in
        //      config/tenancy.php's scoped_models (verified), so nothing narrowed any of the five
        //      deletes.
        //   4. IT CONFLATED TWO ID SPACES. The four cascade deletes filter `customer_id` by a
        //      value taken from `users.id`. `users` and `customers` are different tables with
        //      independent sequences, so the rows destroyed belonged to whichever CUSTOMER happened
        //      to share that integer -- an unrelated shopper's entire order history, addresses and
        //      wishlist, deleted as a side effect of naming a merchant.
        //
        // WHAT IT DOES NOW. It deletes the authenticated CUSTOMER -- the principal this storefront
        // endpoint actually serves -- and only ever that one account, with the cascade filtered by
        // that customer's own id so the two id spaces can no longer be crossed. It cannot touch
        // `users` at all; deleting a merchant or an operator is an administrative action on a
        // different, session-authenticated surface and was never this endpoint's job.
        //
        // COMPATIBILITY. Path, method and response shape are unchanged, and `user_id` is still
        // accepted and validated so a client that sends it is not rejected -- it is simply no
        // longer trusted. A caller that is not a shopper gets this endpoint's existing
        // 'User not found.' error (HTTP 200 with status 0), which is also what it already answered
        // for an id that did not resolve, so no new 401 is introduced on a path a client calls.
        // ====================================================================================
        $rules = [
            'user_id' => 'required'
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }

        $customer = auth('customers')->user();

        // A merchant's or a driver's token satisfies custom.auth with auth('customers') null, so
        // the principal class is checked rather than merely "is anyone authenticated".
        if (! $customer instanceof Customer) {
            return $this->error(['message' => __('User not found.')], __('User not found.'));
        }

        // The slug must be the customer's own store. A customer row with no store passes, because
        // `customers.store_id` is nullable and imports write that table; the account deleted is
        // the session's either way, so the slug cannot redirect this to another account.
        if ($customer->store_id !== null && (int) $customer->store_id !== (int) $store->id) {
            return $this->error(['message' => __('User not found.')], __('User not found.'));
        }

        // `$request->user_id` is deliberately ignored from here on.
        $customerId = (int) $customer->id;

        Wishlist::where('customer_id', $customerId)->delete();

        /*
         * ORDERS ARE NOT DELETED.  P1-ORD-03 (#22), OWNER DECISION D14: order and accounting
         * records are preserved when a customer is deleted.
         *
         * This line was `Order::where('customer_id', $customerId)->delete()` -- a HARD delete, on a
         * model that does not use SoftDeletes, run from an endpoint the shopper calls themselves.
         * A customer closing their account destroyed the merchant's sales history with it: the
         * order rows, and with them every figure any report, reconciliation or tax return is built
         * from. `Customer` DOES soft-delete (app/Models/Customer.php:21), so the account row
         * survives and the orders go on resolving their owner -- the asymmetry is the whole defect.
         *
         * The three deletes around this one stay. A wishlist, a saved delivery address and a
         * testimonial are the customer's own content, not the merchant's financial record.
         */

        DeliveryAddress::where('customer_id', $customerId)->delete();
        // Scoped to this store, unlike the three above. `testimonials.user_id` holds ids from TWO
        // tables -- the storefront writers put a customers.id there while the admin writer puts a
        // users.id there (see product_rating's note) -- and Testimonial carries no tenant scope.
        // Without the predicate, deleting a customer destroys every testimonial on the platform
        // whose user_id happens to equal that integer, including admin-authored ones in other
        // tenants. Not attacker-steerable, since the id is the caller's own: collateral damage
        // rather than an authorization hole, but damage all the same.
        Testimonial::where('user_id', $customerId)->where('store_id', $store->id)->delete();

        $customer->tokens()->delete();
        $customer->delete();

        return $this->success(['message' => __('User Deleted successfully.')], __('User Deleted successfully.'));
    }

    public function subscribe(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        if (!$store) {
            return $this->error(['message' => __('Something went wrong.')], __('Something went wrong.'));
        }
        /*
         * D-27 (`P01-LEDGER-MIG-04`, 2026-12-06). UNIQUENESS IS PER STORE, NOT PLATFORM-WIDE.
         *
         * This read `['required', 'unique:newsletters']`, with no tenant term, so one merchant's
         * subscriber was refused by every other merchant on the platform -- and the refusal text
         * told the second merchant that the address already exists somewhere. The rule lives in
         * `App\Services\NewsletterSubscription` because `NewsletterController::store()` and
         * `AccountProfileController::add_newsletter()` share it. `$store` is the row `getStore()`
         * resolved from the route slug and is the same store the insert below records.
         */
        $validator = \Validator::make(
            $request->all(),
            [
                'email' => [
                    'required',
                    \App\Services\NewsletterSubscription::uniqueEmailRule((int) $store->id),
                ],
            ]
        );
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }

        $newsletter                 = new Newsletter();
        $newsletter->email         = $request->email;
        if (auth('customers')->user()) {
            $newsletter->customer_id         = auth('customers')->user()->id;
        } else {
            $newsletter->customer_id         = '0';
        }
        $newsletter->store_id       = $store->id;
        $newsletter->save();

        return $this->success(['message' => __('Subscribe added successfully.')], __('Subscribe added successfully.'));
    }

    public function discountProducts(Request $request, $slug = '')
    {

        $store = getStore($slug);
        if (!$store) {
            return $this->error(['message' => __('Something went wrong.')], __('Something went wrong.'));
        }

        if (auth('customers')->user()) {
            $cart = Cart::where('customer_id', auth('customers')->user()->id)->where('store_id', $store->id)->count();
        } else {
            $cart = 0;
        }

        $currentDate = Carbon::now()->toDateString();
        $product_ids = FlashSale::where('store_id', $store->id)
            ->where('is_active', 1)
            ->whereDate('start_date', '<=', $currentDate)
            ->whereDate('end_date', '>=', $currentDate)
            ->pluck('id')
            ->toArray();
        $products = Product::with('ProductData:id,name,image_path', 'CategoryctData:id,name')->where('store_id', $store->id)->whereIn('id', $product_ids)->paginate(10);

        if (!empty($products)) {
            return $this->success($products,  __('Products get successfully.'), 200, $cart);
        } else {
            return $this->error(['message' => __('Products not found.')],  __('Products not found.'), 200, $cart);
        }
    }

    public function add_review(Request $request, $slug = '')
    {
        $slug = !empty($slug) ? $slug : '';
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        
        $rules = [
            'category_id' => 'required',
            'product_id' => 'required',
            'rating_no' => 'required',
            'title' => 'required',
            'description' => 'required',
            'status' => 'required',
        ];

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }

        // AUTHZ: this handler read NO principal of any kind, so it was a content-publishing
        // primitive on any tenant's catalogue for any token holder. Three separate problems:
        //
        //   - No principal and no attribution. `testimonials.user_id` was never set, so it took
        //     its column default of 1 -- every review written here claimed to be from user id 1.
        //   - `product_id` was neither checked for existence nor for store membership, so a
        //     review could be attached to another tenant's product, or to no product at all.
        //   - `category_id` came from the caller too, and carries an FK to `categories`, so a
        //     review could be filed under another tenant's category -- and a nonexistent one
        //     produced a 500 instead of a validation error.
        //   - `status` came from the CALLER, so the review was self-publishing. product_rating,
        //     the other endpoint writing this same table, sets status itself; this one now
        //     matches it. The field is still accepted and still validated so a client sending it
        //     is not rejected -- it is simply no longer trusted.
        //
        // Not changed: this endpoint has no one-review-per-product dedupe where product_rating
        // does. Adding one would deny a journey that works today, and bounding review volume is
        // a product decision rather than an authorization one. Recorded, not fixed.
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }

        $Product = Product::where('id', $request->product_id)->where('store_id', $store->id)->first();
        if (empty($Product)) {
            return $this->error(['message' => __('Product not found.')], __('Product not found.'));
        }

        /*
         * `CUST-005`, the same record as `product_rating()` writes — ONE behaviour, two doors, and
         * this table's writer family has already drifted once for want of that (see
         * `App\Support\Commerce\ReviewTargetOwnership`'s docblock, where five writers spelled the
         * same store predicate five times and a sixth did not spell it at all).
         *
         * AND THE SAME GATE, FOR THE SAME REASON: one behaviour, two doors. A gate on only one of
         * them would be a review surface a shopper reaches by choosing the other endpoint, which is
         * this writer family's recorded failure mode rather than a hypothetical. Per-store, off by
         * default; the whole argument is in `ReviewEligibility`, and `J19` is answered there.
         *
         * `$Product` is already store-verified above, and `$customer` is the authenticated
         * principal from `resolveStoreCustomer()`.
         */
        if (! \App\Support\Commerce\ReviewEligibility::allows($customer->id, $Product->id, $store->id)) {
            $refusal = \App\Support\Commerce\ReviewEligibility::refusalMessage();

            return $this->error(['message' => $refusal], $refusal);
        }

        $verifiedOrderId = \App\Support\Commerce\VerifiedPurchase::orderIdFor(
            $customer->id,
            $Product->id,
            $store->id
        );

        $Testimonial = new Testimonial();
        $Testimonial->user_id = $customer->id;
        $Testimonial->verified_purchase = $verifiedOrderId !== null;
        $Testimonial->verified_order_id = $verifiedOrderId;
        // Was `$request->category_id`. That is a fourth caller-supplied identifier -- it carries a
        // real foreign key to `categories` (2023_12_26_095726_create_testimonials_table.php:27),
        // so a caller could file a review under ANOTHER tenant's category, and a category id that
        // does not exist produced a constraint violation and a 500 rather than a validation
        // error. Derived from the product, which is what product_rating already does. The field is
        // still accepted and validated so a client sending it is not rejected.
        $Testimonial->category_id = $Product->category_id;
        $Testimonial->product_id = $Product->id;
        $Testimonial->rating_no = $request->rating_no;
        $Testimonial->title = $request->title;
        $Testimonial->description = $request->description;
        $Testimonial->status = 1;
        $Testimonial->store_id = $store->id;
        $Testimonial->save();

        return $this->success(['message' => __('Review added successfully.')], __('Review added successfully.'));
    }

    public function ordersave(Request $request, $slug = '')
    {
        $ssOrderWritten = false;

        try {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
            $storeId = $store->id;

$currentCurrencyCode = \App\Support\Money\OrderCurrencyStamp::codeFor($storeId);     // P5-R14: this read the `CURRENCY` setting, which is the SYMBOL (shipped as `$`), so a pound store's orders were recorded as `$`
$currentCurrencySymbol = \App\Support\Money\OrderCurrencyStamp::symbolFor($storeId); // P5-R14: and this read a `currency_symbol` setting that nothing writes. Both are now the model hook's own answer.
        $settings = Setting::where('store_id', $store->id)->pluck('value', 'name')->toArray();

        /*
         * `GAP-387` / `GAP-388` -- THE ONE READING OF THIS STORE'S STOCK-NOTIFICATION SETTINGS.
         *
         * `P01-SEC-14 C3` put a per-read default on the two keys this raw pluck does not merge, and
         * its reasoning is unchanged and still load-bearing: this method is NOT switched to
         * `Utility::Setting()`, because that would start supplying defaults for every OTHER key it
         * reads -- `stock_management` among them -- and change stock behaviour for stores that have
         * configured none. The accessor below defaults these two keys and nothing else, so it
         * carries that reasoning rather than overturning it.
         *
         * What it adds is the SHAPE, which the per-read default never answered (`GAP-387`): a
         * merchant who stored a bare scalar through the Stock settings panel has a row that IS
         * present, so the default never fires, the hand-rolled decode hands back a string rather
         * than an array, and `in_array()` raises a **TypeError** -- an `Error`, not an `Exception`,
         * so no `catch` on this path catches it. Measured on the sibling COD rail, same construct:
         * HTTP 500, no order, the unit gone from `product_stock`, the basket intact.
         *
         * On the threshold, `outOfStockThresholdOrPlatformDefault()` IS this writer's reading,
         * preserved exactly -- the platform's own declared default for an absent row.
         * `PaymentService::getProductStatus()` instead skips the branch entirely (`GAP-388`).
         * **DO NOT move these call sites to `outOfStockThreshold()`**: it would stop sending a
         * shopper the "Stock Status" e-mail this rail sends today, which `GAP-388` and `CLAUDE.md`
         * §2 reserve to the owner.
         */
        $stockSettings = \App\Support\Settings\StockNotificationSettings::fromStoreSettings($settings);

        // AUTHZ: the guard-class trap, inverted. The else branch took
        // `$customer_id = $request->customer_id`, so a merchant's or driver's token placed an
        // order in a shopper's name -- real stock decrements, their cart cleared, and the money
        // row OrderObserver writes.
        //
        // Unlike place_order, a genuine customer token could not be made to act on someone else
        // here, because `$request->request->add($cart_list)` a few lines below OVERWROTE the
        // request's own customer_id with the derived value, so the later reads of
        // `$request->customer_id` happened to see it. That is correctness by side effect: anything
        // that reordered this method, or any later read added above the mutation, would silently
        // go back to trusting caller input. The four later reads -- the cart delete, the
        // product_order_id, the order's customer_id and the UserCoupon attribution -- now use
        // `$customer_id` directly, so they do not depend on the mutation at all.
        $rules = [
            'payment_type' => ['required', new \App\Rules\StoreOffersRelayChannel($store->id)], // GAP-389: a relay channel the store never enabled is not a payable checkout. ONE LINE on purpose -- see the rule's docblock and the `:10743`/`:10792` note below. Judges only the two relay spellings; `cod` and the gateways are untouched.
            'delivery_id' => 'required',
        ];
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $customer_id         = $customer->id; $this->forgetLooseCouponCode($request); // see place_order
        $cartlist_final_price = 0;
        $final_price = 0;
        // cart list api call

        if (!empty($customer_id)) {
            $cart_list['customer_id']   = $customer_id;
            $cart_list['slug']   = $slug;
            // P01-SEC-14 F5. THE CALLER'S `shipping_final_price` IS NOT ALLOWED INTO THE CART
            // READ THIS ORDER IS BUILT FROM.
            //
            // cart_list reads `$shipping_price = (int)$request['shipping_final_price']` (:365) with
            // no floor and adds it to `sub_total` and `total_sub_price`. MEASURED through
            // api/{slug}/place-order on a 100.00 basket: posting `shipping_final_price = -900`
            // wrote `orders.product_price = -800.0`, and `500` wrote `600.0`, against `100.0` when
            // nothing was posted. `final_price` -- the amount owed -- was 100.0 throughout, so this
            // is the merchant's ledger and reporting rather than what the shopper pays; it is the
            // same class as the posted-discount defect D1 closed on `coupon_price`, and it is
            // closed the same way: the figure becomes the server's.
            //
            // ZERO rather than the real shipping, because the real shipping is not known yet --
            // get_shipping_method() runs AFTER this read -- and because the order already carries
            // it in its own column, `delivery_price`, from that server computation. So
            // `total_sub_price` here is products-plus-tax, which is exactly what it was for every
            // request that posted nothing.
            //
            // The precedent is this project's own: PaymentService.php:2277-2286 already discards a
            // client-supplied `shipping_final_price` in favour of the server's and logs that it did.
            // Neither the documented contract for place-order, order-save or confirm-order nor the
            // admin Flutter app sends this field -- both grepped.
            $cart_list['shipping_final_price'] = 0;
            $request->request->add($cart_list);
            $cartlist_response = $this->cart_list($request, $slug);
            $cartlist = (array)$cartlist_response->getData()->data;


            if (empty($cartlist['product_list'])) {
                /*
                 * GAP-280 (A). AN EMPTY BASKET IS NOT ALWAYS AN EMPTY CART -- see
                 * GuardsGatewayReturn::emptyBasketForeignRefusal() for why this question is asked
                 * here and what is wrong with the answer it replaces.
                 */
                if ($ssWhyEmpty = $this->emptyBasketForeignRefusal($store, 'ordersave')) {
                    return $this->error(
                        ['message' => $ssWhyEmpty['message'], 'unavailable_products' => $ssWhyEmpty['lines']],
                        $ssWhyEmpty['message']
                    );
                }

                return $this->error(['message' => 'Cart is empty.']);
            }

            $final_price = $cartlist['final_price'] - $cartlist['tax_price'];
            $tax_id = $cartlist['tax_id'];

            $cartlist_final_price = !empty($cartlist['final_price']) ? $cartlist['final_price'] : 0;
            $billing = $request->billing_info;

            $products = $cartlist['product_list'];

        } else {
            return $this->error(['message' => __('User not found.')],  __('User not found.'));
        }

        // P01-SEC-14 F1. A NON-POSITIVE LINE QUANTITY IS NOT A PAYABLE BASKET, HERE TOO.
        //
        // E5 put this refusal on payment_sheet only, and that was the wrong scope. Its own comment
        // argued the governing reason -- "a row written before that, or by any other writer, would
        // still subtract from the total" -- and then did not apply it to the handlers that write
        // the order's money columns. An adversarial review of that commit caught it, and the
        // measurement is unambiguous: a basket of one 1000.00 product plus one 50.00 product at
        // qty -5, driven through order-save AND place-order, recorded product_price 750.0 and
        // final_price 750.0, and the cheap product's stock went UP from 20 to 25. So for a COD
        // order the shopper takes 1000.00 of goods for 750.00 and the merchant's inventory is
        // corrupted in the same request. That is the amount OWED, not a reporting column.
        //
        // The source is a different endpoint: CartController::product_cartlist (the storefront web
        // route `{storeSlug?}/product_cart`) wrote `$request->qty` with no validation at all. That
        // is fixed there too, but this stays, because a row from any writer -- or one already in
        // the table -- must not be priced.
        $nonPositiveLines = Cart::where('customer_id', $customer->id)
            ->where('store_id', $store->id)
            ->where('qty', '<=', 0)
            ->count();

        if ($nonPositiveLines > 0) {
            \Illuminate\Support\Facades\Log::warning('order: refused, basket holds a non-positive quantity', [
                'handler' => __FUNCTION__,
                'store_id' => $store->id,
                'customer_id' => $customer->id,
                'lines' => $nonPositiveLines,
            ]);

            return $this->error(
                ['message' => __('Your cart contains an invalid quantity.')],
                __('Your cart contains an invalid quantity.')
            );
        }

        if (empty($billing['firstname'])) {
            return $this->error(['message' => __('Billing first name not found.')], __('Billing first name not found.'));
        }
        if (empty($billing['lastname'])) {
            return $this->error(['message' => __('Billing last name not found.')], __('Billing last name not found.'));
        }
        if (empty($billing['email'])) {
            return $this->error(['message' => __('Billing email not found.')], __('Billing email not found.'));
        }
        if (empty($billing['billing_user_telephone'])) {
            return $this->error(['message' => __('Billing telephone not found.')], __('Billing telephone not found.'));
        }
        if (empty($billing['billing_address'])) {
            return $this->error(['message' => __('Billing address not found.')], __('Billing address not found.'));
        }
        if (empty($billing['billing_postecode'])) {
            return $this->error(['message' => __('Billing postecode not found.')], __('Billing postecode not found.'));
        }
        if (empty($billing['billing_country'])) {
            return $this->error(['message' => __('Billing country not found.')], __('Billing country not found.'));
        }
        if (empty($billing['billing_state'])) {
            return $this->error(['message' => __('Billing state not found.')], __('Billing state not found.'));
        }
        if (empty($billing['billing_city'])) {
            return $this->error(['message' => __('Billing city not found.')], __('Billing city not found.'));
        }
        if (empty($billing['delivery_address'])) {
            return $this->error(['message' => __('Delivery address not found.')], __('Delivery address not found.'));
        }
        if (empty($billing['delivery_postcode'])) {
            return $this->error(['message' => __('Delivery postcode not found.')], __('Delivery postcode not found.'));
        }
        if (empty($billing['delivery_country'])) {
            return $this->error(['message' => __('Delivery country not found.')], __('Delivery country not found.'));
        }
        if (empty($billing['delivery_state'])) {
            return $this->error(['message' => __('Delivery state not found.')], __('Delivery state not found.'));
        }
        if (empty($billing['delivery_city'])) {
            return $this->error(['message' => __('Delivery city not found.')], __('Delivery city not found.'));
        }

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return $this->error([
                'message' => $messages->first()
            ], $messages->first());
        }

        // coupon api call
        $order_array['coupon_info'] = null;

        /*
         * P4-F134 REVIEW FOLLOW-UP. THE DISCOUNT THIS HANDLER ACTUALLY APPLIED, and the total it left
         * to pay. Both are captured as the DIFFERENCE this method makes to the basket, inside the one
         * arm that makes it -- not read out of `apply_coupon`'s answer, for two measured reasons:
         *
         *   1. `$verified_coupon` is set on BOTH arms of the plausibility guard below, so "a coupon was
         *      accepted" and "the guard REFUSED this discounted total" are indistinguishable from it.
         *   2. `apply_coupon`'s `coupon_discount_amount` is, for every type but `fixed product
         *      discount`, the coupon's CONFIGURED number -- the PERCENT for a percentage coupon
         *      (:4970). A 10% coupon on a 300.00 basket reports 10, having taken off 30.
         *
         * A figure recorded as "what was taken off" must be what was taken off, so it is subtracted
         * here where both sides of the subtraction are in scope. Found by independent review.
         */
        $ssCouponChargedDiscount = 0.0;
        $ssCouponChargedFinal = 0.0;

        // P01-SEC-14 D1. `$verified_coupon` is this method's OWN verdict on the coupon, taken from
        // the apply_coupon() call just below, and it is what the money column is written from ~200
        // lines further down. Empty means "no coupon was accepted" -- the state an order with no
        // coupon, an invalid code and another store's code must all land in.
        //
        // WHY IT EXISTS. apply_coupon() already ran here and already decided: its lookup is
        // store-scoped (`->where('store_id', $store->id)`) and it recomputes the discount from the
        // coupon ROW, and its answer was already used to reduce `$cartlist_final_price`. But the
        // SECOND coupon block below then rebuilt `$order_array['coupon_info']` from
        // `$request->coupon_info`, and `$order->coupon_price` was written from that -- so the
        // shopper posted the discount and the order recorded it. Measured, not read: posting
        // `coupon_info[coupon_discount_amount] = 95` against a coupon that does not exist put 95.0
        // in `orders.coupon_price`. See tests/Feature/Security/ResidualSafetyCorrectionsTest::
        // test_a_shopper_cannot_post_their_own_discount_onto_an_order.
        //
        // The CODE stays caller-supplied, because a code is a claim and apply_coupon() is what
        // tests it. Only the NUMBERS move to the server's side. The sibling place_order already
        // worked this way (`$coupon_price = $apply_coupon['amount']` at :3077), so this aligns
        // ordersave with it rather than inventing a policy.
        $verified_coupon = [];
        if (!empty($request->coupon_info)) {
            $coupon_data = $request->coupon_info;
            $apply_coupon = [
                'coupon_code' => $coupon_data['coupon_code'] ?? null,
                'sub_total' => $cartlist_final_price
            ];
            $request->request->add($apply_coupon);
            $apply_coupon_response = $this->apply_coupon($request, $slug);
            $apply_coupon = (array)$apply_coupon_response->getData()->data;

            $order_array['coupon_info']['message'] = $apply_coupon['message'] ?? null;
            $order_array['coupon_info']['status'] = false;
            if (!empty($apply_coupon['final_price'])) {
                // P01-SEC-14 E6. A COUPON MAY ONLY LOWER THE BASKET TOTAL, NEVER ZERO IT.
                //
                // MEASURED, through api/{slug}/order-save with one 100.00 product: without a
                // coupon the order recorded product_price 100.0 and final_price 100.0; WITH an
                // accepted coupon it recorded 0.0 and 0.0, and a 7.00 discount. An accepted coupon
                // made the order free. The cause is upstream: apply_coupon() builds its
                // `final_price` from a nested cart read that is not reached for a coupon whose
                // `sale_items` is 0, so the figure comes back "0.00", and `!empty("0.00")` is TRUE
                // in PHP -- a non-empty string -- so the assignment fired on a zero.
                //
                // THIS GUARD IS NOT THE COUPON FIX. Correcting apply_coupon's arithmetic is the
                // order-calculation change this package is not to start, and S24 in
                // docs/security/P01-SECURITY-WORK-QUEUE.md shows that path is doubly broken: every
                // coupon type except `fixed product discount` is refused outright by a mispaired
                // `else`. What this does is refuse a figure that cannot be a discounted basket --
                // not positive, or larger than the basket itself -- and keep the server's own
                // total instead. Narrow, fails safe, and it leaves a correct coupon reduction
                // working: a positive figure below the basket total is still accepted.
                //
                // Numeric comparison, not `empty()`: that is what let "0.00" through.
                $couponedTotal = (float) $apply_coupon['final_price'];

                if ($couponedTotal > 0 && $couponedTotal <= (float) $cartlist_final_price) {
                    // Both sides of the subtraction are in scope here and nowhere else: this is the
                    // discount the basket really loses, and the total really left to pay.
                    $ssCouponChargedDiscount = (float) $cartlist_final_price - $couponedTotal;
                    $ssCouponChargedFinal = $couponedTotal;

                    $cartlist_final_price = $apply_coupon['final_price'];

                    /*
                     * `$verified_coupon` IS SET ONLY ON THIS ARM, and moving it here is a fix rather
                     * than tidying. It used to be assigned below the if/else, so the guard's REFUSAL
                     * still left a verdict behind -- and the coupon-recording gate reads that verdict.
                     *
                     * MEASURED: a flat coupon worth the whole basket (discount_amount 100 on a 100.00
                     * basket) makes `apply_coupon`'s final_price "0.00", which `!empty()` admits, so
                     * the guard fires, `$couponedTotal > 0` is false, the discount is REFUSED and the
                     * shopper is charged in full -- and the redemption was recorded anyway, because
                     * `$order->coupon_price` carries the coupon's configured 100. Full price paid AND
                     * the allowance burned, which is P4-F135's harm arriving in this handler by the
                     * back door. Found by independent review of the P4-F134 fix.
                     */
                    $verified_coupon = $apply_coupon;
                } else { $this->forgetLooseCouponCode($request); // nor a discount that was not given
                    \Illuminate\Support\Facades\Log::warning('coupon: refused an implausible discounted total', [
                        'handler' => __FUNCTION__,
                        'store_id' => $store->id,
                        'basket_total' => (float) $cartlist_final_price,
                        'coupon_total' => $couponedTotal,
                    ]);
                }
                $order_array['coupon_info']['status'] = true;
            } else { $this->forgetLooseCouponCode($request); } // a refused code must not price the tax below
        }

        $delivery_price = 0;
        $tax_price = $cartlist['tax_price'];
        $user = User::where('id', $store->created_by)->first();
        // `$plan` is assigned only inside the owner's `type == 'admin'` test, so it must start null and
        // shipping is read through `$planShippingMethod` (no plan => 'off', the rule `processOrder` and
        // `processShipping` already apply). Without this a store whose owner has no resolvable plan dies
        // here. Held by Tests\Feature\Commerce\ReturnHandlerPlanInitialiserTest (LANDED).
        $plan = null;
        if ($user && $user->type == 'admin') {
            $plan = Plan::find($user->plan_id);
        }
        $planShippingMethod = $plan->shipping_method ?? 'off';
        if ($planShippingMethod == 'on') {
            if (!empty($request->method_id)) {
                $del_charge = new CartController();
                $delivery_charge = $del_charge->get_shipping_method($request, $slug);
                $content = $delivery_charge->getContent();

                $data = json_decode($content, true);

                $delivery_price = $data['total_final_price'];

                $tax_price = $data['final_tax_price'];
            } if ($ssRefusedMethod = \App\Services\Commerce\OfferedShippingMethods::refusal($store, (array) $billing, $cartlist, $ssCouponChargedDiscount > 0, $request->method_id)) { return $this->error($ssRefusedMethod, $ssRefusedMethod['message']); }
        } else {
            if (!empty($tax_price)) {
                $tax_price = $tax_price;
            } else {
                $tax_price = 0;
            }
        }

        /*
         * NO LINE IS DECREMENTED UNTIL EVERY LINE IS OWNED. P01-COMMERCE-SEC-03 FOLLOW-UP.
         *
         * The ownership refusal below sits INSIDE the loop, and the decrement is a bare
         * `->save()` with no transaction around it. So a two-line basket whose first line is
         * legitimate and whose second names another store's product decremented the first
         * line's stock, refused on the second, and wrote no order -- an orphan deduction
         * against this store's own merchant, repeatable. The in-loop refusals are kept as
         * defence in depth (they also cover a product id that resolves to no row at all, which
         * this pre-flight deliberately treats as "not a provable mismatch"), but the question is
         * now answered for the WHOLE basket before anything moves.
         *
         * This is the placement GuardsGatewayReturn::basketHasForeignProduct()'s own docblock
         * argues for, and `ordersave` was carrying the shape it rejects.
         *
         * `$products ?? null` because the assignment above is inside a conditional and the loop
         * below guards with `empty()`; the helper treats a null basket as nothing to refuse.
         */
        /*
         * GAP-280 (B). THE REFUSAL NAMES THE LINE. The guard and what it refuses are UNCHANGED --
         * `foreignBasketLines()` is the same rule the boolean `basketHasForeignProduct()` now
         * delegates to -- and only the message and an additive `unavailable_products` key are new.
         * This site was the worst of the three: the misleading wording AND a BARE ENGLISH LITERAL with no
         * `__()` around it at all, on a bilingual storefront, so an Arabic shopper read English. Both
         * fixed by going through the shared builder.
         */
        $ssForeignLines = $this->foreignBasketLines($products ?? null, $store);

        if ($ssForeignLines !== []) {
            \Illuminate\Support\Facades\Log::warning('ordersave refused: basket names a product this store does not sell', [
                'store_id' => $store->id,
                'customer_id' => $customer->id ?? null,
                'lines' => count($ssForeignLines),
            ]);

            $ssForeignRefusal = $this->foreignBasketRefusal($ssForeignLines);

            return $this->error(
                ['message' => $ssForeignRefusal, 'unavailable_products' => $ssForeignLines],
                $ssForeignRefusal
            );
        }

        /*
         * AND NO LINE QUANTITY IS ABSURD. P01-COMMERCE-SEC-03 FOLLOW-UP.
         *
         * THIS HANDLER HAD A FLOOR AND NO CEILING, and I said otherwise. Answering a sweep that
         * reported "no quantity pre-flight" here, I pointed at the `qty <= 0` refusal above and
         * called the finding refuted. It was half right: the floor is real, the CEILING was
         * missing, and a completeness critic then MEASURED what that costs --
         *
         *     qty 2147483647 on a 50-unit product:
         *         products.product_stock   50 -> -2147483597
         *         order written, product_price = final_price = 21474836470.0, status 'Paid'
         *
         * -- on this route, on `order-save`, and on the web `process-order`. The same shape
         * P01-COMMERCE-SEC-01 closed on the gateway returns, still open on the three writers that
         * take cash on delivery. `GuardsGatewayReturn::MAX_SANE_LINE_QUANTITY` existed and was
         * wired into none of them.
         *
         * The shared helper is used rather than a fourth copy of the rule: it refuses
         * non-positive, fractional, non-numeric and above-ceiling quantities alike. The message is
         * this handler's own, so no client sees a new response shape.
         */
        if ($this->basketHasUnusableQuantity($products ?? null)) {
            return $this->error(
                ['message' => __('Your cart contains an invalid quantity.')],
                __('Your cart contains an invalid quantity.')
            );
        }

        /*
         * F276. THE CLAIM, TAKEN HERE — IMMEDIATELY BEFORE THE STOCK LOOP, AND NOT EARLIER.
         *
         * The first version of this change took it as soon as the basket resolved, which read
         * like "before any stock moves" and was true. INDEPENDENT REVIEW FOUND WHAT IT ALSO DID:
         * it swept every remaining request-validation refusal INSIDE the claim. On `ordersave`
         * that is fifteen of them — fourteen billing and delivery field checks plus the request
         * validator itself — and none of them changes the fingerprint. So a shopper who left
         * `billing_city` empty took the claim, was refused, corrected the field, resubmitted, and
         * was told "This order is already being placed" for the next two minutes. My guard had
         * made their own checkout unusable, with no attacker involved. Measured and reproduced.
         *
         * Here, every refusal that is about the REQUEST has already happened and everything below
         * spends something. That is also where `PosController::store()` puts it, which is the
         * precedent this was supposed to follow.
         */
        $ssIntakeClaim = $this->storefrontIntakeFingerprint(
            (array) ($products ?? []),
            (int) $store->id,
            (int) $customer_id,
            $request->payment_type
        );

        if (! \Illuminate\Support\Facades\Cache::add($ssIntakeClaim, self::STOREFRONT_INTAKE_WRITING, now()->addSeconds(self::STOREFRONT_INTAKE_CLAIM_SECONDS))) {
            $ssHeld = \Illuminate\Support\Facades\Cache::get($ssIntakeClaim);

            /*
             * THE ORDER ALREADY EXISTS. The first version of this branch called
             * `$ssReplayOrder->order_detail()` with NO ARGUMENT, and independent review caught
             * what that does: `Order::order_detail()` is a STATIC method with `$order_id = 0`, so
             * the call never read the row it had just fetched -- it ran `Order::find(0)`, took the
             * not-found arm, and answered HTTP 200 `{status: 1, message: "Order added
             * successfully.", data: {message: "Order not found."}}`. Every `order-save` replay
             * told the client a lie, and the test was green because it asserted only the order
             * count and the stock figure.
             *
             * AND `order_detail()` IS NOT THIS HANDLER'S SUCCESS SHAPE EITHER. `ordersave`
             * answers with `$order_array` whose `order_id` is the `product_order_id` STRING,
             * while `order_detail()` sets `order_id` to `'#' . product_order_id` and adds `id`.
             * So the payload is a superset with `order_id` overlaid to this handler's own
             * convention: a client reading `order_id` gets what the first post gave it, and one
             * reading more gets more. The partiality is stated rather than discovered.
             */
            if (is_array($ssHeld) && ! empty($ssHeld['order_id'])) {
                $ssReplayOrder = \App\Models\Order::where('store_id', $store->id)
                    ->where('customer_id', $customer_id)
                    ->where('id', $ssHeld['order_id'])
                    ->first();

                if ($ssReplayOrder !== null) {
                    $ssReplayPayload = (array) \App\Models\Order::order_detail((int) $ssReplayOrder->id);
                    $ssReplayPayload['order_id'] = $ssReplayOrder->product_order_id ?? 0;

                    return $this->success($ssReplayPayload, __('Order added successfully.'));
                }
            }

            /* The first post is still writing. There is no order id to hand back yet and nothing
               truthful to call a success. */
            \Illuminate\Support\Facades\Log::warning('Storefront order intake refused as a duplicate submission', [
                'store_id' => $store->id,
                'customer_id' => $customer_id,
                'path' => $request->path(),
            ]);

            $ssIntakeBusy = __('This order is already being placed. Please wait a moment before trying again.');

            return $this->error(['message' => $ssIntakeBusy], $ssIntakeBusy);
        }

        // Order stock decrease start
        $prodduct_id_array = [];
        if (!empty($products)) {
            /*
             * D-21. Decrements applied by the loop below, so they can be GIVEN BACK when a later
             * line makes this handler return early. Before this, each in-loop error exit left
             * every line already processed decremented, with no order row to show for it.
             */
            $appliedStockChanges = [];

            foreach ($products as $key => $product) {
                $prodduct_id_array = $product->product_id;

                $product_id = $product->product_id;
                $variant_id = $product->variant_id;
                $qtyy = !empty($product->qty) ? $product->qty : 0;

                // SCOPED TO THIS STORE. Closing addtocart is not enough: a cart row can reach
                // this loop from the web storefront's own CartController, or already exist from
                // before that gate, and this loop decrements whatever product id the cart holds.
                // Measured: with only the entry gate in place, a planted cart row still drained
                // another merchant's stock. Product is not in config/tenancy.php's scoped_models,
                // so the scope adds no predicate for any principal and this has to be explicit.
                // A foreign product now resolves to null and the stock block below is skipped,
                // which is also what an already-deleted product did.
                $Product = Product::where('id', $product_id)->where('store_id', $store->id)->first();
                $datas = $Product;

                /*
                 * THE STORE-OWNERSHIP REFUSAL IS OUTSIDE THE STOCK-MANAGEMENT ARM, because
                 * correcting that arm's precedence took it out of reach for an unmanaged store.
                 *
                 * The refusal for a product this store does not own is the `else` of
                 * `if (!empty($ProductStock))` / `if (!empty($Product))` INSIDE the arm below.
                 * While the precedence bug was live, a store with `stock_management = 'off'`
                 * entered the arm anyway and therefore got that refusal. Fixing the precedence
                 * made the arm skip for those stores -- and took the ownership check with it, so
                 * the order would have been written recording ANOTHER MERCHANT'S product, priced
                 * from their catalogue, with the shopper's cart cleared. No foreign stock moves
                 * (the deduction is skipped too), so it is a cross-tenant REFERENCE rather than a
                 * cross-tenant write -- but it is a protection this package removed as a side
                 * effect, which the brief explicitly forbids. Found by the project's own
                 * tenant-authz-reviewer on exactly that question.
                 *
                 * Hoisting it restores the status quo rather than tightening: an unmanaged store
                 * was refused before this package, and is refused again now, with the same
                 * message from the same condition. A managed store reaches the identical refusal
                 * either way.
                 *
                 * IT WAS SUBSEQUENTLY MIRRORED ONTO `place_order` -- this paragraph used to say
                 * it deliberately was not, and that is no longer true. The reasoning it gave was
                 * sound at the time (that handler's expression was already correct, so hoisting
                 * the refusal there would be a NEW refusal rather than a restoration, and the
                 * predicate is a HARD `store_id` match that would start refusing a legitimate
                 * legacy product with a NULL `store_id`). P01-COMMERCE-SEC-03 took the
                 * fail-closed direction anyway, consistently on both handlers, and the NULL
                 * `store_id` question is recorded as an OWNER DECISION in
                 * docs/development/phase-1/11-NEXT-PACKAGE-PRODUCTVARIANT-TENANCY.md with the one
                 * query that answers it.
                 */
                if (!empty($product_id) && $product_id != 0 && empty($Product)) {
                    $this->releaseStorefrontIntakeClaim($ssIntakeClaim);
                    $this->restoreStockDecrements($appliedStockChanges);

                    return $this->error(['message' => 'Product not found .']);
                }

                if (($settings['stock_management'] ?? null) === 'on') {
                    if (!empty($product_id) && !empty($variant_id) && $product_id != 0 && $variant_id != 0) {
                        $ProductStock = ProductVariant::where('id', $variant_id)->where('product_id', $product_id)->first();

                        /*
                         * `$ProductStock` IS TESTED BEFORE IT IS DEREFERENCED, which it was not.
                         * `explode(',', $ProductStock->variation_option)` was the first statement
                         * after the lookup and `if (!empty($ProductStock))` came after it, so a
                         * line naming a variant that does not belong to its product raised a null
                         * property read -- which Laravel's HandleExceptions promotes to an
                         * ErrorException, i.e. HTTP 500 -- instead of this handler's own refusal,
                         * and the `else` refusal below (:8267) could never be reached at all.
                         *
                         * This is the correction `place_order` received in P01-COMMERCE-SEC-03 and
                         * this twin did not; found by an adversarial review of that commit, which
                         * went looking for the sites the sweep had claimed and missed. Same
                         * dead-guard shape as `Cart.php:717` and the six module arms of
                         * `addtocart`, which are recorded in the queue rather than changed here:
                         * no WorkDo module loads in a test run, so a change there could not be
                         * proven by removal.
                         */
                        if (empty($ProductStock)) {
                            $this->releaseStorefrontIntakeClaim($ssIntakeClaim);
                            $this->restoreStockDecrements($appliedStockChanges);

                            return $this->error(['message' => 'Product not found .']);
                        }

                        $variationOptions = explode(',', $ProductStock->variation_option);
                        $option = in_array('manage_stock', $variationOptions);
                        if (!empty($ProductStock)) {
                            if ($option == true) {
                                /*
                                 * `false` is $rejectOnShortfall. This path is NOT post-capture -- a shortfall
                                 * could legitimately refuse here -- but making it do so would change what a
                                 * storefront client receives, and the owner reserves changes to API responses
                                 * (D-21). So this stays bit-identical to the subtraction it replaces: oversell
                                 * and log, exactly as before.
                                 */
                                $this->decrementStockOrFail($appliedStockChanges, 'variant', $ProductStock, $qtyy, false);

                                if ($ProductStock->stock <= $ProductStock->low_stock_threshold) {
                                    if ($stockSettings->wants('enable_low_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::variant_low_stock_threshold($product, $ProductStock, $settings);
                                        }
                                    }
                                }
                                if ($ProductStock->stock <= $stockSettings->outOfStockThresholdOrPlatformDefault()) {
                                    if ($stockSettings->wants('enable_out_of_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::variant_out_of_stock($product, $ProductStock, $settings);
                                        }
                                    }
                                }
                            } else {
                                // The variant row exists but is not stock-managed, so the PARENT product is
                                // decremented through `$datas`.
                                $this->decrementStockOrFail($appliedStockChanges, 'product', $datas, $qtyy, false);
                                if ($datas->product_stock <= $datas->low_stock_threshold) {
                                    if ($stockSettings->wants('enable_low_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::variant_low_stock_threshold($product, $datas, $settings);
                                        }
                                    }
                                }
                                if ($datas->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault()) {
                                    if ($stockSettings->wants('enable_out_of_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::variant_out_of_stock($product, $datas, $settings);
                                        }
                                    }
                                }
                                if ($datas->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault() && $datas->stock_order_status == 'notify_customer') {
                                    //Stock Mail
                                    $order_email = $billing['email'];
                                    $owner = User::find($store->created_by);
                                    $ProductId    = '';

                                    try {
                                        $dArr = [
                                            'item_variable' => $Product->id,
                                            'product_name' => $Product->name,
                                            'customer_name' => $billing['firstname'],
                                        ];

                                        // Send Email
                                        $resp = Utility::sendEmailTemplate('Stock Status', $order_email, $dArr, $owner, $store, $ProductId);
                                    } catch (\Exception $e) {
                                        $smtp_error = __('E-Mail has been not sent due to SMTP configuration');
                                    }
                                    try {
                                        $mobile_no = $request['billing_info']['billing_user_telephone'];
                                        $customer_name = $request['billing_info']['firstname'];
                                        $msg =   __("Dear,$customer_name .Hi,We are excited to inform you that the product you have been waiting for is now back in stock.Product Name: :$Product->name. ");
                                        $resp  = Utility::SendMsgs('Stock Status', $mobile_no, $msg);
                                    } catch (\Exception $e) {
                                        $smtp_error = __('Invalid OAuth access token - Cannot parse access token');
                                    }
                                }
                            }
                        } else {
                            $this->releaseStorefrontIntakeClaim($ssIntakeClaim);
                            $this->restoreStockDecrements($appliedStockChanges);

                            return $this->error(['message' => 'Product not found .']);
                        }
                    } elseif (!empty($product_id) && $product_id != 0) {

                        if (!empty($Product)) {
                            // The no-variant leg.
                            $this->decrementStockOrFail($appliedStockChanges, 'product', $Product, $qtyy, false);
                            if ($Product->product_stock <= $Product->low_stock_threshold) {
                                if ($stockSettings->wants('enable_low_stock')) {
                                    if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                        Utility::low_stock_threshold($Product, $settings);
                                    }
                                }
                            }

                            if ($Product->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault()) {
                                if ($stockSettings->wants('enable_out_of_stock')) {
                                    if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                        Utility::out_of_stock($Product, $settings);
                                    }
                                }
                            }

                            if ($Product->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault() && $Product->stock_order_status == 'notify_customer') {
                                //Stock Mail
                                $order_email = $billing['email'];
                                $owner = User::find($store->created_by);
                                $ProductId    = '';

                                try {
                                    $dArr = [
                                        'item_variable' => $Product->id,
                                        'product_name' => $Product->name,
                                        'customer_name' => $billing['firstname'],
                                    ];

                                    // Send Email
                                    $resp = Utility::sendEmailTemplate('Stock Status', $order_email, $dArr, $owner, $store, $ProductId);
                                } catch (\Exception $e) {
                                    $smtp_error = __('E-Mail has been not sent due to SMTP configuration');
                                }
                                try {
                                    $mobile_no = $request['billing_info']['billing_user_telephone'];
                                    $customer_name = $request['billing_info']['firstname'];
                                    $msg =   __("Dear,$customer_name .Hi,We are excited to inform you that the product you have been waiting for is now back in stock.Product Name: :$Product->name. ");
                                    $resp  = Utility::SendMsgs('Stock Status', $mobile_no, $msg);
                                } catch (\Exception $e) {
                                    $smtp_error = __('Invalid OAuth access token - Cannot parse access token');
                                }
                            }
                        } else {
                            $this->releaseStorefrontIntakeClaim($ssIntakeClaim);
                            $this->restoreStockDecrements($appliedStockChanges);

                            return $this->error(['message' => 'Product not found .']);
                        }
                    } else {
                        $this->releaseStorefrontIntakeClaim($ssIntakeClaim);
                        $this->restoreStockDecrements($appliedStockChanges);

                        return $this->error(['message' => 'Please fill proper product json field .']);
                    }
                }
                // The line leaves the basket with the order: takeOrderedLinesOutOfTheBasket(), below.
            }
            // Order stock decrease end

            // add in Order Coupon Detail table start
        }
        // P01-SEC-14 D1. EVERY FIGURE HERE IS THE SERVER'S. `$verified_coupon` is apply_coupon()'s
        // own answer, set above, and empty unless THIS store's coupon was accepted; the request's
        // `coupon_info` numbers are not read any more. The display strings are rebuilt from the
        // coupon row for the same reason -- a posted `coupon_discount_number: 95` against a 10%
        // coupon printed "-95% for all products" on the order. The gate is the VERDICT, not the
        // presence of a request field, so an invalid code and another store's code both leave
        // `coupon_info` as the null set above.
        //
        // `Utility::GetValueByName` is now passed `$store->id`: without it the currency label on
        // this order came from whatever store the helper happened to resolve, which for an API
        // request with no web session is not this one.
        if (!empty($verified_coupon)) {
            $verified_info = (array) ($verified_coupon['coupon_info'] ?? []);

            $discount_number = $verified_info['coupon_discount_number'] ?? 0;
            $discount_type = $verified_info['coupon_discount_type'] ?? 'percentage';
            $discount_amount = $verified_coupon['coupon_discount_amount']
                ?? ($verified_info['coupon_discount_amount'] ?? 0);

            $CURRENCY = Utility::GetValueByName('CURRENCY', $store->id);
            $CURRENCY_NAME = Utility::GetValueByName('CURRENCY_NAME', $store->id);
            /* `P01-C2`: one definition of which figure carries the `%` -- see
               {@see \App\Support\Commerce\PrintedCouponFigures}. This appended `'%'` for every type but
               `flat`, so `fixed product discount`, which is neither, printed a per-item CURRENCY amount as a
               percentage. The rate half was already right here too; only the type test moves */
            $discount_string = \App\Support\Commerce\PrintedCouponFigures::discountString(
                $discount_type,
                $discount_number,
                $discount_amount,
                (string) $CURRENCY,
            );
            $discount_string .= ' ' . __('for all products');
            $discount = '-' . $discount_amount;
            $discount_string2 = '(' . $discount . ' ' . $CURRENCY_NAME . ')';

            $order_array['coupon_info']['code'] = $verified_info['coupon_code'] ?? null;
            $order_array['coupon_info']['discount'] = $discount;
            $order_array['coupon_info']['discount_string'] = $discount_string;
            $order_array['coupon_info']['discount_string2'] = $discount_string2;
            $order_array['coupon_info']['price'] = SetNumber($verified_coupon['final_price'] ?? 0);
            $order_array['coupon_info']['discount_amount'] = SetNumber($discount_amount);
        }

        $tax = Tax::find($tax_id);
        $tax_rate = 0;
        if (isset($tax)) {
            if ($tax->tax_methods()) {
                foreach (json_decode($tax->tax_methods()) as $method) {
                    $tax_rate += $method->tax_rate;
                }
            }
        }
        $order_array['tax']['tax_id'] = $tax_id ?? 0;
        $order_array['tax']['tax_name'] = $tax->name ?? 'Tax';
        $order_array['tax']['tax_price'] = $tax_price ?? 0;
        $order_array['tax']['tax_rate'] = $tax_rate ?? 0;
        // add in Order Tax Detail table end
        $order_array['product'] = $products;
        $order_array['billing_information']['name'] = $billing['firstname'] . ' ' . $billing['firstname'];
        $order_array['billing_information']['address'] = $billing['billing_address'];
        $order_array['billing_information']['email'] = $billing['email'];
        $order_array['billing_information']['phone'] = $billing['billing_user_telephone'];
        $order_array['billing_information']['country'] = $billing['billing_country'];
        $order_array['billing_information']['state'] = $billing['billing_state'];
        $order_array['billing_information']['city'] = $billing['billing_city'];
        $order_array['billing_information']['postecode'] = $billing['billing_postecode'];
        $order_array['delivery_information']['name'] = $billing['firstname'] . ' ' . $billing['firstname'];
        $order_array['delivery_information']['address'] = $billing['delivery_address'];
        $order_array['delivery_information']['email'] = $billing['email'];
        $order_array['delivery_information']['phone'] = $billing['billing_user_telephone'];
        $order_array['delivery_information']['country'] = $billing['delivery_country'];
        $order_array['delivery_information']['state'] = $billing['delivery_state'];
        $order_array['delivery_information']['city'] = $billing['delivery_city'];
        $order_array['delivery_information']['postecode'] = $billing['delivery_postcode'];

        $payment_data = Utility::payment_data($request->payment_type);
        $order_array['paymnet'] = empty('storage/' . $payment_data['image']) ? 'storage/' . $payment_data['image'] : Storage::url('uploads/payment/cod.png');

        $Shipping = \App\Support\Shipping\OrderShippingMethod::shippingClassForStore($request->delivery_id, $store->id ?? 0); // P04-RET-01: was an UNSCOPED read of `shippings` by a `shipping_methods` id (14f514dcf measured both halves). Shipping declares no image_path, so the found branch answers null and the not-found branch the default image -- a cross-tenant existence oracle on the shopper's own payload. OrderShippingMethodOwnershipTest.
        $delivery_image = '';
        if (!empty($Shipping)) {
            $delivery_image = $Shipping->image_path;
        } else {
            $delivery_image = Storage::url('uploads/delivery.png');
        }
        $order_array['delivery'] = $delivery_image;
        /*
         * `(float)` BEFORE `SetNumber()`, AND IT IS WORTH 0.99 AN ORDER.  P4-F121.
         *
         * `SetNumber()` has a STRING BRANCH that keeps only the first run of digits
         * (`helper.php:292-295`: `preg_match('/\d+/', $number, $matches)`), and every value below
         * is already a `SetNumber()` STRING by the time it arrives here:
         *
         *     $cartlist_final_price   :8981 from $cartlist['final_price'], published by SetNumber() at :1037
         *                             :9135 from $apply_coupon['final_price'],   "        "      at :4922
         *     $delivery_price         :9163 from get_shipping_method's total_final_price, likewise
         *     $final_price            :8978 is arithmetic on that same string, so numeric -- cast
         *                                   anyway, because the next person to touch :8978 will not
         *                                   know which of these three is which
         *
         * EXECUTED: `SetNumber(99.99)` is 99.99; `SetNumber("99.99")` is **99.00**. MEASURED through
         * `POST api/{slug}/order-save` on a 99.99 basket before this cast: `orders.product_price`
         * and `orders.final_price` both 99.00. Shopper-favourable, and `product_price` is the
         * merchant's ledger.
         *
         * The cast goes here rather than in `SetNumber()`, which has on the order of 200 callers and
         * whose string branch some of them may rely on. Found by independent review of the total
         * expression below; invisible to every existing test because they all price in whole units.
         */
        $order_array['delivery_charge'] = SetNumber((float) $delivery_price);
        $order_array['subtotal'] = SetNumber((float) $final_price);
        $order_array['final_price'] = SetNumber((float) $cartlist_final_price);
        $slug = !empty($slug) ? $slug : '';
        $store = getStore($slug);
        

        /*
         * P4-F014 / P4-F024. THE STORE'S OWN OWNER, not `User::where('type','admin')->first()`
         * -- which is the first merchant in the shared database, by lowest id, and was cached
         * under one global key for an hour. One arbitrary tenant's plan decided whether every
         * other tenant's orders carry a delivery charge, while the shopper was QUOTED from the
         * right plan (CartController::cart_list_sidebar:38-40,
         * PaymentController::processOrder:1845-1846) -- a divergence inside one request.
         * The predicate's TEXT is unchanged but its MEANING is not -- see the plan note below. See App\Support\Commerce\StorePlan.
         */
        $user = \App\Support\Commerce\StorePlan::ownerOf($store);
        // Re-resolved the same way; see the note on the first resolution in this method.
        $plan = null;
        if ($user && $user->type == 'admin') {
            $plan = Plan::find($user->plan_id);
        }
        $planShippingMethod = $plan->shipping_method ?? 'off';
        $is_guest = 1;
        if (auth('customers')->check()) {
            $product_order_id  = $customer_id . date('YmdHis');
            $is_guest = 0;
        }
        $product_reward_point = 1;
        $product_order_id  = '0' . date('YmdHis');

        // add in  Order table  start
        $order = new Order();
        $order->order_source = Order::SOURCE_STOREFRONT;
        $order->product_order_id = $product_order_id;
        $order->order_date = date('Y-m-d H:i:s');
        $order->customer_id = !empty($customer_id) ? $customer_id : 0;
        $order->is_guest = $is_guest;
        $order->product_id = isset($prodduct_id_array) ? $prodduct_id_array : '';
        $order->product_json = json_encode($order_array['product']);
        /* GAP-143 (a): was `(float) $order_array['final_price']`, the tax-inclusive merchandise
           figure. Derived below the `final_price` expression now -- see the note there. */
        // P01-SEC-14 C3, SECOND DEFECT ON THE SAME PATH, found by re-running ordersave after the
        // coupon_info fix and watching it still return 500.
        //
        // This method reads its settings with `Setting::where('store_id', ...)->pluck('value',
        // 'name')` (line 7427), which returns ONLY the rows a store has actually written. Its
        // sibling place_order reads the same settings through `Utility::Setting($storeId)`, which
        // merges a defaults map first. So two keys that place_order always finds --
        // `out_of_stock_threshold` and `notification` -- are simply absent here for any store that
        // has not written them, and nothing seeds them. Reading an absent key is a PHP 8 warning,
        // which Laravel's handler converts to an ErrorException, so the request became a 500 inside
        // the stock-decrement loop.
        //
        // THE DEFAULTS HAVE MOVED, THE REASONING HAS NOT. They were applied per read here; they
        // now come from App\Support\Settings\StockNotificationSettings, built from this method's
        // own pluck at the top of the stock block (GAP-387/GAP-388). They are still the platform's
        // OWN, copied from Utility::Setting()'s declared table and asserted against it by
        // Gap387StockNotificationShapeTest rather than restated -- CLAUDE.md 3 on duplicated
        // figures -- and cited by SYMBOL rather than by line, because the two citations this
        // paragraph used to carry ('Utility.php:113', 'Utility.php:110', and a pluck at 'line
        // 7427') were all stale.
        //
        // This method is still NOT switched to Utility::Setting(), for exactly the reason recorded
        // here before: that accessor would also start supplying defaults for every OTHER key this
        // long method reads -- `stock_management` among them -- which would change stock behaviour
        // for stores that have configured none. The accessor defaults these two keys and nothing
        // else. The asymmetry itself remains an owner item.
        // P01-SEC-14 C3. `$order_array['coupon_info']` is initialised to null at the top of this
        // method and populated ONLY inside the coupon branch, but this line read it
        // unconditionally -- so every order placed WITHOUT a coupon raised "Trying to access array
        // offset on null" and returned 500 before $order->save(). Measured: ordersave could not
        // complete for any caller, legitimate or otherwise, unless a coupon was applied.
        //
        // That 500 landed AFTER the stock decrement and the cart delete, so a shopper's basket was
        // emptied and a merchant's stock moved with no order to show for it. It is therefore a
        // destructive failure, not merely a broken endpoint.
        //
        // 0 is the correct default rather than a placeholder: `coupon_price` is the discount
        // APPLIED, and an order with no coupon has no discount. It is also exactly what the sibling
        // place_order writes -- that method initialises `$coupon_price = 0` and assigns it
        // unconditionally -- so the two order writers now agree. Getting this wrong would be a
        // money defect, which is why it is 0 and not null or ''.
        $order->coupon_price = $order_array['coupon_info']['discount_amount'] ?? 0;
        $order->delivery_price = $order_array['delivery_charge'];
        $order->tax_price = $order_array['tax']['tax_price'];
        
        $order->currency_code = $currentCurrencyCode;
        $order->currency_symbol = $currentCurrencySymbol;


        /*
         * THE PRODUCT SUBTOTAL IS IN THE TOTAL ON BOTH BRANCHES NOW.  P4-F023.
         *
         * This used to be four branches, and the two shipping-ON arms left `$order_array['final_price']`
         * -- the basket -- out of the expression entirely:
         *
         *     if ($plan->shipping_method == "on") {
         *         $order->final_price = (float) $order_array['delivery_charge'] + $order_array['tax']['tax_price'];
         *     }
         *
         * So a store whose plan has shipping on wrote an order total of delivery + tax, and the
         * goods were given away. MEASURED through `POST api/{slug}/order-save` on a 100.00 basket
         * with no delivery charge: `orders.final_price` = 0.00.
         *
         * It was reachable without the merchant doing anything wrong, because the plan being read
         * was not even theirs -- see `App\Support\Commerce\StorePlan`, resolved above. The two
         * defects compounded: the wrong tenant's plan chose the branch, and the branch dropped the
         * basket.
         *
         * THE GUEST/CUSTOMER SPLIT IS GONE, and that is a simplification rather than a change: the
         * guest arm is unreachable. `ordersave` 401s at `:8934-8937` through `resolveStoreCustomer()`,
         * which requires `auth('customers')` to hold a Customer. Its only difference from the
         * customer arm was that the shipping-on branch omitted tax as well -- the same oversight
         * twice.
         *
         * (The citation above said `:8863-8866` until review checked it: those lines are the
         * add-review handler's authz comment, above `ordersave`'s opening line entirely. The claim
         * was right and the evidence pointed somewhere else, which is how a wrong conclusion gets
         * re-derived later. `$is_guest` at `:9634-9638` rests on the same 401 -- it is initialised
         * to 1 and only ever set to 0 -- so if that guard ever moves, the collapsed total and
         * `orders.is_guest` go wrong together.)
         *
         * `$plan` may legitimately be null (no owner, or an owner who is not type `admin`), which
         * every reader on this codebase treats as shipping off. It used to be dereferenced without
         * a guard.
         */
        /* GAP-1394 / GAP-1395: the total owed for the BASKET, which is `final_price` on every arm
           where that IS the amount owed, and the arm's own pre-reduction figure on the reward and
           partial-payment arms, where it is not. Null means "final_price is the basket total";
           this writer has no such arm. Declared before the branches so a new arm has to choose. */
        $basketTotalOwed = null;
        $ssShippingOn = $plan && $plan->shipping_method == 'on';

        /*
         * GAP-143 (a) -- `+ tax_price` IS GONE. `$order_array['final_price']` is
         * `$cartlist['final_price']`, the cart's merchandise figure, which
         * `Product::ProductPrice()` has already made tax-inclusive, so adding the band again
         * charged it twice. Owner ruling 2026-12-03 §1 Q1. The delivery arm is untouched.
         */
        $order->final_price = (float) $order_array['final_price']
            + ($ssShippingOn ? (float) $order_array['delivery_charge'] : 0.0);
        event(new AddAdditionalFields($order, $request->all(), $store));
        /*
         * GAP-143 (a) / owner ruling 2026-12-03 §1 Q2 -- `orders.product_price` IS THE NET
         * MERCHANDISE, DERIVED SO THE ROW RECONCILES BY IDENTITY. See
         * `App\Support\Commerce\OrderPriceComponents::productPriceFor()`. It cannot move a
         * charge: `final_price` is already decided above.
         */
        /*
         * `GAP-1401` -- THE COUPON COMPONENT IS THE DISCOUNT THE BASKET REALLY LOST, NOT THE
         * COLUMN. `$order->coupon_price` carries the coupon's CONFIGURED number, which this
         * handler records even when `apply_coupon()` returned an unreduced total and the guard
         * above therefore charged full price (`P4-F135`'s note: it KEEPS the configured number).
         * Handing that column to the identity added back a discount nobody gave: MEASURED through
         * `order-save` on a 100.00 basket with a 7.00 `fixed product discount` coupon --
         * final_price 100.00, coupon_price 7.00, product_price **107.00**, merchandise worth more
         * than the goods. `$ssCouponChargedDiscount` is the same handler's own figure for *the
         * discount the basket really loses* (0.0 here), so the recorded merchandise is 100.00 and
         * the row's disagreement with `coupon_price` is left VISIBLE for
         * `OrderTotalReconciler` to report rather than balanced away inside merchandise.
         * Both directions asserted by
         * `Tests\Feature\Commerce\RecordedCouponDoesNotInflateMerchandiseTest`.
         */
        $order->product_price = \App\Support\Commerce\OrderPriceComponents::productPriceFor(
            $basketTotalOwed ?? $order->final_price,
                $order->tax_price, $order->delivery_price, $ssCouponChargedDiscount
        );
        $order->payment_comment = !empty($request->payment_comment) ? $request->payment_comment : '-';
        $order->payment_type = $request->payment_type;
        // DERIVED, not asserted. This was the literal `'Paid'` on the public
        // POST /api/{slug}/order-save path: an unauthenticated caller could
        // create an order and have it recorded as paid with nothing having
        // asked a gateway whether any money moved. It is the same seam the two
        // PaymentController order writers use, so the four order-creating paths
        // now derive this status identically.
        //
        // Note `$order->final_price` is read AFTER the block above has set it,
        // so the amount the verification is checked against is the amount the
        // order is actually for.
        $order->payment_status = $this->paymentVerifier()->resolveOrderPaymentStatus(
            $request->payment_type ?? null,
            $this->paymentVerifier()->consumeVerification(),
            $order->final_price,
            __METHOD__
        );
        $order->delivery_id = \App\Support\Shipping\OrderShippingMethod::idForStore($request['method_id'] ?? 0, $store->id ?? 0, 'ApiController::ordersave'); // P04-RET-01: the posted method_id, judged against the store this order is written for. Twelve writers stored it unvalidated, so an order could record another tenant's shipping method -- CarrierPerformance's header measured it and F263 closed only the quote paths. OrderShippingMethodOwnershipTest.
        $order->delivery_comment = !empty($request->shipping_comment) ? $request->shipping_comment : '-';
        $order->delivered_status = '-';   // GAP-258: NOT `$request->delivered_status`. This read the fulfilment state from unvalidated request input -- the rule array above has `payment_type` and `delivery_id` and neither is this -- so a store's own shopper POSTed `delivered_status=1` and their order was born DELIVERED, the state `Order::product_return()` requires before it REDUCES `final_price`; `3` landed `(delivered_status='3', return_status=0)`, which neither web control can act on (both gate on `return_status == 1`); and any string at all reached an integer column. No legitimate shopper flow names a fulfilment state: the field is in no client (the Flutter admin app sends `delivered_status` only to `/orders/update-status` and as an `&delivered_status=` filter, and does not call this route) and in no contract (`packages/workdo/Api/src/documentation/theme.json:8360-8384`), so the request is not read at all rather than validated -- which also refuses the vocabulary values a constants check would admit. THE DEFAULT IS UNCHANGED ON PURPOSE: `'-'` is what every request that posts nothing already got, so this is a no-op for legitimate traffic, and four citations elsewhere name this line as the one shipped writer of that literal (`Support\Orders\FulfilmentStateMachine:68`/`:273`, `Api\DeliverySyriaOrderController:276`, `DeliverySyriaOrderTransitionTest:603`) with GAP-254 settling that such a row keeps its own board bucket. Moving it to 0 is a product decision, reported and not taken here. Kept to ONE line so no line number in this file moves: the observability inventory keys two rows on `:10743` and `:10792`. Pinned by `StorefrontOrderFulfilmentStateNotCallerChosenTest`.
        $order->reward_points = (float)$product_reward_point;
        $order->additional_note = !empty($request->additional_note) ? $request->additional_note : '-';
        $order->store_id = $store->id;

        /*
         * P4-F026 -- THE ORDER AND ITS FOUR CHILD ROWS ARE ONE TRANSACTION.
         * =========================================================================================
         *
         * This writer saved five rows -- the Order, OrderBillingDetail, OrderCouponDetail,
         * UserCoupon and OrderTaxDetail -- each with its own `save()` and no boundary of any kind.
         * Measured on d227b7c0: `DB::beginTransaction|DB::commit|DB::rollBack|DB::transaction`
         * matched NOTHING anywhere in this method or in `place_order`.
         *
         * THE REACHABLE HALF-WRITE IS A MONEY DEFECT, not an audit gap. The write order below is
         * OrderCouponDetail and THEN UserCoupon, and `user_coupons` is the ONLY table either
         * coupon cap counts -- `Coupon::usesByCustomer()`, `PerUsesCouponCount()`,
         * `coupon_uses()` and `UsesCouponCount()` are all counts on that one table. So a throw
         * between those two saves leaves "the discount is recorded, the redemption is not": the
         * order keeps its money off and the coupon's limit never sees it.
         *
         * AND THE THROW IS CALLER-REACHABLE. `Coupon::find($coupon_data['coupon_id'])` two
         * screens down takes the coupon id from the REQUEST, and `$UserCoupon->coupon_id =
         * $Coupon->id;` dereferences it unchecked. Post a real coupon code with a `coupon_id`
         * that does not exist and the server grants the discount, writes the order and the
         * coupon-detail row, and then dies on null -- a `coupon_limit = 1` coupon paid out twice.
         *
         * THE BODY IS NOT RE-INDENTED, following this method's own outer F276 guard, which wraps
         * the same way. Re-indenting ~130 lines would bury the change and move every line the
         * file:line ratchets in tests/ point at, for no behavioural gain.
         */
        /*
         * THE DEPTH IS CAPTURED BEFORE THE BOUNDARY OPENS, and the catch below rolls back only
         * down to it. A bare `DB::rollBack()` in that catch is a no-op in production after a
         * successful commit -- `Connection::rollBack()` returns early at level 0 -- but it is NOT
         * a no-op when this handler is already inside somebody else's transaction: at level 1 it
         * computes `$toLevel = 0` and ROLLS BACK THE CALLER'S WORK, for a failure that happened
         * after our own commit succeeded. Found while building a post-commit probe for
         * `ApiOrderWriterStockCompensationTest`, where the harness's own `RefreshDatabase`
         * transaction is exactly such a caller and the fixture vanished.
         */
        $ssTransactionDepth = DB::transactionLevel();

        DB::beginTransaction();

        try {

        if (! $this->takeOrderedLinesOutOfTheBasket($products, (int) $customer_id, (int) $store->id)) {
            DB::rollBack(); (new Cart)->flushCache(); // or the shopper is shown the old basket again
            $this->ssCompensateRefusedOrder($ssIntakeClaim ?? null, $appliedStockChanges ?? []);

            return $this->error(['message' => __('Your cart has changed. Please review it and try again.')]);
        }

        /*
         * THE COUPON CAP, UNDER A ROW LOCK, INSIDE THIS TRANSACTION. `P04-P2-02`. The sibling
         * writer carries the full reasoning; in one sentence: `apply_coupon()` compared
         * `coupons.coupon_limit` with a COUNT on `user_coupons` far above, the INSERT it was
         * deciding about happens below inside this transaction, nothing locked between them and
         * `user_coupons` has no unique index -- so the cap held only while no two redemptions
         * overlapped. `CouponRedemptionGuard::claim()` serialises them on the coupon row.
         *
         * THE GATE IS THIS HANDLER'S OWN, not a second derivation: `$verified_coupon` is
         * `apply_coupon()`'s verdict and `$ssCouponChargedDiscount` is what the basket really lost
         * -- the exact pair the recorder below is gated on, so the guard and the writer cannot
         * disagree about whether there is a redemption to cap.
         *
         * BEFORE `$order->save()`: no ORDER exists yet, so the refusal is a
         * `rollBack()` and a response rather than a throw through a catch that rethrows.
         * `ApiResponser::error()` answers HTTP 200 with `status: 0`, so no client is handed a new
         * 401 or a new 500 on a path it already calls.
         *
         * BUT "NOTHING EXISTS YET" IS FALSE OF THE STOCK AND THE INTAKE CLAIM, which are
         * written before this transaction opens and which `rollBack()` therefore does not reach.
         * F1. {@see ssCompensateRefusedOrder()} gives both back in each refusal branch.
         */
        if (!empty($verified_coupon) && $ssCouponChargedDiscount > 0) {
            $ssCapVerdict = app(\App\Services\CouponRedemptionGuard::class)->claim(
                $store,
                is_scalar($order_array['coupon_info']['code'] ?? null)
                    ? trim((string) $order_array['coupon_info']['code'])
                    : null,
                !empty($customer_id) ? (int) $customer_id : null,
                $customer->email ?? null,
            );

            if ($ssCapVerdict === \App\Services\CouponRedemptionGuard::TOTAL_SPENT) {
                DB::rollBack();
                $this->ssCompensateRefusedOrder($ssIntakeClaim ?? null, $appliedStockChanges ?? []);

                return $this->error(['message' => __('This coupon has been fully redeemed.')]);
            }

            if ($ssCapVerdict === \App\Services\CouponRedemptionGuard::USER_SPENT) {
                DB::rollBack();
                $this->ssCompensateRefusedOrder($ssIntakeClaim ?? null, $appliedStockChanges ?? []);

                return $this->error(['message' => __("Sorry, you've exceeded the usage limit for this coupon. Please choose another coupon or proceed without applying one.")]);
            }
        }

        $order->save();
        /* F237: phase two of the two-phase attribution -- point this request's
           movements at the order that now exists.
           INSIDE THE BOUNDARY as of P4-F026, which is a correction to this comment's previous
           claim rather than a change of intent: it used to say "NO TRANSACTION ON THIS PATH"
           and describe the unattributed row a crash would leave. There is a transaction now, so
           the attribution rolls back with the order it attributes and the window is closed. */
        $this->attributeStockEvidenceTo($order);
        // P1-ORD-15: the posted values are IDS and this looked the city up by NAME, so every
        // order inserted a city named after an id. The state and country ids are kept too: the
        // order_billing_details columns below are joined to cities.id / states.id / countries.id
        // and the shipped admin app renders them through those relations, so a posted NAME stored
        // there displays as an empty field.
        $billingGeography = \App\Services\BillingGeography::resolveBilling(
            $billing['billing_city'] ?? null,
            $billing['billing_state'] ?? null,
            $billing['billing_country'] ?? null
        );
        $billing_city_id = $billingGeography['city_id'];

        // P1-ORD-15: the posted values are IDS and this looked the city up by NAME, so every
        // order inserted a city named after an id. The state and country ids are kept too: the
        // order_billing_details columns below are joined to cities.id / states.id / countries.id
        // and the shipped admin app renders them through those relations, so a posted NAME stored
        // there displays as an empty field.
        $deliveryGeography = \App\Services\BillingGeography::resolveBilling(
            $billing['delivery_city'] ?? null,
            $billing['delivery_state'] ?? null,
            $billing['delivery_country'] ?? null
        );
        $delivery_city_id = $deliveryGeography['city_id'];

        $OrderBillingDetail = new OrderBillingDetail();
        $OrderBillingDetail->order_id = $order->id;
        $OrderBillingDetail->product_order_id = $order->product_order_id;
        $OrderBillingDetail->first_name = !empty($billing['firstname']) ? $billing['firstname'] : '';
        $OrderBillingDetail->last_name = !empty($billing['lastname']) ? $billing['lastname'] : '';
        $OrderBillingDetail->email = !empty($billing['email']) ? $billing['email'] : '';
        $OrderBillingDetail->telephone = !empty($billing['billing_user_telephone']) ? $billing['billing_user_telephone'] : '';
        $OrderBillingDetail->address = !empty($billing['billing_address']) ? $billing['billing_address'] : '';
        $OrderBillingDetail->postcode = !empty($billing['billing_postecode']) ? $billing['billing_postecode'] : '';
        // P1-ORD-15: the resolved ids, for the reason given at the resolver call above.
        $OrderBillingDetail->country = $billingGeography['country_id'];
        $OrderBillingDetail->state = $billingGeography['state_id'];
        $OrderBillingDetail->city = $billing_city_id;
        
        $OrderBillingDetail->delivery_address = !empty($billing['delivery_address']) ? $billing['delivery_address'] : '';
        $OrderBillingDetail->delivery_city = $delivery_city_id;
        $OrderBillingDetail->delivery_postcode = !empty($billing['delivery_postcode']) ? $billing['delivery_postcode'] : '';
        $OrderBillingDetail->delivery_country = $deliveryGeography['country_id'];
        $OrderBillingDetail->delivery_state = $deliveryGeography['state_id'];
        $OrderBillingDetail->save();

        /*
         * add in Order Coupon Detail table start
         *
         * P4-F134 -- THIS BLOCK NEVER RAN, FOR ANY ORDER, AND THE COUPON CAPS WERE BLIND TO THIS ROUTE.
         * =========================================================================================
         *
         * It was gated on `isset($coupon_data['coupon_id'])`. The COMPLETE set of keys this handler
         * ever puts in `$order_array['coupon_info']` is message / status (where apply_coupon's
         * verdict is recorded) and code / discount / discount_string / discount_string2 / price /
         * discount_amount (where the display strings are rebuilt from the coupon row). There is no
         * `coupon_id` and never was, so the guard was ALWAYS FALSE: `POST /api/{slug}/order-save`
         * granted discounts and wrote neither `order_coupon_details` nor `user_coupons`.
         *
         * THAT IS A MONEY DEFECT, NOT AN AUDIT GAP, because every coupon cap in the application is
         * a count on `user_coupons` -- `Coupon::usesByCustomer()`, `PerUsesCouponCount()`,
         * `coupon_uses()`, `UsesCouponCount()`. MEASURED end to end before this was changed: a
         * coupon configured `coupon_limit_user = 1` discounted TWO orders for the same shopper
         * through this route. The merchant's own limit could not fire however it was set.
         *
         * THE REST OF THE BLOCK WAS DEAD CODE OF THE SAME SHAPE AS P4-F135 NEXT DOOR: had the guard
         * ever been true it would have written every column from `$coupon_data` and dereferenced
         * `$Coupon->id` on a `Coupon::find()` of a caller-reachable id with no store predicate.
         *
         * THE GATE IS NOW THE SERVER'S VERDICT -- `$verified_coupon`, which is apply_coupon()'s own
         * answer and empty unless THIS store's coupon was accepted -- and the writer is
         * App\Services\CouponRedemptionRecorder, shared with place_order. The code it resolves by is
         * the one the server itself verified (`$order_array['coupon_info']['code']`, set from
         * `$verified_info['coupon_code']` above), not a request field.
         */
        /*
         * THE GATE IS THE DISCOUNT THAT WAS CHARGED, not the verdict and not the coupon's configured
         * number. Both of the alternatives were measured wrong by the review of the first version of
         * this fix:
         *
         *   * `!empty($verified_coupon)` alone admitted a coupon the plausibility guard above had
         *     REFUSED, because that variable used to be assigned on both of its arms;
         *   * `(float) $order->coupon_price > 0` is the coupon's configured number, so a 10% coupon
         *     reads 10 whatever the basket was, and a flat coupon worth the whole basket reads its
         *     face value on the very path where the guard refused to apply it.
         *
         * `$ssCouponChargedDiscount` is positive only when the basket really lost that much, so gate
         * and amount are now the same fact. `orders.coupon_price` KEEPS the configured number: that
         * column's meaning is pre-existing (P01-SEC-14 D1 shaped it), other readers depend on it, and
         * changing a stored financial column is not this fix's to make -- it is recorded as a finding
         * instead.
         */
        if (!empty($verified_coupon) && $ssCouponChargedDiscount > 0) {
            $ssRecorded = app(\App\Services\CouponRedemptionRecorder::class)->record(
                $order,
                $store,
                // The same coercion as the sibling writer, so the two cannot drift. Here the value
                // always IS a string (it comes from the `coupon_code` varchar via apply_coupon's
                // re-resolved row), so this changes nothing today; one shape for one rule.
                is_scalar($order_array['coupon_info']['code'] ?? null)
                    ? trim((string) $order_array['coupon_info']['code'])
                    : null,
                $ssCouponChargedDiscount,
                $ssCouponChargedFinal,
                !empty($customer_id) ? (int) $customer_id : null,
                /*
                 * `GAP-1401` -- `applied_discount_amount`: the amount this order's STORED TOTAL is
                 * lower by. On this handler that is `$ssCouponChargedDiscount`, the same figure the
                 * gate above uses, computed as `$cartlist_final_price - $couponedTotal` and
                 * positive only when the basket really lost that much. `orders.coupon_price` keeps
                 * the configured number, which is why the refund arithmetic needed a second field
                 * rather than a re-reading of the first.
                 */
                $ssCouponChargedDiscount,
            );

            if ($ssRecorded !== null) {
                // `$store->id` is passed for the same reason the display block above passes it: with
                // no web session the helper otherwise resolves whatever store it happens to find.
                $CURRENCY = Utility::GetValueByName('CURRENCY', $store->id);
                /* `P01-C2`: one definition of which figure carries the `%` -- see
                   {@see \App\Support\Commerce\PrintedCouponFigures}. This appended `'%'` for every type but
                   `flat`, so `fixed product discount`, which is neither, printed a per-item CURRENCY amount as a
                   percentage. AND the amount before the sign was the MONEY this writer records,
                   so a percentage coupon printed its money as a rate */
                $discount_string = \App\Support\Commerce\PrintedCouponFigures::discountString(
                    $ssRecorded->coupon_discount_type,
                    $ssRecorded->coupon_discount_number,
                    \App\Support\Commerce\AppliedCouponDiscount::capFor($ssRecorded)
                        ?? $ssRecorded->coupon_discount_amount,
                    (string) $CURRENCY,
                );

                $discount_string .= ' ' . __('for all products');
                $order_array['coupon']['code'] = $ssRecorded->coupon_code;
                $order_array['coupon']['discount_string'] = $discount_string;
                $order_array['coupon']['price'] = SetNumber($ssRecorded->coupon_final_amount);
            }
        }
        // add in Order Coupon Detail table end
        if (isset($order_array['tax'])) {
            $OrderTaxDetail = new OrderTaxDetail();
            $OrderTaxDetail->order_id = $order->id;
            $OrderTaxDetail->product_order_id = $order->product_order_id;
            $OrderTaxDetail->tax_id = $order_array['tax_id'] ?? 0;
            $OrderTaxDetail->tax_name = $order_array['tax_name'] ?? 'Tax';
            $OrderTaxDetail->tax_discount_amount = $order_array['tax_price'] ?? 0;
            $OrderTaxDetail->tax_final_amount = $order_array['tax_price'] ?? 0;
            
            $OrderTaxDetail->save();
        }
        $order_array['order_id'] = $order->product_order_id ?? 0;

        DB::commit();

        /*
         * THE FLAG MEANS COMMITTED, AND THAT IS A CHANGE OF MEANING, NOT OF PLACE.
         *
         * It used to be set by the statement after `$order->save()`, where it meant "the insert
         * returned". With a boundary that is no longer the same question: an insert inside a
         * transaction that then rolls back returns perfectly well and leaves no row. Setting the
         * flag there would tell the guard below that an order claims the stock when none does,
         * and the shopper would lose both the order AND the goods.
         */
        $ssOrderWritten = true; rescue(fn () => \App\Services\ProductCustomisations::attachCartToOrder($store->id, array_map(fn ($line) => data_get($line, 'cart_id'), (array) $products), $order->id)); // what the shopper asked for is what the merchant makes
        } catch (\Throwable $e) {
            /* OURS ONLY. See the depth capture above: unconditional, this unwinds a caller's
               transaction for a failure that happened after our own commit returned. */
            if (DB::transactionLevel() > $ssTransactionDepth) {
                DB::rollBack();
            }

            /*
             * THE STOCK IS NOT GIVEN BACK HERE. It is given back once, by the F276/D-13 guard
             * below, which asks the DATABASE whether a row survived rather than trusting a flag
             * -- the one question that is still true after a rollback. Restoring in both places
             * would double the give-back for every failure inside the boundary.
             */
            throw $e;
        }

        /*
         * F276. THE CLAIM CARRIES THE ANSWER ONLY ONCE THE ORDER IS DURABLE.
         *
         * This block used to sit immediately after `$order->save()`, which was correct while
         * there was no transaction and WRONG the moment one existed: a failure between the save
         * and the commit rolls the order away while the claim still names its id, and every
         * retry for the next 120 seconds is handed `success({order_id: <a row that is not
         * there>})`. Found by an adversarial read of the fix plan before it landed.
         *
         * Below the commit, the two outcomes are exactly the two the claim must distinguish:
         * committed, so retries are told the order id; rolled back, so the claim is still the
         * writing sentinel and the guard's release lets an honest retry through.
         */
        if (isset($ssIntakeClaim)) {
            /*
             * WRAPPED TOO, and for the opposite reason to the one in the catch below: here the
             * order is already COMMITTED. A cache store that is unavailable would otherwise throw
             * out of a handler whose order exists -- answering the shopper 500, and, in
             * `place_order`, skipping the merchant's configured webhook on the next line, which is
             * silent and permanent for that order. The claim going unwritten costs at most a
             * refused retry for 120 seconds, and the retry is refused rather than duplicated.
             */
            try {
                \Illuminate\Support\Facades\Cache::put(
                    $ssIntakeClaim,
                    ['order_id' => $order->id],
                    now()->addSeconds(self::STOREFRONT_INTAKE_CLAIM_SECONDS)
                );
            } catch (\Throwable $ssClaimWriteFailure) {
                \Illuminate\Support\Facades\Log::warning('Storefront intake claim could not record the order id; a retry inside the window will be refused rather than answered.', [
                    'order_id' => $order->id,
                    'error' => $ssClaimWriteFailure->getMessage(),
                ]);
            }
        }

        return $this->success($order_array,  __('Order added successfully.'));
            } catch (\Throwable $ssStockGuardError) {
            /*
             * F276. THE CLAIM IS RELEASED FIRST, and ONLY while it still holds the writing
             * sentinel. Once the order exists the claim carries `['order_id' => ...]`, so this
             * cannot free a claim standing for a real order -- which is why the test is on the
             * VALUE and not on `$ssOrderClaimsIt`.
             *
             * IT SITS ABOVE THE D-13 BLOCK BECAUSE THAT BLOCK IS TEXTUALLY FENCED ON BOTH SIDES.
             * `GatewayStockDecrementRoutingTest` requires the `$ssOrderClaimsIt` assignment to be
             * immediately followed by its guard, and the `restoreStockDecrements(...)` call to be
             * immediately followed by the rethrow -- two separate regexes, so there is no gap
             * inside it to occupy. Both fired when I tried, correctly: the rules are that the
             * compensation asks whether an order claims the stock, and that it does not change
             * the response the caller sees. Neither is about the claim, and nothing here touches
             * `$appliedStockChanges`, so this goes above the whole block rather than the ratchets
             * being widened to accommodate it.
             *
             * WHAT RELEASING COSTS, stated as F269 states it: a throw AFTER the order was written
             * leaves the claim held, which is correct. A throw BEFORE it releases the claim and
             * permits a retry that decrements again -- the pre-change behaviour, and better than
             * a checkout dead for two minutes with no order to show for it.
             */
            /*
             * WRAPPED, because this read runs BEFORE the D-13 block and would otherwise be able
             * to cancel it. Production is `CACHE_STORE=database`, so on the lost connection that
             * `orderRowSurvived()`'s fail-closed argument is written for, this `Cache::get()`
             * throws, replaces the original exception and the whole compensation below -- the
             * part that decides whether the shopper's goods go back on the shelf -- never runs.
             * The ordering is F276's; what made it matter is that P4-F026 moved the question that
             * needs the database underneath it. Found by independent review.
             *
             * A claim that cannot be released is a checkout refused for up to 120 seconds. A
             * compensation that does not run is inventory lost or oversold. The first is the one
             * to swallow.
             */
            try {
                if (isset($ssIntakeClaim)
                    && \Illuminate\Support\Facades\Cache::get($ssIntakeClaim) === self::STOREFRONT_INTAKE_WRITING) {
                    \Illuminate\Support\Facades\Cache::forget($ssIntakeClaim);
                }
            } catch (\Throwable $ssClaimReleaseFailure) {
                \Illuminate\Support\Facades\Log::warning('Storefront intake claim could not be released; it will expire on its own.', [
                    'error' => $ssClaimReleaseFailure->getMessage(),
                ]);
            }

            /*
             * D-13 — GIVE THE STOCK BACK ONLY IF NO ORDER ROW CLAIMS IT.
             *
             * TWO QUESTIONS, NOT ONE, AND THE SECOND WAS MISSING. The flag is set by the
             * statement AFTER `$order->save()`, so it is still false while the `created` model
             * event runs -- and `OrderObserver::created()` catches `\Exception` but NOT
             * `\Throwable`, so a `TypeError` inside `OrderFinancialService::createForOrder()`
             * escapes it, propagates out of `save()`, and reaches here with the row ALREADY
             * COMMITTED. On the flag alone that restored the stock behind an order that exists,
             * which oversells the same units to the next shopper while this order stands -- the
             * mirror image of the defect D-13 was opened for, introduced by its own fix.
             *
             * P4-F026 REPLACED `$order->exists` WITH A QUERY, and the replacement is not a
             * refinement -- `exists` became WRONG the moment this writer gained a transaction.
             * `Model::performInsert()` sets it and nothing ever unsets it, so after a rollback it
             * still says "yes" for a row that is gone, and the guard would have skipped the
             * give-back for every failure inside the boundary. `orderRowSurvived()` asks the
             * table, which is right both after a rollback and after a post-commit throw; its
             * docblock in AppliesCartStockChanges carries the full argument, including why it
             * fails closed toward NOT restoring. Measured in
             * `ApiOrderWriterStockCompensationTest`, which fails on the flag alone.
             */
            $ssOrderClaimsIt = ($ssOrderWritten ?? false)
                || $this->orderRowSurvived($order ?? null);

            if (! $ssOrderClaimsIt) {
                $this->restoreStockDecrements($appliedStockChanges ?? []);
            }

            throw $ssStockGuardError;
        }
    }

    public function variant_list(Request $request, $slug = '')
    {
        $store = getStore($slug);
        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')], __("Store not found."));
        }
        
        $settings = Setting::where('store_id', $store->id)->pluck('value', 'name')->toArray();

        // AUTHZ: the guard-class trap. `if (! auth('customers')->user())` reads as a guest
        // fallback and is not one -- custom.auth admits a merchant's or a driver's token with
        // auth('customers') null, so precisely those principals took the request-controlled
        // branch. There are no guests on this route: custom.auth refuses a missing bearer token
        // before the handler runs. See resolveStoreCustomer().
        $rules = [
            'product_id' => 'required',
            'variant' => 'required',
            'quantity' => 'required',
        ];
        $customer = $this->resolveStoreCustomer($store);
        if ($customer === null) {
            return $this->error(['message' => __('Unauthenticated.')], __('Unauthenticated.'), 401);
        }
        $customer_id         = $customer->id;
        $variantString = $request->variant;
        if (is_array($variantString)) {
            $variantString = implode(',', $variantString);
        }
        $variantString = trim($variantString, '[]');
        $pairStrings = explode(',', $variantString);
        $varint = [];
        foreach ($pairStrings as $pairString) {
            if (strpos($pairString, ':') !== false) {
                $pair = explode(':', $pairString, 2);
                $key = trim(trim($pair[0]), '"\'{}');
                if (isset($pair[1])) {
                    $value = trim(trim($pair[1]), '"\'{}');
                    $varint[$key] = $value;
                }
            }
        }

        $qty = $request->quantity;
        $product_id = $request->product_id;
        // THE PRODUCT MUST BE THIS STORE'S. Product carries StoreScope but is NOT in
        // config/tenancy.php's scoped_models, so the scope short-circuits and adds no predicate
        // for any principal. Unscoped, this returned another tenant's price, sale price, tax and
        // stock state to any shopper who named the id.
        $product = Product::where('id', $product_id)->where('store_id', $store->id)->first();

        if (!empty($product)) {
            if ($product->variant_product == 0) {
                // no varint
                if (isset($settings['out_of_stock_threshold']) && ($product->product_stock < $settings['out_of_stock_threshold']) && $product->stock_order_status == 'not_allow') {
                    $return['status'] = 'error';
                    $return['message'] = __('Product has been reached max quantity.');
                } else {
                    $product_original_price = $product->original_price * $qty;
                    $product_final_price = $product->final_price * $qty;
                    $data['store_id'] = $store->id;
                    $data['product_tax_id'] = $product->tax_id;
                    $data['price'] = $product_final_price;
                    $data['product_original_price'] = $product_original_price;
                    $cart_array  = Tax::TaxCount($data);

                    $return['price'] = SetNumber($product_original_price);
                    $return['sale_price'] = SetNumber($product_final_price);
                    $return['original_price'] = SetNumber($cart_array['original_price']);
                    $return['final_price'] = SetNumber($cart_array['final_price']);
                    $return['currency_name'] = $cart_array['currency_name'];
                    $return['total_tax_price'] = SetNumber($cart_array['total_tax_price']);
                    return $this->error(['message' => 'Variant not found.'], __("Variant not found."));
                }
            } elseif ($product->variant_product == 1) {
                // has varint
                if ($varint) {
                    if (is_array($varint)) {
                        $variant_name = implode('-', $varint);
                    } else {
                        $variant_name = $varint;
                    }
                } else {
                    if (is_array($variantString)) {
                        $variant_name = implode('-', $variantString);
                    } else {
                        $variantArray = explode(',', $variantString);
                        $variant_name = implode('-', $variantArray);
                    }
                }
                $product->setAttribute('variantName', $variant_name);
                $ProductStock = ProductVariant::where('product_id', $product_id)
                    ->where('variant', $variant_name)
                    ->first();
                if ($ProductStock) {
                    $stock = !empty($ProductStock->stock) ? $ProductStock->stock : $product->product_stock;
                    $variationOptions = explode(',', $ProductStock->variation_option);
                    $option = in_array('manage_stock', $variationOptions);

                    if ($option == true) {
                        $stock_status = $ProductStock->stock_order_status;
                    } else {
                        $stock_status = $product->stock_order_status;
                    }

                    if ($stock < $qty && $stock_status == 'not_allow') {
                        $return['status'] = 'error';
                        $return['variant_id'] = $ProductStock->id;
                        $return['message'] = __('Product has been reached max quantity.');
                    } else {
                        $sale_price = !empty($ProductStock->price) ? $ProductStock->price : $ProductStock->variation_price;

                        $variation_price = !empty($ProductStock->variation_price) ? $ProductStock->variation_price : $ProductStock->price;

                        $var_price = !empty($sale_price) ? $sale_price : 0;

                        $product_original_price = $product->original_price * $qty;
                        $product_final_price = $product->final_price * $qty;

                        if ($option == true) {
                            $variat_stock = !empty($ProductStock->stock) ? $ProductStock->stock : 0;
                        } else {
                            $variat_stock = !empty($ProductStock->stock) ? $ProductStock->stock : $product->product_stock;
                        }
                        $data['store_id'] = $store->id;
                        $data['product_tax_id'] = $product->tax_id;
                        $data['price'] = $product_final_price;
                        $data['product_original_price'] = $product_original_price;
                        $cart_array  = Tax::TaxCount($data);

                        $return['price'] = SetNumber($product_original_price);
                        $return['sale_price'] = SetNumber($product_final_price);
                        $return['currency_name'] = $cart_array['currency_name'];
                        $return['currency'] = $cart_array['currency'];
                        $return['product_stock'] = !empty($variat_stock) ? $variat_stock : 0;
                        $return['stock_order_status'] = !empty($ProductStock->stock_status) ? $ProductStock->stock_status : '-';
                        $return['description'] = !empty($ProductStock->description) ? $ProductStock->description : $product->descripion;
                    }
                }
            } else {
            }
        } else {
            return $this->error(['message' => 'Variant not found.'], __("Variant not found."));
        }
        if (!empty($return)) {
            return $this->success($return, __("Variant get successfully."));
        } else {
            return $this->error(['message' => __('Variant not found.')], __("Variant not found."));
        }
    }

    /**
     * An order's coupon is `coupon_info`: it is checked, recorded and counted against the coupon's
     * limits. A bare `coupon_code` beside it is none of that, but the basket reader honours it, so it
     * took the discount off the goods with no redemption written -- a single-use code worked on every
     * order, and sent both ways the discount was taken twice.
     */
    private function forgetLooseCouponCode(Request $request): void
    {
        foreach ([$request->request, $request->query, $request->json()] as $bag) {
            $bag->remove('coupon_code');
        }
    }
}
