<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateOrderPaymentStatusRequest;
    use Illuminate\Support\Facades\DB;

use Illuminate\Http\Request;
use App\Models\Store;
use App\Models\Coupon;
use App\Models\User;
use App\Models\Plan;
use App\Models\Utility;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Product;
use App\Models\OrderNote;
use App\Models\OrderTaxDetail;
use App\Models\OrderCouponDetail;
use App\Models\OrderBillingDetail;
use App\Models\ProductVariant;
use App\Models\Category;
use Stripe;
use App\Models\AppSetting;
use Illuminate\Http\RedirectResponse;
use Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
/*
 * P2.5-PKG-C (F-C-05). THIS IMPORT WAS MISSING, AND IT MADE FOUR CATCH BLOCKS DEAD CODE.
 *
 * `OrderController.php` carries `catch (DecryptException $e)` at four sites -- 829 (order_view),
 * 1170 (shippinglabel), 1193 (order_receipt) and 1871 (orderDetails) -- all UNQUALIFIED. An
 * unqualified class name in a catch resolves against the current namespace, so every one of them
 * named `App\Http\Controllers\DecryptException`. MEASURED: that class does not exist
 * (`class_exists()` is false) while `Illuminate\Contracts\Encryption\DecryptException` does.
 *
 * WHY IT WENT UNNOTICED FOR SO LONG: two of the four sites have a SECOND, fully-qualified
 * `catch (\Exception $e)` immediately after, producing the same message -- so `order_view` and
 * `order_receipt` handled a bad id correctly BY ACCIDENT. The two that do not, `shippinglabel`
 * (dead catch only) and `show()` (no try at all), answered HTTP 500 with the exception's own
 * stack page. Driven and measured in both directions before this line was added.
 *
 * Severity is modest and worth stating rather than inflating: a merchant always arrives from a
 * list link carrying a token this application produced, so this is the quality of the error page
 * on a stale or hand-edited URL. But four handlers that have never once run is not a thing to
 * leave in place, and the fix is one line that revives all of them.
 */
use Illuminate\Contracts\Encryption\DecryptException;
use App\Http\Controllers\Api\ApiController;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\OrderExport;
use Qirolab\Theme\Theme;
use Carbon\Carbon;
use App\Services\DeliveryBoyNotificationService;
use Illuminate\Support\Facades\Log;
use App\Models\DeliveryBoy;
use App\Events\SendOrderReviewMail;
use App\DataTables\OrderDataTable;
use App\Facades\ModuleFacade as Module;
use Illuminate\Support\Facades\Cache;

class OrderController extends Controller
{
    use \App\Http\Controllers\Concerns\RestoresCancelledOrderStock;

    /**
     * Atomic stock decrement, replacing the read-modify-write in store().
     *
     * Lazily resolved, and a property rather than a constructor argument so that
     * the existing `new OrderController()` call sites and the container both
     * keep working without a signature change -- the same shape
     * PaymentController already uses for this service
     * (PaymentController.php:63-64, :89-92).
     */
    private ?\App\Services\ProductStockService $stockService = null;

    private function stockService(): \App\Services\ProductStockService
    {
        return $this->stockService ??= new \App\Services\ProductStockService();
    }

    /** Derives an order's payment_status, and owns the COD state machine. */
    private ?\App\Services\PaymentVerificationService $paymentVerifier = null;

    private function paymentVerifier(): \App\Services\PaymentVerificationService
    {
        return $this->paymentVerifier ??= new \App\Services\PaymentVerificationService();
    }

/**
 * P2-04-10. THE WORST OF THE THREE: AN ORDER WRITE WITH NO PERMISSION GATE.
 *
 * This validates its input, opens a transaction and INSERTS AN ORDER carrying `final_price` and
 * `payment_status`. Nothing asked whether the principal may. DEMONSTRATED ON THE DATABASE rather
 * than inferred -- driven with a staff member holding NO ROLE AT ALL, the orders table went from
 * 0 rows to 1. Independent review reproduced it in an isolated checkout of HEAD. A status assertion could not have shown it: the handler redirects
 * on success and on validation failure alike, so only the row count distinguishes them.
 *
 * The gate goes BEFORE the validator, so an unpermitted principal cannot use the validation
 * messages to probe which customer and product ids exist in the store.
 */
public function store(Request $request)
{
    if (! $this->mayUseOrderScreen('Manage Order')) {
        return redirect()->back()->with('error', __('Permission denied.'));
    }

    $validator = \Validator::make($request->all(), [
        'customer_id' => 'required|exists:customers,id',
        'products' => 'required|array|min:1',
        'products.*.product_id' => 'required|exists:products,id',
        'products.*.quantity' => 'required|integer|min:1',
        'products.*.price' => 'required|numeric|min:0',
        'payment_type' => 'required|string',
        /*
         * P4-F126 -- THE VOCABULARY IS UNCHANGED; THE COD COMBINATION IS REFUSED BELOW.
         *
         * This rule stays `in:Paid,Unpaid` because those remain the two states a merchant may
         * assert here. What was missing is that `cod` + `Paid` asserts a collection nobody made:
         * this screen's own comment calls payment_status "the merchant ASSERTING an out-of-band
         * fact ('I have the cash')", which is true of a counter sale and false of a parcel awaiting
         * delivery. The refusal is a closure rule rather than a wider `in:` list, because the
         * constraint is a RELATIONSHIP between two fields and not a property of either.
         */
        'payment_status' => [
            'required',
            'in:Paid,Unpaid',
            function ($attribute, $value, $fail) use ($request) {
                if (app(\App\Services\PaymentVerificationService::class)
                        ->isCashOnDelivery($request->input('payment_type'))
                    && strcasecmp(trim((string) $value), 'Paid') === 0) {

                    $fail(__('A cash-on-delivery order cannot be created as already paid. Record it as Unpaid; it becomes Paid when collection is verified. For an over-the-counter cash sale, use the POS payment type.'));
                }
            },
        ],
        /*
         * `ORD-007` — WHICH CONVERSATION THIS ORDER CAME OUT OF.
         *
         * `nullable`, because a merchant who does not answer records what they recorded before this
         * field existed: a typed order, channel unstated. Making it required would force a guess
         * into a provenance column, which is the fabrication `order_source`'s own docblock forbids.
         *
         * `Order::MANUAL_CHANNELS` AND NOT `Order::SOURCES`. The wider list holds `storefront` and
         * `pos`, each written by a path that OBSERVED the thing it records — so accepting either
         * here would let a typed order be labelled as a shopper's own checkout or a till sale.
         * Read from the model rather than written out, so the constraint cannot drift from the
         * vocabulary.
         */
        'order_source' => ['nullable', 'string', \Illuminate\Validation\Rule::in(\App\Models\Order::MANUAL_CHANNELS)],
        'delivery_price' => 'nullable|numeric|min:0',
        'tax_price' => 'nullable|numeric|min:0',
        'final_price' => 'required|numeric|min:0',
        'first_name' => 'required|string|max:255',
        'last_name' => 'required|string|max:255',
        'email' => 'required|email|max:255',
        'telephone' => 'required|string|max:20',
        'address' => 'required|string',
        'city' => 'required|string|max:255',
        'state' => 'required|string|max:255',
        'country' => 'required|string|max:255',
        'postcode' => 'nullable|string|max:20',
    ]);

    if ($validator->fails()) {
        return redirect()->back()->withErrors($validator)->withInput();
    }

    /*
     * `ORD-007` -- WHICH CONVERSATION THIS ORDER CAME OUT OF.
     *
     * READ FROM THE VALIDATOR'S OUTPUT AND NOT FROM `$request`, which matters here for the reason
     * CLAUDE.md records as `P1-ORD-04`: `Request::__get` reads `all()` BEFORE route parameters, so
     * reading the request object is reading caller input with no constraint attached.
     * `validated()` carries only keys the rules named, and this key's rule is
     * `Rule::in(Order::MANUAL_CHANNELS)` -- so `storefront` and `pos`, each written by a path that
     * OBSERVED what it records, cannot reach the column from this form at all.
     *
     * THE DEFAULT IS SPELLED AT THE WRITE SITE, not here, and that is not decoration.
     * `OrderSourceWriterCensusTest::test_every_writer_stamps_the_constant_its_path_warrants` reads
     * a forty-line window around each `Order::create` and requires `Order::SOURCE_MANUAL` inside
     * it; a default resolved here would satisfy the RULE and not the CENSUS, and the census is
     * right -- a reader of that array must be able to see what an unanswered select records
     * without going looking. (Measured: an earlier draft put twenty lines of this prose beside the
     * write instead, which pushed the constant one line past the window and turned the census red.
     * The census strips comments but KEEPS their newlines, so prose counts against the window.)
     */
    $ssManualChannel = (string) ($validator->validated()['order_source'] ?? '');

    /*
     * THE CUSTOMER MUST BE THIS STORE'S.  P4-F025.
     *
     * The validator above says `customer_id` => `required|exists:customers,id`, and `exists:` is a RAW
     * QUERY-BUILDER rule: it never reaches the Customer model, so the StoreScope that genuinely filters
     * that model (Customer IS in config/tenancy.php's scoped_models, unlike Product) adds no predicate.
     * MEASURED: `Validator::make(['customer_id' => <store B's customer>], ['customer_id' =>
     * 'required|exists:customers,id'])->passes()` is TRUE, and the whole write then commits -- orders
     * +1 with `customer_id` = store B's customer and `store_id` = store A's, one `order_notes` row
     * naming the same foreign customer, and `product_stock` 10 -> 8.
     *
     * The API twin already carries this predicate (Api/DashboardController.php:6500-6512, pinned by
     * ForeignProductCartChainTest:1307) and THIS SAME SCREEN'S GET already carries it (:486-488,
     * :491-492). Only the POST was missed.
     *
     * IT IS CROSS-TENANT DATA LINKAGE, NOT A MONEY PATH -- the grade the project already gave the
     * identical API defect. The order and its wallet stay in the attacker's own store
     * (OrderFinancialService.php:21), and the victim cannot read it back because `Order::CustomerData()`
     * goes through the scoped Customer model. What it writes is a false association between two
     * tenants' records, in two tables.
     *
     * BEFORE `DB::beginTransaction()` on purpose: the stock decrement is inside that transaction and
     * the measured run shows it lands today, so refusing here means nothing is written and rolled back.
     *
     * `withoutGlobalScopes()` IS MANDATORY and not defensive habit. (a) The StoreScope would answer the
     * ownership question using the very tenant value being tested, so the check would pass vacuously.
     * (b) Customer also carries SoftDeletes, and a scoped Eloquent read against a schema without
     * `deleted_at` would throw into the catch below and be swallowed -- the test would then pass for
     * the wrong reason. Both measured.
     *
     * A HARD store_id MATCH: a customer row carrying a NULL store_id is not a customer this merchant
     * may bill. Same rule as the API twin's.
     *
     * `resolvedCurrentStoreId()` AND NOT `getCurrentStore()`, and the difference is the whole guard.
     * `getCurrentStore()` returns NULL for a staff member whose `current_store` is unset and the
     * literal `1` for the platform operator whether or not store 1 exists -- which is why this file
     * grew `resolvedCurrentStoreId()` in the first place. Laravel compiles `where('store_id', null)`
     * to `IS NULL`, so the first draft of this predicate would have ACCEPTED every customer row
     * carrying a null store_id instead of refusing it: a guard that fails open in exactly the case
     * it exists for. Found by independent review of this change before it was committed.
     *
     * `DB::table()` AND NOT ELOQUENT. The StoreScope would answer the ownership question using the
     * very tenant value being tested, so a scoped read passes vacuously; the query builder carries
     * no global scope in either environment, and it also sidesteps the test schema's missing
     * `deleted_at` column, which would otherwise throw into the catch below and be swallowed.
     *
     * A CORRECTION TO THIS COMMENT, made by independent review rather than by a test: an earlier
     * version also rejected `withoutGlobalScopes()` on the ground that it drops SoftDeletingScope
     * and would accept a soft-deleted customer. That reason does not survive, because `DB::table()`
     * has no SoftDeletingScope either -- the replacement shares the property the sentence rejected.
     * The CODE is right for the first reason alone; a soft-deleted customer of the merchant's own
     * store is a usability question, not a tenancy breach. Left in place because a reader relying
     * on the old sentence would draw a false conclusion about what this predicate guarantees.
     */
    $ssOrderStoreId = $this->resolvedCurrentStoreId();

    if ($ssOrderStoreId === null) {
        return redirect()->back()
            ->with('error', __('No store is selected.'))
            ->withInput();
    }

    $ssCustomerIsOwn = DB::table('customers')
        ->where('id', $request->customer_id)
        ->where('store_id', $ssOrderStoreId)
        ->exists();

    if (! $ssCustomerIsOwn) {
        return redirect()->back()
            ->with('error', __('Customer not found for this store.'))
            ->withInput();
    }

    /*
     * P4-F031 -- AN OPERATOR WHO HAS CHOSEN NO MERCHANT MUST NOT WRITE INTO FALLBACK STORE 1.
     * =============================================================================================
     *
     * `getCurrentStore()` answers the LITERAL `1` for a `super admin` whose `current_store` is
     * empty -- the helper says so in its own comment, "Default store for super admin". `$storeId`
     * below comes from it, and this method writes the order, the `order_notes` row, the stock
     * decrement and (when `payment_status` is `Paid`) the financial rows against that id. So the
     * platform operator, having selected no merchant, silently acted inside whichever tenant
     * happens to own store 1.
     *
     * OWNER DECISION 7 forbids exactly this, and its second clause -- preserve authorised operator
     * behaviour AFTER selecting a real store -- is why the predicate is about the CHOICE and not
     * about the principal: a selected operator keeps working, which
     * `OrderActionPermissionCensusTest::test_the_operator_can_still_create_an_order()` and a case
     * in `ManualOrderStoreResolutionTest` both assert.
     *
     * WHY NOT `resolvedCurrentStoreId()`, WHICH IS IN THIS VERY FILE AND LOOKS RIGHT. It answers a
     * different question -- "does the resolved store EXIST" (`empty($storeId) ||
     * getStoreById($storeId) === null`) -- so for an unselected operator on any deployment where
     * store 1 exists, which is the whole finding, it returns 1 and refuses nothing. Implementing
     * the finding's literal wording would have shipped a no-op; its own reviewer caught that.
     *
     * THE PREDICATE IS `StoreFinanceController::operatorHasChosenNoStore()`'s: operator AND
     * `current_store` empty. The same `empty()` on the same column the helper branches on, so it
     * cannot disagree with the fallback it guards. It is written out here rather than shared
     * because that controller is held by another lane under re-review; the duplication is two
     * expressions and is noted at this end.
     *
     * BEFORE `DB::beginTransaction()`, for the reason the P4-F025 block above gives: the stock
     * decrement is inside that transaction and lands before any later refusal could roll it back.
     */
    $ssCaller = auth()->user();

    if ($ssCaller !== null
        && \App\Policies\UserPolicy::isOperator($ssCaller)
        && empty($ssCaller->current_store)) {

        return redirect()->back()->with(
            'error',
            __('Select a store before creating an order.')
        );
    }

    DB::beginTransaction();

    try {
        $productJson = [];
        $totalProductPrice = 0;
        $storeId = getCurrentStore();

        // P5-R14: through the one resolver, so a manual order and a storefront order record the same
        // currency for the same store. This read the first link of that chain and not the second,
        // so the two agreed only while `defult_currancy` was set.
        $currentCurrencyCode = \App\Support\Money\OrderCurrencyStamp::codeFor($storeId);
        $currentCurrencySymbol = \App\Support\Money\OrderCurrencyStamp::symbolFor($storeId);

        /*
         * TENANT OWNERSHIP ON THE PRODUCT AND THE VARIANT.
         *
         * THE DEFECT. This loop was `Product::find($item['product_id'])` and
         * `ProductVariant::find($item['variant_id'])` with no store predicate at
         * all, while `product_id` and `variant_id` come straight off the posted
         * form (validated only by `exists:products,id`, which is global). So an
         * authenticated merchant of store A could put store B's product id in
         * the request and this writer would: read B's row, DECREMENT B's stock,
         * copy B's name and price into A's order, and write the order under A's
         * store_id. That is a cross-tenant inventory write and a cross-tenant
         * catalogue read from one ordinary admin form post.
         *
         * WHY NOTHING ELSE COVERS IT. The previous phase deferred this to the
         * tenant scope, and the tenant scope does not cover it. Two independent
         * reasons, both read off the files rather than assumed:
         *
         *   1. config/tenancy.php:104-150 `scoped_models` lists exactly SIX
         *      classes -- Menu, SupportTicket, SupportConversion,
         *      FlashSaleCondition, ThemeCustomizeOrder, NotifyUser. Product and
         *      ProductVariant are not among them. config/tenancy.php:46 names
         *      Product explicitly as DEFERRED.
         *   2. app/Scopes/StoreScope.php:155 `public static bool $enabled =
         *      false` -- the all-models flip -- is off, and
         *      StoreScope::isActive() (:324-340) reads
         *      `config('tenancy.store_scope_enabled')`, a key config/tenancy.php
         *      does not define, so the static false governs.
         *
         * So the predicate below is the only thing standing between this form
         * and another store's inventory. If Product ever does become scoped the
         * predicate is simply redundant, not harmful. It is proven by
         * tests/Feature/Commerce/OrderStoreOwnershipTest.php, which asserts the
         * cross-tenant line is refused AND that the foreign row's stock is
         * untouched.
         *
         * $storeId is the one from getCurrentStore() at the top of this method,
         * i.e. the same value the order row is written with -- so a product is
         * accepted exactly when it belongs to the store the order is created in.
         */
        foreach ($request->products as $item) {
            $product = \App\Models\Product::where('id', $item['product_id'])
                ->where('store_id', $storeId)
                ->first();

            if (!$product) {
                throw new \Exception("المنتج غير موجود: ID {$item['product_id']}");
            }

            $qty = (int) $item['quantity'];
            $lineTotal = $item['price'] * $qty;
            $totalProductPrice += $lineTotal;

            if (!empty($item['variant_id']) && $item['variant_id'] > 0) {
                /*
                 * The variant must belong to BOTH this store and this product.
                 *
                 * `product_id` is the second predicate and it is not decoration:
                 * without it a posted `variant_id` from a DIFFERENT product in
                 * the same store was accepted, and the decrement below then took
                 * stock off that other product's variant while the order line
                 * recorded this product's name and price. A wrong-row inventory
                 * write inside one store, reachable from the same form.
                 */
                $variant = \App\Models\ProductVariant::where('id', $item['variant_id'])
                    ->where('product_id', $product->id)
                    ->where('store_id', $storeId)
                    ->first();

                if (!$variant) {
                    throw new \Exception("الخيار/المتغير غير موجود: ID {$item['variant_id']}");
                }

                /*
                 * ATOMIC. This was
                 *
                 *     if ($variant->stock < $qty) { throw ... }
                 *     $variant->stock -= $qty;
                 *     $variant->save();
                 *
                 * -- a check-then-act read-modify-write, i.e. the lost update
                 * App\Services\ProductStockService exists to remove: two
                 * concurrent writers both read the same stock, both pass the
                 * `<` test and both write `stock - qty`, so the second
                 * overwrites the first and the shop oversells by exactly the
                 * quantity it processed concurrently.
                 *
                 * `requireAvailability: true` keeps THIS writer's stricter rule:
                 * the original refused on `stock < qty` without consulting
                 * `stock_order_status`, so the service is asked to apply the
                 * `>=` predicate unconditionally. Behaviour is preserved and
                 * only the race is removed.
                 *
                 * The decrement runs inside the DB::beginTransaction() opened
                 * above, so DB::rollBack() in the catch gives the stock back;
                 * no separate compensation is needed here, unlike the storefront
                 * writers whose stock loop sits outside their boundary.
                 */
                $variantDecrement = $this->stockService()->decrementVariantStock(
                    $variant,
                    $qty,
                    false,
                    true
                );

                if (!$variantDecrement['applied']) {
                    throw new \Exception("المخزون غير كافٍ للمتغير: " . e($variant->name) . ". المتاح: {$variant->stock}، المطلوب: {$qty}"); // P1-SEC-80 round 3 (C-4): flashed, and the layout's toast writes it with innerHTML
                }

                $productJson[] = [
                    'product_id' => $item['product_id'],
                    'name' => $product->name ?? 'Product',
                    'price' => $item['price'],
                    'quantity' => $qty,
                    'final_price' => $lineTotal,
                    'orignal_price' => $product->price ?? $item['price'],
                    'variant_id' => $item['variant_id'],
                    'variant_name' => $item['variant_name'] ?? $variant->name ?? null,
                    'image' => $product->cover_image_url ?? '',
                    'return' => false,
                ];
            } else {
                /*
                 * ATOMIC, for the same reason as the variant branch above. This
                 * was `$product->product_stock -= $qty; $product->save();`
                 * behind a check-then-act `<` test. `requireAvailability: true`
                 * preserves this writer's unconditional refusal.
                 */
                /*
                 * P4-F059 -- ONLY A PRODUCT WHOSE STOCK IS MAINTAINED HAS AN AVAILABILITY RULE.
                 *
                 * This arm ran unconditionally, and `ProductStockService` knows nothing about
                 * `track_stock`: under `requireAvailability: true` it adds one predicate,
                 * `product_stock >= $qty`. So the refusal came from the COLUMN, and on a
                 * default-configured store that column is 0 for every simple product --
                 * `stock_management` ships OFF, the product form then renders neither the
                 * `track_stock` switch nor the `product_stock` field, and `ProductController`
                 * writes both at 0 with no merchant decision. The manual order screen therefore
                 * refused every simple-product line with "insufficient stock", for products whose
                 * stock nobody is counting. The feature was unusable out of the box.
                 *
                 * THE SIBLING'S OWN SHAPE, NOT A NEW RULE. `Api\DashboardController::createOrderViaApi()`
                 * wraps BOTH of its decrement arms in `if ($product->track_stock == 1)`. This
                 * writer was the only one of the two that did not, so this closes a divergence
                 * between the two admin writers rather than inventing a policy -- and no stock can
                 * be lost by not decrementing a column that is not maintained.
                 *
                 * A TRACKED SHORTFALL IS STILL REFUSED, unchanged, and an untracked product's
                 * column is left ALONE rather than driven negative. Both pinned.
                 *
                 * WHAT THIS DOES NOT DO, and is an owner question rather than an omission: neither
                 * admin writer honours the store's `stock_management` setting -- the word appears
                 * zero times in both files, while the storefront and payment writers do honour it.
                 * Turning that on would change merchant-visible stock behaviour, so it is raised,
                 * not inferred.
                 */
                if ($product->track_stock == 1) {
                    $productDecrement = $this->stockService()->decrementProductStock(
                        $product,
                        $qty,
                        false,
                        true
                    );

                    if (!$productDecrement['applied']) {
                        throw new \Exception("المخزون غير كافٍ للمنتج: " . e($product->name) . ". المتاح: {$product->product_stock}، المطلوب: {$qty}"); // P1-SEC-80 round 3 (C-4): see the variant branch above
                    }
                }

                $productJson[] = [
                    'product_id' => $item['product_id'],
                    'name' => $product->name ?? 'Product',
                    'price' => $item['price'],
                    'quantity' => $qty,
                    'final_price' => $lineTotal,
                    'orignal_price' => $product->price ?? $item['price'],
                    'variant_id' => 0,
                    'variant_name' => null,
                    'image' => $product->cover_image_url ?? '',
                    'return' => false,
                ];
            }
        }

        $orderNumber = 'ORD-' . strtoupper(uniqid()) . '-' . rand(1000, 9999);

        /*
         * SERVER-DERIVED TOTAL.
         *
         * THE DEFECT. `final_price` was persisted straight from the request --
         * `'final_price' => $request->final_price` -- and was never compared
         * against the lines it is supposed to be the total of. The loop above
         * already builds $totalProductPrice from the Product rows, so the
         * authoritative figure was being computed and then thrown away in favour
         * of whatever the browser posted. An order whose total disagreed with its
         * own line items was accepted silently, and `coupon_price` is hardcoded
         * to 0 here so there was not even a discount field to explain a
         * difference.
         *
         * THE FIX. The total is recomputed from its components and the computed
         * value is what is stored, so Laravel is the source of truth. The posted
         * figure is still reconciled against the computed one, so a divergence is
         * MEASURED rather than silently discarded -- that log is how a mismatched
         * admin form gets found.
         *
         * This wires App\Services\OrderTotalReconciler, which already existed
         * and whose own docblock (OrderTotalReconciler.php:202-212) names this
         * exact method as "what the merchant-admin order writer needs and does
         * not have". It had no caller here at all. No second total engine is
         * introduced.
         *
         * WHAT IS STILL REQUEST-SUPPLIED, and reported rather than changed:
         * each line's unit `price` ($item['price']), plus `delivery_price` and
         * `tax_price`. On a MANUAL admin order those are legitimately
         * merchant-entered -- manual pricing, a negotiated shipping charge --
         * so overriding them from the catalogue would break the feature. They
         * are validated as numeric and non-negative by the validator above. The
         * TOTAL, however, is arithmetic, and arithmetic is not an opinion.
         */
        $reconciler = app(\App\Services\OrderTotalReconciler::class);

        $totalComponents = [
            'product_price' => $totalProductPrice,
            'delivery_price' => $request->delivery_price ?? 0,
            'tax_price' => $request->tax_price ?? 0,
            'coupon_price' => 0,
        ];

        $reconciliation = $reconciler->reconcile($totalComponents, $request->final_price);

        if (!$reconciliation['matches']) {
            \Log::warning('Manual order total did not match its components; the computed total was stored', [
                'site' => __METHOD__,
                'reason' => $reconciliation['reason'],
                'computed' => $reconciliation['expected'],
                'posted' => $reconciliation['claimed'],
                'difference' => $reconciliation['difference'],
                'store_id' => $storeId,
            ]);
        }

        // Fall back to the posted value ONLY if a component was not
        // representable at all, in which case there is no computed total to
        // prefer and behaviour is left exactly as it was.
        $serverFinalPrice = $reconciliation['expected'] ?? $request->final_price;

        $order = \App\Models\Order::create([
            'product_order_id' => $orderNumber,
            'order_date' => now(),
            'customer_id' => $request->customer_id,
            'is_guest' => 0,
            'product_json' => json_encode($productJson),
            'product_id' => implode(',', array_column($request->products, 'product_id')),
            'product_price' => $totalProductPrice,
            'delivery_price' => $request->delivery_price ?? 0,
            'tax_price' => $request->tax_price ?? 0,
            'coupon_price' => 0,
            // The computed total, not the posted one. See the block above.
            'final_price' => $serverFinalPrice,
            'payment_type' => $request->payment_type,
            /*
             * REPORTED, NOT CHANGED, and the reason matters. On every OTHER
             * writer a literal 'Paid' was a false claim because nothing had
             * asked a gateway whether money moved -- that is why
             * PaymentVerificationService exists. Here it is different: this is
             * a MANUAL order an authenticated merchant is entering, so
             * payment_status is the merchant ASSERTING an out-of-band fact
             * ("I have the cash"), not the platform inferring a gateway result.
             * It is already constrained to the Paid/Unpaid vocabulary by the
             * validator above, so it is left as the merchant's statement.
             */
            'payment_status' => $request->payment_status,
            'delivered_status' => 0,
            'return_status' => 0,
            'additional_note' => $request->additional_note ?? '',
            'store_id' => $storeId,
            // P2-04-11 / `ORD-007`. The merchant typed this order; WHICH conversation it came
            // out of is theirs to say, and `manual` is what it means when they do not. See
            // `$ssManualChannel` above for why the value is read from the validator and the
            // default is spelled HERE rather than there.
            'order_source' => $ssManualChannel ?: \App\Models\Order::SOURCE_MANUAL,
            'created_by' => auth()->id(),
            
            'currency_code' => $currentCurrencyCode,
            'currency_symbol' => $currentCurrencySymbol,
        ]);

        \App\Models\OrderBillingDetail::create([
            'order_id' => $order->id,
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'email' => $request->email,
            'telephone' => $request->telephone,
            'address' => $request->address,
            'city' => $request->city,
            'state' => $request->state,
            'country' => $request->country,
            'postcode' => $request->postcode ?? '',
            'store_id' => $storeId,
        ]);

        /*
         * THE NOTE BODY WAS BEING SILENTLY DISCARDED.
         *
         * This create() passed `changeble_status` and `note`. Neither is a
         * column: `order_notes` has `notes` and `note_type`
         * (database/migrations/2024_01_26_100237_create_order_notes_table.php),
         * and no migration anywhere adds `changeble_status` or `note` --
         * `grep -rn changeble_status database/` returns nothing. Neither key is
         * in OrderNote::$fillable (app/Models/OrderNote.php:13-21) either, so
         * mass assignment dropped both WITHOUT error and the row was written
         * with a status and no text at all. Every manually created order got a
         * blank note.
         *
         * `changeble_status` is not invented by the caller -- it is a legitimate
         * INPUT key of OrderNote::order_note_data(), which reads it and composes
         * `notes` from it (app/Models/OrderNote.php:44). That helper is the
         * correct entry point and OrderController.php:723 uses it properly. This
         * site bypassed it and spoke to create() directly, where those keys mean
         * nothing.
         *
         * Fixed by writing the columns that exist. The note text is preserved
         * verbatim, so nothing a merchant reads changes except that it now
         * actually appears. No model and no migration is touched.
         */
        \App\Models\OrderNote::create([
            'customer_id' => $request->customer_id,
            'order_id' => $order->id,
            'status' => 'Order created',
            'note_type' => 'created',
            'notes' => 'Order created manually by admin',
            'store_id' => $storeId,
        ]);

        DB::commit();

        return redirect()->route('order.index')
            ->with('success', __('Order created successfully. Order ID: ') . $orderNumber);

    } catch (\Exception $e) {
        DB::rollBack();

        \Log::error('Order Creation Error: ' . $e->getMessage());

        return redirect()->back()
            ->with('error', __('Failed to create order: ') . $e->getMessage())
            ->withInput();
    }
}
/////////

    /**
     * P2-04-10. NO PERMISSION GATE AT ALL, on a form that discloses the store's customer list.
     *
     * THE GATE WAS ABSENT, NOT MIS-NAMED, and independent review sharpened this: a staff user with
     * NO ROLE AND NO PERMISSION AT ALL also got **200** (`roles held: []`). Any authenticated
     * member of the tenant reached it; the permission a test fixture happens to hold is beside the
     * point.
     * The view it renders (`order/createOrder.blade.php`) lists every active Customer in the
     * store as `first_name last_name (email)` -- so names AND email addresses
     * (createOrder.blade.php:40) -- plus the whole catalogue with its PRICES (:99-101). Store-scoped, so not a cross-tenant leak; a disclosure to an employee the
     * merchant never gave order access to, which is what this row is about.
     *
     * `Manage Order`, not the read-only `Show Order`: this is the manual order-entry form, and
     * its POST counterpart creates an order.
     */
    public function create(Request $request)
{
    if (! $this->mayUseOrderScreen('Manage Order')) {
        return redirect()->back()->with('error', __('Permission denied.'));
    }

    $preselectedCustomerId = $request->query('customer_id');
    $preselectedCustomer = null;

    if ($preselectedCustomerId) {
        $preselectedCustomer = \App\Models\Customer::where('id', $preselectedCustomerId)
            ->where('store_id', getCurrentStore())
            ->first();
    }

    $customers = \App\Models\Customer::where('store_id', getCurrentStore())
        ->where('status', 1)
        ->orderBy('first_name')
        ->get();

        $products = \App\Models\Product::where('store_id', getCurrentStore())
            ->where('status', 1)
            ->get();


    $paymentSettingController = new \App\Http\Controllers\PaymentSettingController();
    $gatewaysConfig = $paymentSettingController->getPaymentGateways();
    $activePaymentMethods = [];

    foreach ($gatewaysConfig as $gateway) {
        $id = $gateway['id'];
        $enableKey = "is_{$id}_enabled"; // مثال: is_stripe_enabled

        $status = \App\Models\Utility::GetValueByName($enableKey);

        if ($status === 'on' || $status === '1') {
            /*
             * F150 -- THE FOURTH COPY OF THE PAYMENT-LABEL MAP, and the one that had drifted
             * furthest. The other three read sites now share `App\Payments\PaymentTypeLabel`:
             * `OrderDataTable:131`, `Api\DashboardController:6392` and
             * `customer/view.blade.php:83`. This one kept a 7-entry `$customLabels` with a
             * `ucwords(str_replace('_', ' ', $id))` fallback, and the whole result went through
             * `__()`.
             *
             * MEASURED, AND THE ARABIC IS THE PART THAT MATTERS. Seventeen of the 52 registry ids
             * disagreed with the resolver in English alone -- `Nmi` for `NMI`, `Payu` for `PayU`,
             * `Sslcommerz` for `SSLCommerz`, `Cash on Delivery` for `Cash On Delivery`,
             * `Pay TR` for `PayTR` -- so the merchant's web order form and the admin app's picker
             * named the same gateway differently. Worse, passing BRAND names through `__()` meant
             * `resources/lang/ar.json` answered for them: `__('DPO Pay')` resolves to
             * `راتب موظف حماية البيانات` -- "Data Protection Officer's salary" -- which an Arabic
             * merchant was being offered as a payment method. `__('Pay TR')` gave `دفع الـ TR`,
             * a literal translation of a brand. Five of the seven mapped entries were wrong in
             * Arabic.
             *
             * THE POSTED VALUE DOES NOT CHANGE. `createOrder.blade.php:56` renders
             * `<option value="{{ $key }}">{{ $name }}</option>`, so the array KEY is what reaches
             * `payment_type` on the created order and only the displayed words move -- the same
             * property that made the API twin safe.
             *
             * An id with no label keeps the old mechanical transform rather than vanishing: this
             * list is what a merchant can CHOOSE, and silently dropping an enabled payment method
             * would be a functional regression where an ugly name is a cosmetic one.
             */
            $activePaymentMethods[$id] = \App\Payments\PaymentTypeLabel::for($id)
                ?? __(ucwords(str_replace('_', ' ', $id)));
        }
    }

    if (empty($activePaymentMethods)) {
        /*
         * The default keeps its own wording -- it says something the resolver's label does not,
         * namely that nothing is configured -- but it is built from the resolver so the provider
         * half cannot drift away from the other three sites again.
         */
        $activePaymentMethods['cod'] = __(':method (Default)', [
            'method' => \App\Payments\PaymentTypeLabel::for('cod'),
        ]);
    }

    return view('order.createOrder', compact(
        'customers',
        'preselectedCustomer',
        'products',
        'activePaymentMethods'
    ));
}


    public function index(Request $request, OrderDataTable $dataTable)
    {
        if ($this->mayUseOrderScreen('Manage Order')) {
            /*
             * P2-06-5 — see the twin in `ProductController::index()` for why this is a 302 and
             * not a client-side form fill, and `App\Services\TableFilterMemory` for why the
             * store is the server session.
             *
             * INSIDE THE PERMISSION GATE: a caller who may not see orders never reads or writes
             * the memory.
             */
            if ($request->has(\App\Services\TableFilterMemory::CLEAR)) {
                \App\Services\TableFilterMemory::forget('order');

                return redirect()->route('order.index');
            }

            if (\App\Services\TableFilterMemory::shouldRestore($request)) {
                $remembered = \App\Services\TableFilterMemory::recall('order');

                if ($remembered !== []) {
                    return redirect()->route('order.index', $remembered)
                        ->with('ss_filters_restored', true);
                }
            }

            /*
             * F149. REFUSED BEFORE THE LIST QUERY RUNS, which is the owner's requirement and not
             * merely a narrower predicate: `OrderDataTable::query()` would otherwise execute
             * `where('store_id', null)` -> `WHERE store_id IS NULL` and serve every NULL-store
             * order on the platform. Placed after the permission gate and after the filter
             * memory's redirects so a caller who may not see orders never reaches it, and before
             * `remember()` so a refused request writes nothing.
             *
             * NOT A 401 AND NOT AN ABORT: this is an ordinary commercial refusal -- the caller
             * has the permission and lacks a store context -- so it takes the same
             * redirect-with-error shape every other refusal in this controller takes. A 401 here
             * would log the Flutter app out, which is a user-visible regression for a condition
             * that is not an authentication failure.
             */
            if ($this->resolvedCurrentStoreId() === null) {
                return redirect()->back()->with('error', __('No store is selected.'));
            }

            \App\Services\TableFilterMemory::remember($request, 'order');

            /*
             * P2-04-9. The signed-in employee's saved views for THIS screen, in THIS store.
             * `forCurrentPrincipal()` carries both predicates and fails closed when no store
             * resolves; the guard above has already established that one does.
             */
            return $dataTable->render('order.index', $this->orderAttentionCounts() + [
                'ssSavedViews' => \App\Models\SavedView::forCurrentPrincipal('order')->get(),
            ]);
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }


    /**
     * P2-04-13 / WS E9 — the order screen's "needs attention" counts.
     *
     * EVERY COUNT HERE IS LINKED TO A LIST THAT REALLY CONTAINS IT, which is the property that
     * makes the block worth reading and the one that is easy to get wrong. Each predicate below
     * is the SAME predicate the filter its link carries will apply:
     *
     *   pending  -> `delivered_status = 0`      -> ?ss_status=0
     *   returns  -> `return_status = 1`         -> ?ss_return=1
     *   unpaid   -> `payment_status = 'Unpaid'` -> ?ss_payment=Unpaid
     *
     * TWO MISMATCHES WERE FOUND BY MEASURING AND ARE THE REASON THAT PROPERTY IS SPELLED OUT.
     *
     *  1. The dashboard's "returns" count is `delivered_status = ORDER_STATUS_RETURN`
     *     (`HomeController::getOrderCounts()`'s `return` bucket) -- the FULFILMENT status. That is
     *     NOT `orders.return_status`, which holds the return-REQUEST workflow
     *     (`0 none, 1 request, 2 approve, 3 cancel`). The two columns count different things, and
     *     a link from one to a filter on the other lands the merchant on a list that does not
     *     contain the orders just counted. `returns` below is the REQUEST queue -- "raised and
     *     nobody has decided" -- which nothing could filter for before this slice.
     *
     *  2. The dashboard's stock count and the product list's `ss_stock=out` filter DISAGREE, so
     *     that link is deliberately left unfiltered rather than given false precision. The count
     *     includes untracked products the merchant marked out of stock
     *     (`track_stock = 0 AND stock_status = 'out_of_stock'`, HomeController.php:263-264); the
     *     filter requires `track_stock = 1` on all three of its states, because a product the
     *     merchant told the system not to count has no stock state at all -- a property
     *     `ProductListFilterTest` asserts as a partition. Making either match the other changes a
     *     figure a merchant reads or breaks that partition, so it is recorded rather than papered
     *     over.
     *
     * STORE-SCOPED FROM THE PRINCIPAL, never from request input: `getCurrentStore()` reads the
     * authenticated user's own `current_store`. `Order` is not in `config/tenancy.php`'s
     * `scoped_models`, so this predicate is the only thing keeping another tenant's orders out of
     * these numbers.
     *
     * @return array<string, int>
     */
    private function orderAttentionCounts(): array
    {
        $store = getCurrentStore();

        if (empty($store)) {
            return ['ssAttentionPending' => 0, 'ssAttentionReturns' => 0, 'ssAttentionUnpaid' => 0];
        }

        $scoped = fn () => Order::where('store_id', $store);

        return [
            'ssAttentionPending' => (int) $scoped()
                ->where('delivered_status', \App\Http\Controllers\HomeController::ORDER_STATUS_PENDING)
                ->count(),
            'ssAttentionReturns' => (int) $scoped()->where('return_status', 1)->count(),
            'ssAttentionUnpaid' => (int) $scoped()->where('payment_status', 'Unpaid')->count(),
        ];
    }

    /**
     * P2.5-PKG-C (F-C-02). THE BOUND `Order $order` PARAMETER IS GONE, and it was never used.
     *
     * It was declared `show(Order $order, $id)`. `$order` is overwritten by the very next
     * statement below (`$order = Order::order_detail($id);`) and the bound instance is never read
     * -- so its only effect was on ROUTING, and that effect broke the method's own route.
     *
     * TWO MEASURED FAILURES, both from that one parameter:
     *   GET /order/1            -> binding resolves order 1, so `OrderDocumentAccessGuard`
     *                              (appended to `web`, therefore running AFTER
     *                              SubstituteBindings) receives an Order INSTANCE.
     *                              `resolveOrderId()` requires a string at :405, returns null, and
     *                              the guard abort(403)s -- for EVERY caller, the owner included.
     *   GET /order/<encrypted>  -> binding finds no order with that primary key, so the request
     *                              answers 404 before the guard is reached.
     * The UI links neither spelling, so there was no input that worked; the surface was dead in
     * both directions. Fail-closed throughout, so never an exposure.
     *
     * WHY NOT WIDEN THE GUARD, which is the obvious alternative. Teaching `resolveOrderId()` to
     * read a bound model's key would loosen an input check in a security middleware to
     * accommodate one caller. Dropping an unused parameter is the smaller change and leaves the
     * guard strict. `order/{order}` is also the ONLY model-bound target of the twenty, and
     * `OrderDocumentGuardBoundParameterTest` now fails CI if a future one appears -- because a
     * bound target 403s silently, and fail-closed-but-invisible is how this survived.
     *
     * Laravel fills an untyped parameter from the route's segments positionally, so `{order}` and
     * `{id}` both arrive as `$id` and the two routes that reach this method behave identically.
     *
     * TWO CONSEQUENCES THE TENANT-AUTHZ REVIEW ASKED BE WRITTEN DOWN:
     *
     *   THE RAW-INTEGER FORM IS NOW LIVE on `/order/{x}`. `OrderDocumentAccessGuard::resolveOrderId()`
     *   accepts a raw positive integer by design, so `/order/5` resolves where it used to answer
     *   403. That is not a leak -- a foreign order and one that exists nowhere both answer a bare
     *   403, so the only distinguishable case is the caller's own order, which their order list
     *   already shows them -- but it is an input form worth naming.
     *
     *   THE COST OF A `TARGETS` MISTAKE IS NOW HIGHER. While this route 403'd for everybody, an
     *   error in the guard's URI table was free. It is not any more: this method checks NOTHING
     *   itself -- no permission, no store -- so if `TARGETS['order/{order}']` were ever dropped, or
     *   the resource parameter renamed, or `GET order/{order}` re-declared, the surface would
     *   become an authenticated-but-unscoped cross-tenant order read. That is already ratcheted
     *   twice, verified: `OrderDocumentRouteResolutionTest` derives this uri from the
     *   `Route::resource` declaration and asserts it is in TARGETS or exempt, and
     *   `test_no_alias_route_reaches_a_guarded_action_without_the_guard` asks the resolved route
     *   table the same question. The controls exist; the stakes changed, and that is the note.
     */
    public function show($id)
    {
        // P2.5-PKG-C (F-C-05). NO try AT ALL before this, so a `Crypt::decrypt()` failure left the
        // method as an uncaught `DecryptException` and the user got a 500 stack page. Its three
        // siblings all intend to redirect with a message instead; this one simply had no handler.
        // MEASURED before: `GET /orders/order_view/1` answered HTTP 500 with
        // `Illuminate\Contracts\Encryption\DecryptException` in the log.
        //
        // The message matches the siblings' wording exactly rather than inventing a new one, so a
        // merchant who follows a stale link reads the same sentence whichever order surface it was.
        try {
            $id = Crypt::decrypt($id);
        } catch (DecryptException $e) {
            return redirect()->back()->with('error', __('Something was wrong.'));
        }

        $order = Order::order_detail($id);
        $orders = Order::find($id);

        return view('order.order_show', compact('order', 'orders'));
    }

    /**
     * P1-ORD-05 (B): the platform operator first. Laratrust has no super-admin bypass and the operator holds no merchant role, so a bare
     * `isAbleTo()` answered "Permission denied" to the one principal who legitimately reads every store's orders (OrderPolicy::allow
     * orders its checks operator-first for the same reason). Row ownership is not decided here: OrderDocumentAccessGuard does that for
     * these URIs.
     */
    private function mayUseOrderScreen(string $permission): bool
    {
        $user = auth()->user();

        /*
         * THROUGH THE ONE HELPER, not a fourth spelling of the same decision. P1-SEC-11
         * criterion 3 asks for the operator to be defined ONCE, and this line was normalising
         * with `trim()` where `UserPolicy::isOperator()` uses `rtrim(' ')` -- deliberately, to
         * agree with MySQL's PAD SPACE, which ignores a TRAILING space and not a leading one.
         *
         * MEASURED: for `users.type` = ' super admin' (leading space) `isOperator()` answers
         * false and this line answered TRUE, so the order SCREEN admitted a principal the
         * document guard refuses -- the two gates disagreeing about who the operator is, which
         * is the defect this criterion exists to end rather than a new one. Not an escalation
         * (OrderDocumentAccessGuard still decides rows) and latent besides: no writer of
         * users.type produces that value. Narrowing to the engine's own rule is the correct
         * direction, since such a row is not the operator to MySQL either.
         */
        return $user !== null
            && (\App\Policies\UserPolicy::isOperator($user) || $user->isAbleTo($permission));
    }

    /**
     * F149 -- IS THERE A REAL STORE BEHIND THIS REQUEST?
     *
     * `getCurrentStore()` RETURNS NULL FOR A REACHABLE PRINCIPAL, and that is the whole finding.
     * The helper (`app/Helper/helper.php`) returns `current_store` when set; otherwise a
     * hardcoded `1` for `type == 'super admin'`; otherwise
     * `Store::where('created_by', $user->id)->first()?->id` -- which is **NULL for a STAFF
     * member**, because staff do not create stores. A staff user whose `current_store` has never
     * been set is not exotic: it is the ordinary state of a newly added employee.
     *
     * AND NULL IS NOT INERT. Laravel rewrites `where('store_id', null)` into
     * `WHERE store_id IS NULL`, so an unguarded list query does not return nothing -- it returns
     * EVERY ORDER ON THE PLATFORM WHOSE `store_id` IS NULL. `orders.store_id` is nullable
     * (`create_orders_table.php`) and P1-PLT-02 records writers that persisted NULL into it, so
     * the set is not hypothetical on a database with history.
     *
     * TWO CONDITIONS, NOT ONE, and the second is `fileExport()`'s hard-won lesson rather than
     * caution: `empty()` alone is not the question, because the helper hands an operator the
     * literal `1` whether or not store 1 exists. On a deployment whose stores do not start at 1 --
     * one deleted first store is enough -- that guard passes and the screen then works against a
     * store that is not the operator's, or against none at all. Ask whether the store RESOLVES.
     *
     * CONSOLIDATED RATHER THAN COPIED. This decision already existed inline in `fileExport()`,
     * whose own comment complains that the operator test had become "a fourth copy of the
     * decision". `fileExport()` now calls this too, so the count goes down rather than up.
     */
    private function resolvedCurrentStoreId(): ?int
    {
        $storeId = getCurrentStore();

        if (empty($storeId) || getStoreById($storeId) === null) {
            return null;
        }

        return (int) $storeId;
    }

    public function order_view(Request $request, $id)
    {
        if ($this->mayUseOrderScreen('Show Order')) {
            try {
                $id = Crypt::decrypt($id);
                $order = Order::order_detail($id);
                $store_id = $store = getStoreById(getCurrentStore());
                $order_notes = OrderNote::where('order_id', $id)->where('store_id', getCurrentStore())->get();
                // P2-04-6: `__()`. This was a bare English string, so the Arabic order detail
                // page offered "Assign to delivery boy" in English -- visible in the screenshots.
                $deliveryboys = DeliveryBoy::where('store_id', $store_id->id)->pluck('name', 'id')
                    ->prepend(__('Assign to delivery boy'), "");
                if (!empty($order['message'])) {
                    return redirect()->back()->with('error', __('Order Not Found.'));
                }
                /*
                 * P2-04-11. READ SEPARATELY AND SCOPED, rather than taken from `order_detail()`.
                 *
                 * `Order::order_detail()` builds the array THIS VIEW renders and the array the
                 * order-detail API returns to the Flutter and Lynomia clients -- the same method,
                 * the same keys. Adding the source there would widen both payloads for every
                 * order in both repositories, and the source is wanted on this screen only, so
                 * it is read here and passed on its own. The API wire format is untouched.
                 *
                 * NOT SCOPED BY THE CALLER'S STORE, and the first version of this was -- which
                 * made the page LIE. `OrderDocumentAccessGuard` deliberately admits the platform
                 * operator to any store's order, and supports a dual-identity case besides (a
                 * merchant of store A who is also a signed-in shopper of store B, reading their
                 * own B order). For both, `getCurrentStore()` is not the order's store, so the
                 * read fell to null and the Source row asserted IN WORDS that the order "was
                 * created before the source was recorded" -- about an order created today. That
                 * is the same fabrication this slice exists to prevent, pointing the other way.
                 *
                 * ROW OWNERSHIP IS NOT THIS METHOD'S DECISION, and this file already says so:
                 * `mayUseOrderScreen()`'s docblock records "Row ownership is not decided here:
                 * OrderDocumentAccessGuard does that for these URIs", and the two neighbouring
                 * per-order reads on the same guarded URIs -- `shippinglabel()` and
                 * `order_receipt()` -- are both `Order::where('id', $id)->value('store_id')` with
                 * no caller predicate, for the identical reason (P1-SEC-11).
                 *
                 * AND IT WEAKENS NOTHING: `Order::order_detail($id)` on the line above already
                 * loads that row with no store predicate and the view renders its whole contents,
                 * so a predicate on one further column of the same row protected nothing while
                 * making the sentence beside it false. An operator-first predicate was rejected
                 * too: it would be a fourth spelling of the operator test, and it does not even
                 * fix the dual-identity case, where the reader is not the operator.
                 */
                $orderSource = Order::where('id', $id)->value('order_source');

                /*
                 * E13 / D-32. WHETHER TO OFFER THE CANCEL-AND-REPLACE CONTROL.
                 *
                 * `OrderReplacement::cancelAndReplace()`, `order_replace()` and the
                 * `order-replace/{id}` route all shipped and were tested; NO VIEW RENDERED A
                 * TRIGGER FOR ANY OF IT, so the approved capability was complete in the engine
                 * and unreachable in the product. This is the whole gap, and the service is not
                 * rebuilt or re-wrapped to close it.
                 *
                 * THE FOUR CONDITIONS ARE THE SERVICE'S OWN REFUSALS, asked here so the merchant
                 * is not offered a control that is certain to be declined:
                 *   available()            -> REFUSED_COLUMN_ABSENT
                 *   updateStatus policy    -> REFUSED_NOT_AUTHORISED (OrderPolicy: Manage Order)
                 *   delivered_status === 0 -> REFUSED_ALREADY_DISPATCHED
                 *   no linked replacement  -> REFUSED_ALREADY_REPLACED
                 *
                 * THE SERVICE STILL RE-CHECKS EVERY ONE, including inside its transaction. This
                 * is an affordance, never the control -- a view that decided authorisation would
                 * be the defect, not the fix.
                 *
                 * Computed here rather than in Blade because two of the four are queries, and a
                 * query in a view is how an N+1 reaches a list later.
                 */
                $ssOrderModel = Order::find($id);

                /*
                 * E13 / D-15 — THE BUTTON ASKS THE SERVICE'S OWN QUESTION, NOT A COPY OF IT.
                 *
                 * This used to re-express four of the service's conditions inline. The service then
                 * grew three more (D-15's payment gate and its two stock-evidence gates) and the
                 * inline copy did not, so the control would be offered for orders the service
                 * refuses — the exact "hidden or disabled for ineligible orders" requirement,
                 * broken by duplication.
                 *
                 * `OrderReplacement::eligibility()` is now the single predicate and both callers
                 * use it. Authorization stays separate because it is the CALLER's question: the
                 * service asks it again for the action, and a merchant who may not change this
                 * order's status must not see the control whatever its eligibility.
                 */
                $ssCanReplaceOrder = $ssOrderModel !== null
                    && \Illuminate\Support\Facades\Gate::allows('updateStatus', $ssOrderModel)
                    && \App\Services\OrderReplacement::eligibility($ssOrderModel)
                        === \App\Services\OrderReplacement::REPLACED;

                /*
                 * `RET-003` / `RET-004` / `RET-007` — THE EXCHANGES RECORDED AGAINST THIS ORDER.
                 *
                 * `App\Services\OrderExchange` writes NO column of `orders` — owner ruling `J41`'s
                 * *"do not reopen the delivered order"*, and because a second `orders` row would be
                 * a second sale in every revenue reader. **That correctness is exactly why this
                 * read is needed:** because nothing on the order moves, a merchant looking at this
                 * screen saw no sign at all that goods had been swapped — same status, same total,
                 * same lines — and the only surface that read `order_exchanges` was the
                 * refund-details screen of that one order. `RET-007` is *"keep the original order
                 * and sales record without erasing it"*, and a record no human can see on the order
                 * meets the column half of that and not the person half.
                 *
                 * THE STORE COMES FROM THE ORDER ROW, NEVER FROM REQUEST INPUT. `Order` carries no
                 * tenant scope and is absent from `config/tenancy.php`'s `scoped_models`, so
                 * nothing filters this by accident; `forOrder()` applies its own `store_id`
                 * predicate against the store this order names, and fails soft to an empty list.
                 *
                 * THE REPLACEMENT NAMES ARE RESOLVED SEPARATELY AND STORE-SCOPED, because the row
                 * stores an id and a merchant needs to read what went out. `Product` is NOT in
                 * `scoped_models` either — `getGlobalScopes()` answering `[StoreScope]` is the
                 * wrong question — so the predicate is written. An id that resolves to nothing
                 * renders as a dash rather than taking the screen down.
                 */
                $ssExchanges = [];
                $ssExchangeProductNames = [];
                $ssExchangeRequests = [];

                /*
                 * `J330` — MAY *THIS* READER ASK THE CUSTOMER FOR THE DIFFERENCE, OR WITHDRAW THE
                 * ASK. An affordance and never the check: `order_exchange_collection()` asks the
                 * SAME gate again, so withholding the button never decides anything.
                 *
                 * COMPUTED BECAUSE THE SCREEN'S GATE AND THE DOOR'S GATE ARE DIFFERENT ABILITIES.
                 * `OrderDocumentAccessGuard::PERMISSION` admits this page on `'Show Order'`, while
                 * the collection door authorises `updateStatus` — `'Manage Order'`. Order-desk
                 * staff who may read an order and may not change its commercial state therefore
                 * reached a control that could only answer 403 — the same divergence
                 * `ExchangeControlRendersTest` exists for at the exchange-RECORDING panel on the
                 * refund-details screen, arriving a second time at the exchange-COLLECTION control
                 * on this one.
                 */
                $ssExchangeMayCollect = false;

                if ($ssOrderModel !== null) {
                    $ssExchanges = \App\Services\OrderExchange::forOrder(
                        $ssOrderModel->store_id,
                        $ssOrderModel->id
                    );

                    $ssExchangeProductIds = [];

                    foreach ($ssExchanges as $ssExchange) {
                        foreach (['product_id', 'replacement_product_id'] as $ssKey) {
                            if (! empty($ssExchange->{$ssKey})) {
                                $ssExchangeProductIds[] = (int) $ssExchange->{$ssKey};
                            }
                        }
                    }

                    if ($ssExchangeProductIds !== []) {
                        $ssExchangeProductNames = \App\Models\Product::whereIn('id', array_unique($ssExchangeProductIds))
                            ->where('store_id', $ssOrderModel->store_id)
                            ->pluck('name', 'id')
                            ->all();
                    }

                    /*
                     * `J330` — WHAT HAS BEEN ASKED OF THE CUSTOMER FOR EACH UNEVEN EXCHANGE, AND
                     * WHETHER IT HAS ARRIVED.
                     *
                     * Owner ruling, 2026-12-05: *"Until the difference is genuinely settled,
                     * display an honest pending-payment state."* Before this the card said "The
                     * customer owes the difference" and "Awaiting collection from the customer"
                     * and offered the merchant no next step of any kind — the obligation this
                     * platform had, by its own record, no rail to collect.
                     *
                     * KEYED BY EXCHANGE ID BY THE SERVICE, not here, because which request GOVERNS
                     * an exchange is the rail's question (a declined one does not) and a view
                     * grouping these would be a second place that knows the answer.
                     *
                     * THE STORE COMES FROM THE ORDER ROW, never from request input, and the read
                     * fails soft to an empty array — so an installation without the migration shows
                     * exactly what it showed before, with no control offered.
                     */
                    $ssExchangeRequests = app(\App\Services\ExchangeDifferenceCollection::class)
                        ->governingRequestsForOrder($ssOrderModel->store_id, $ssOrderModel->id);

                    $ssExchangeMayCollect = \Illuminate\Support\Facades\Gate::allows(
                        'updateStatus',
                        $ssOrderModel
                    );
                }

                /*
                 * ORD-008 — THE FULFILMENT STAGE, AND THE STEPS THIS MERCHANT MAY TAKE FROM IT.
                 *
                 * THE WHOLE POINT OF COMPUTING THE TARGETS HERE IS THAT THE SCREEN CANNOT OFFER A
                 * MOVE THE DOOR THEN REFUSES. `P4-F033` found that exact defect on THIS page: the
                 * status menu was five hand-written lists of `delivered_status` integers and four
                 * of its controls could only ever answer with a refusal.
                 * `FulfilmentStage::targetsFrom()` derives the list from the door's own
                 * `refusalFor()`, so narrowing the rules narrows the buttons.
                 *
                 * AUTHORIZATION IS ASKED SEPARATELY AND IS THE CALLER'S QUESTION, exactly as
                 * `$ssCanReplaceOrder` above: a merchant who may not change this order's state must
                 * see no control whatever the order's eligibility. The door re-checks it; this is
                 * an affordance, never the control — a view that decided authorisation would be the
                 * defect rather than the fix.
                 *
                 * THE STORE COMES FROM THE ORDER, never from `getCurrentStore()`: the operator
                 * legitimately opens another store's order (the operator limb is first in both
                 * `mayUseOrderScreen()` and `OrderDocumentAccessGuard`), so scoping this read to
                 * the caller would show that principal "not started" for a parcel the warehouse has
                 * already packed. The same argument `$orderSource` above records.
                 *
                 * Computed here rather than in Blade because it is two queries, and a query in a
                 * view is how an N+1 reaches a list later.
                 */
                /*
                 * `ORD-005`. WHETHER TO OFFER THE DELIVERY-DETAIL CORRECTION FORM.
                 *
                 * Both halves of «ضمن الصلاحيات والحالة», asked here so the merchant is not shown
                 * a form whose submission is certain to be refused -- the same affordance
                 * discipline as `$ssCanReplaceOrder` and `$ssFulfilmentTargets` above and below.
                 *
                 * `OrderDeliveryDetailController::update()` RE-CHECKS BOTH. This is an affordance,
                 * never the control; a view that decided authorisation would be the defect.
                 *
                 * The RAW `delivered_status` is handed to the predicate, not a cast: the column
                 * holds nine values and `Api\ApiController` writes the literal `-` into it, so a
                 * `(int)` here would answer for Pending on a row nothing can name.
                 */
                $ssDeliveryEditOffered = $ssOrderModel !== null
                    && \Illuminate\Support\Facades\Gate::allows('editDeliveryData', $ssOrderModel)
                    && \App\Support\Orders\DeliveryDataEdit::permits($ssOrderModel->delivered_status ?? null);

                /*
                 * The stored values the form must render, THROUGH THE RAW ATTRIBUTES.
                 *
                 * `$ssOrderModel->delivery_date` is NOT the stored column:
                 * `Order::getDeliveryDateAttribute()` answers null unless `delivered_status == 1`.
                 * That column is a record of delivery and is deliberately NOT in
                 * `DeliveryDataEdit::EDITABLE` — see its docblock — but the same hazard applies to
                 * any accessor this model may grow, so the form reads `getAttributes()` and a
                 * future accessor cannot make the form render something other than what a
                 * merchant would be editing.
                 */
                $ssDeliveryEditValues = [];

                if ($ssOrderModel !== null) {
                    $ssStored = $ssOrderModel->getAttributes();

                    foreach (\App\Support\Orders\DeliveryDataEdit::EDITABLE as $ssField) {
                        $ssDeliveryEditValues[$ssField] = (string) ($ssStored[$ssField] ?? '');
                    }
                }

                /*
                 * `ORD-005`, THE NOTES HALF. WHICH OF THIS ORDER'S NOTES MAY THE VIEWER CORRECT?
                 *
                 * The ids, not a boolean, because the answer differs PER NOTE: only the author of
                 * a note may rewrite it (`OrderNotePolicy::update()` argues why -- `order_notes`
                 * records no editor, so anyone else's edit would attribute their words to the
                 * person the author line names).
                 *
                 * ASKED THROUGH THE POLICY AND NOT RE-DERIVED HERE. Re-stating "author, both
                 * permissions, same store" in a view or a controller is how a second idea of the
                 * rule starts; the gate is the only place that decides, and
                 * `OrderNoteController::update()` asks it again on the POST. This is an
                 * affordance, never the control.
                 *
                 * THE LOOP IS BOUNDED BY ONE ORDER'S NOTES and costs no query per note: Laratrust
                 * caches a user's permissions, and the other three conditions read columns that
                 * are already loaded on the row.
                 */
                /*
                 * `INV-006`. CARRY EACH LINE'S RECORDED AVAILABILITY BACK ONTO THE SCREEN'S COPY.
                 *
                 * `Api\ApiController::place_order()` writes `orders.product_json` from the cart
                 * list VERBATIM, so the `availability` the basket slice records is already stored
                 * on every line of every order placed since --
                 * `Inv006OrderRecordNamesTheBackorderTest` drives a real checkout and asserts it.
                 * `Order::order_detail()` then REBUILDS each line into a fixed eleven-key shape
                 * and drops every other key, so the fact reached no reader at all: a line sold
                 * beyond available stock printed exactly like one on the shelf, and the packer
                 * searched the warehouse for a unit that does not exist.
                 *
                 * MERGED HERE RATHER THAN WIDENED IN `order_detail()`, which is the precedent this
                 * file already sets twice (`order_source` above, the ORD-008 stage keys in
                 * `Api\DashboardController`): that method builds the array for the merchant web
                 * screen AND the two API payloads, so a key added there is a wire-format change on
                 * three surfaces. This is the merchant's screen only, and costs no query --- the
                 * JSON is already decoded.
                 *
                 * KEYED ON `product_id|variant_id` AND NOT ON POSITION. `order_detail()` wraps a
                 * single-line order stored as a bare object into an array, so the indexes of the
                 * stored lines and the rebuilt ones are not the same list for that shape. Where
                 * one order carries the same product and variant twice, both entries hold the
                 * same availability, so a collision answers the same either way.
                 *
                 * AN UNMATCHED OR ABSENT VALUE STAYS NULL, which is "the record does not say" and
                 * not "it was in stock": `product_json` is historical data and every order placed
                 * before the basket slice has no such key.
                 */
                $ssStoredLines = json_decode((string) ($ssOrderModel->product_json ?? ''), true);

                if (is_array($ssStoredLines) && is_array($order['product'] ?? null)) {
                    $ssAvailabilityByLine = [];

                    foreach ($ssStoredLines as $ssStored) {
                        if (!is_array($ssStored)) {
                            continue;
                        }

                        $ssKey = ($ssStored['product_id'] ?? ($ssStored['id'] ?? ''))
                            . '|' . ($ssStored['variant_id'] ?? '');

                        $ssAvailabilityByLine[$ssKey] = $ssStored['availability'] ?? null;
                    }

                    foreach ($order['product'] as $ssIndex => $ssLine) {
                        $ssKey = ($ssLine['product_id'] ?? '') . '|' . ($ssLine['variant_id'] ?? '');

                        $order['product'][$ssIndex]['availability'] = $ssAvailabilityByLine[$ssKey] ?? null;
                    }
                }

                $ssEditableNoteIds = [];

                foreach ($order_notes as $ssNote) {
                    if (\Illuminate\Support\Facades\Gate::allows('update', $ssNote)) {
                        $ssEditableNoteIds[] = (int) $ssNote->id;
                    }
                }

                $ssFulfilmentAvailable = \App\Services\OrderFulfilment::available();
                $ssFulfilmentRow = null;
                $ssFulfilmentStage = \App\Support\Orders\FulfilmentStage::NOT_STARTED;
                $ssFulfilmentTargets = [];
                $ssFulfilmentWarehouses = [];

                if ($ssFulfilmentAvailable && $ssOrderModel !== null) {
                    $ssFulfilment = app(\App\Services\OrderFulfilment::class);

                    $ssFulfilmentRow = $ssFulfilment->rowFor($ssOrderModel->store_id, $ssOrderModel->id);
                    $ssFulfilmentStage = $ssFulfilment->stageFor($ssOrderModel->store_id, $ssOrderModel->id);

                    if (\Illuminate\Support\Facades\Gate::allows('updateStatus', $ssOrderModel)) {
                        $ssFulfilmentTargets = \App\Support\Orders\FulfilmentStage::targetsFrom(
                            $ssFulfilmentStage,
                            $ssOrderModel->delivered_status
                        );

                        /*
                         * THE MULTI-WAREHOUSE COORDINATION POINT ON THE SCREEN. Read through
                         * `WarehouseInventory::warehousesFor()` — that workstream's own
                         * store-scoped reader — so this page shows the same set its own screens do
                         * and cannot drift into a second idea of whose warehouses these are. Empty
                         * where the warehouse tables are not installed, and the picker is then not
                         * drawn at all.
                         */
                        $ssFulfilmentWarehouses = \App\Services\WarehouseInventory::warehousesFor(
                            (int) $ssOrderModel->store_id
                        );
                    }
                }

                /*
                 * `INV-008` — THE RECORDED SHIPMENTS, WHAT IS STILL TO SHIP, AND THE RECONCILIATION.
                 *
                 * Owner ruling 2026-12-05: *"Approve implementing proper recorded shipments with an
                 * independent shipment data model. [...] Derive or reconcile order-level fulfilment
                 * status from authoritative shipment transitions so the two cannot silently
                 * disagree."*
                 *
                 * **THE ORDER-LEVEL SHIPPING STATE IN `$ssShipping['fulfilment']` IS DERIVED ON THIS
                 * READ AND IS STORED NOWHERE**, which is the strongest available reading of that
                 * clause: there is no second representation, so a disagreement is not a state the
                 * schema can hold. `$ssShipping['reconciliation']` is the OTHER pair — this record
                 * against `orders.delivered_status`, which nine other doors write — and the card
                 * PRINTS the verdict rather than repairing it, because choosing which side is
                 * authoritative is open question `H4` and the owner's.
                 *
                 * THE STORE COMES FROM THE ORDER, never from `getCurrentStore()`, for the reason
                 * `$ssFulfilmentTargets` records above: the platform operator legitimately opens
                 * another store's order, so scoping this read to the caller would show that
                 * principal an empty dispatch record for an order with parcels out.
                 *
                 * AUTHORIZATION IS ASKED SEPARATELY AND IS THE CALLER'S QUESTION, exactly as
                 * `$ssCanReplaceOrder` and `$ssFulfilmentTargets`: a merchant who may not change this
                 * order's state must see no control whatever the order's state. `OrderShipmentController`
                 * re-checks it; this is an affordance, never the control.
                 *
                 * THE PER-PARCEL TARGETS ARE COMPUTED HERE AND NOT IN BLADE, from
                 * `ShipmentState::targetsFrom()` — the door's own `refusalFor()` asked in a loop — so
                 * the screen cannot offer a move the door declines. `P4-F033` found that exact defect
                 * on this page, and the loop is bounded by one order's parcels and costs no query.
                 *
                 * Two queries for the whole card, and they are the same two the door takes, so a
                 * list screen never pays for this: it is not included there.
                 */
                $ssShipping = app(\App\Services\OrderShipments::class)
                    ->remainingFor($ssOrderModel->store_id ?? null, $ssOrderModel->id ?? null);
                $ssShipments = [];
                $ssShipmentTargets = [];
                $ssShipmentWarehouses = [];
                $ssCanShip = false;

                if ($ssOrderModel !== null && ! empty($ssShipping['available'])) {
                    $ssShipments = app(\App\Services\OrderShipments::class)
                        ->forOrder($ssOrderModel->store_id, $ssOrderModel->id);

                    $ssCanShip = \Illuminate\Support\Facades\Gate::allows('updateStatus', $ssOrderModel);

                    if ($ssCanShip) {
                        foreach ($ssShipments as $ssShipmentRow) {
                            $ssShipmentTargets[(int) $ssShipmentRow->id] =
                                \App\Support\Orders\ShipmentState::targetsFrom($ssShipmentRow->state ?? null);
                        }

                        /*
                         * ITS OWN VARIABLE AND NOT `$ssFulfilmentWarehouses`, which is a coupling
                         * worth avoiding rather than a duplication: that one is populated only when
                         * `OrderFulfilment::available()` is true, so reusing it would hide the
                         * shipment card's warehouse picker on an installation that ran THIS
                         * migration and not `ORD-008`'s. The two dimensions are independent and the
                         * screen has to stay independent of which of them is installed.
                         */
                        $ssShipmentWarehouses = \App\Services\WarehouseInventory::warehousesFor(
                            (int) $ssOrderModel->store_id
                        );
                    }
                }

                /*
                 * `P04-COD-01` -- WHAT THE CASH-COLLECTION CARD NEEDS, AND WHY EACH VALUE IS A
                 * SEPARATE QUESTION RATHER THAN ONE FLAG.
                 *
                 * The owner's authorisation of 2026-12-04 requires that *"recording and settlement
                 * must become available coherently"*. Once `cod_collection_events` existed the
                 * `payment_status` door began refusing `Paid` on a COD order with no authoritative
                 * collection -- and nothing in `resources/views/` posted to the door that satisfies
                 * it. These five values are what let the screen offer that door; the card decides
                 * nothing and re-derives nothing.
                 *
                 * FOUR SEPARATE FACTS, because collapsing any two of them makes the card lie:
                 *
                 *   - `$ssCodApplies`    -- is there cash to collect at all. A card-paid order must
                 *                           draw no card.
                 *   - `$ssCodMechanism`  -- can this installation hold a collection event. "The
                 *                           platform cannot accept one" and "the merchant has not
                 *                           recorded one" are opposite facts.
                 *   - `$ssCodMayRecord`  -- may THIS reader record one. An affordance, never the
                 *                           control: `CodCollectionController` and
                 *                           `OrderPolicy::recordCashCollection()` re-ask it.
                 *   - `$ssCodCollection` -- is one already recorded. `order_id` is UNIQUE on that
                 *                           table, so offering the form again would be a control
                 *                           that can only refuse, which is the `P4-F033` defect
                 *                           found on this very screen.
                 *
                 * THE STORE COMES FROM THE ORDER, never from `getCurrentStore()` -- the same
                 * position `$ssShipping` and `$ssFulfilmentTargets` take above, and for the same
                 * reason: the platform operator legitimately opens another store's order, so
                 * scoping the READ to the caller would show them an empty card for an order that
                 * has a collection. `verifiedCollectionFor()` carries the `store_id` predicate
                 * itself, from the order's own row. Authorization is the separate question above.
                 *
                 * THE REFUSAL SENTENCE IS THE DOOR'S OWN, asked with the status the merchant would
                 * be reaching for, so the card cannot invent a reason or go stale against the rule.
                 */
                $ssCodApplies = $ssOrderModel !== null
                    && app(\App\Services\PaymentVerificationService::class)
                        ->isCashOnDelivery($ssOrderModel->payment_type ?? null);

                $ssCodMechanism = \App\Services\CodSettlementRule::mechanismIsAvailable();
                $ssCodMayRecord = false;
                $ssCodCollection = null;
                $ssCodSettlementRefusal = null;
                $ssCodCollectorTypes = \App\Services\CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES;
                $ssCodAmountDue = null;

                if ($ssCodApplies && $ssCodMechanism) {
                    $ssCodMayRecord = \Illuminate\Support\Facades\Gate::allows(
                        'recordCashCollection',
                        $ssOrderModel
                    );

                    $ssCodCollection = app(\App\Services\CodCollectionService::class)
                        ->verifiedCollectionFor($ssOrderModel);

                    $ssCodSettlementRefusal = \App\Services\CodSettlementRule::refusalForAssertedSettlement(
                        $ssOrderModel,
                        \App\Services\PaymentVerificationService::STATUS_PAID
                    );

                    /*
                     * THE AMOUNT THE RULE WILL COMPARE AGAINST, formatted to the money scale the
                     * event column really uses (`decimal(15,2)`), so the prefilled value cannot
                     * itself be the thing that fails the 0.005 tolerance. It is a convenience and
                     * never the check: `PaymentVerificationService::codMayBeSettled()` compares the
                     * recorded amount with `orders.final_price` whatever this field held.
                     */
                    $ssCodAmountDue = number_format((float) ($ssOrderModel->final_price ?? 0), 2, '.', '');
                }

                return view('order.view', compact(
                    'order', 'store', 'order_notes', 'deliveryboys', 'orderSource', 'ssCanReplaceOrder',
                    'ssFulfilmentAvailable', 'ssFulfilmentRow', 'ssFulfilmentStage',
                    'ssFulfilmentTargets', 'ssFulfilmentWarehouses',
                    'ssExchanges', 'ssExchangeProductNames', 'ssExchangeRequests',
                    'ssExchangeMayCollect',
                    'ssShipping', 'ssShipments', 'ssShipmentTargets', 'ssShipmentWarehouses', 'ssCanShip',
                    'ssDeliveryEditOffered', 'ssDeliveryEditValues', 'ssEditableNoteIds',
                    'ssCodApplies', 'ssCodMechanism', 'ssCodMayRecord', 'ssCodCollection',
                    'ssCodSettlementRefusal', 'ssCodCollectorTypes', 'ssCodAmountDue'
                ));
            } catch (DecryptException $e) {
                return redirect()->back()->with('error', __('Something was wrong.'));
            } catch (\Exception $e) {
                return redirect()->back()->with('error', __('Something was wrong.'));
            }
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * P2-04-5. THE AUTHORIZED QUICK PREVIEW -- a read-only fragment for the side panel.
     *
     * WHY A NEW URI NEEDS A NEW GUARD ENTRY, EXPLICITLY. `OrderDocumentAccessGuard` keys on
     * `$route->uri()`, not on the controller action, which is deliberate (its docblock: "a second
     * uri on a guarded handler is NOT guarded by implication"). So this route is listed in that
     * guard's TARGETS map in the same change, and `order_preview` is added to the document-method
     * list `OrderDocumentRouteResolutionTest`'s census scans -- otherwise the census would be
     * keyed on a spelling that does not include this one, which is the exact way four earlier
     * censuses in this project missed what they claimed to cover.
     *
     * THE ID IS RAW, NOT ENCRYPTED, AND THAT IS THE HONEST CHOICE. `APP_KEY` is in git history
     * and is not being rotated (owner decision D7), so `Crypt::encrypt($id)` in a URL is an
     * ENCODING, not a control -- the ciphertext is forgeable for any id. Shipping a new surface
     * with an encrypted id would imply a protection that does not exist. Authorization is the
     * guard plus the two checks below, and the guard already accepts either form.
     *
     * DEFENCE IN DEPTH, not duplication. The middleware is the control; these checks mean the
     * handler is still safe if the route is ever re-declared outside the `web` group (which is
     * how `Authenticate` silently vanished from an order document route once already -- see
     * OrderDocumentAccessGuard's docblock on AutomaticOrderPrinting:31).
     */
    public function order_preview(Request $request, $id)
    {
        if (! $this->mayUseOrderScreen('Show Order')) {
            return response()->json(['message' => __('Permission denied.')], 403);
        }

        $orderId = filter_var($id, FILTER_VALIDATE_INT);

        // `filter_var`, not `is_numeric`: is_numeric accepts '5.9' and rejects '5abc', while
        // MySQL coerces '5abc' to row 5 in a `WHERE id = ?` comparison.
        if ($orderId === false || $orderId <= 0) {
            return response()->json(['message' => __('Order Not Found.')], 404);
        }

        $user = auth()->user();
        $order = Order::find($orderId);

        if ($order === null) {
            return response()->json(['message' => __('Order Not Found.')], 404);
        }

        /*
         * THE OWNERSHIP TEST, DERIVED FROM THE PRINCIPAL AND NEVER FROM REQUEST INPUT.
         * `Order` is not in config/tenancy.php's `scoped_models` and registers no `StoreScope`,
         * so `Order::find()` above reaches every tenant's orders -- the global scope contributes
         * nothing here for any principal. `getCurrentStore($user->id)` takes the id explicitly
         * because the no-argument form reads the MUTABLE default guard.
         *
         * Operator first, which is this codebase's rule: Laratrust has no super-admin bypass.
         */
        if (! \App\Policies\UserPolicy::isOperator($user)) {
            $currentStore = getCurrentStore($user->id);

            // Fail closed on either side being absent. An order with a NULL store_id is
            // invisible to every store predicate in the application and must not become visible
            // here.
            if (empty($currentStore) || $order->store_id === null
                || (int) $order->store_id !== (int) $currentStore) {
                return response()->json(['message' => __('Order Not Found.')], 404);
            }
        }

        $detail = Order::order_detail($orderId);

        if (! empty($detail['message'])) {
            return response()->json(['message' => __('Order Not Found.')], 404);
        }

        return response()->view('order.partials.preview', [
            'order' => $detail,
            'orderModel' => $order,
        ]);
    }

    public function applycoupon(Request $request, $slug)
    {
        $store = getStore($slug);
        // P01-SEC-14 C4: portable exact-code match. See Coupon::findByExactCode.
        $coupon = Coupon::findByExactCode(
            $request->coupon_code,
            fn ($query) => $query->where('store_id', $store->id)
        );
        $param = [
            'slug' => $slug,
            'store_id' => $store->id,
            'coupon' => $coupon,
        ];

        $request->merge($param);
        $api = new ApiController();

        $apply_coupon = $api->apply_coupon($request, $slug);
        $coupon = $apply_coupon->getData();
        return response()->json($coupon);
    }

    public function paymentlist(Request $request, $slug)
    {
        $store = getStore($slug);
        if (!$store) {
            $return['html_data'] = null;
            $return['message'] = __('Store not found.');
            return response()->json($return);
        }
        
        $param = [
            'customer_id' => !empty(\Auth::guard('customers')->user()) ? \Auth::guard('customers')->user()->id : 0,
            'slug' => $slug,
            'store_id' => $store->id,
        ];
        $request->merge($param);
        $api = new ApiController();

        $payment_list_data = $api->payment_list($request, $slug);
        $payment_list = $payment_list_data->getData();
        $return['html_data'] = view('front_end.sections.payment_list', compact('slug', 'payment_list'))->render();
        return response()->json($return);
    }

    /**
     * The order ids this SESSION placed through the WhatsApp/Telegram checkout, as a clean list of
     * positive integers. The session value is attacker-influenced only through their own session,
     * but it is still parsed defensively: a non-array, a nested array, `true`, `'*'` and `null`
     * entries are all dropped rather than trusted.
     *
     * @return list<int>
     */
    /**
     * P1-ORD-13: one definition of "this session placed that order", in
     * App\Services\OrderCompleteBinding. This method was that definition's only copy while the
     * mechanism served one handler; ten gateway returns use it now.
     */
    private function orderCompleteBoundIds(): array
    {
        return \App\Services\OrderCompleteBinding::bound();
    }

    /**
     * The ONE order in this store that carries this number -- null when there is none, and null when
     * there is MORE THAN ONE.
     *
     * `product_order_id` is not unique: a guest order is `'0' . date('YmdHis')`, a dozen writers do
     * the same, and the column has no index. Two orders placed in one store in one second therefore
     * share it, and `first()` returned the lowest id -- so a visitor who placed their own order a
     * second after a victim's was shown the VICTIM'S order and a minted link to it (review lens B,
     * F1). An ambiguous number is refused rather than guessed between two people's orders. The real
     * fix is to carry the primary key in the flash (P1-ORD-13).
     */
    private function soleStoreOrderByNumber($store, $number): ?Order
    {
        $matches = Order::where('product_order_id', $number)
            ->where('store_id', $store->id)
            ->limit(2)
            ->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    public function orderComplete(Request $request)
    {
        $store = getStore($request->route('storeSlug'));
        if (!$store) {
            abort(404);
        }
        
        // P1-ORD-08. WHO MAY SEE WHICH ORDER ON THE ANONYMOUS THANK-YOU PAGE.
        //
        // This route is anonymous by design -- it is where a guest lands after paying -- so the
        // proof of ownership has to be something a guest can hold. There are exactly three, and the
        // fourth way this handler used to find an order was an unauthenticated enumerator:
        //
        //   1. `data`            flashed by every gateway return handler (->with('data', $poid)).
        //   2. `khalti_order_id` set by the Khalti flow.
        //      Both are set SERVER-SIDE for the buyer's own session. Both now carry the store
        //      predicate: `product_order_id` is a bare timestamp, so two stores can hold the same
        //      value in the same second and the lookup returned whichever row came first.
        //   3. `data[order_id]`  the WhatsApp/Telegram redirect, whose blade forwards the success
        //      payload's PRIMARY KEY as a query string. That is request input, and a sequential
        //      integer typed into a URL disclosed any order to a visitor who never placed it --
        //      MEASURED, P1-SEC-03 round 2, including its number and a minted link to the full
        //      order. It is honoured ONLY for an id this session placed: PaymentController::
        //      whatsapp() records it under `order_complete_ids`. A session id is random and held on
        //      the server, so unlike a Crypt::encrypt() token it is not forgeable with the leaked
        //      APP_KEY.
        //   4. `responce[data][order_id]` -- REMOVED. It has no producer anywhere in resources/,
        //      themes/ or public/ (the grep hits are server-side `$responce` variables), so it was
        //      dead for legitimate use and live only for an attacker.
        //
        // A store predicate on its own would not have been a fix: the slug is public, so an
        // attacker simply addresses the victim's own store, where the order's store matches.
        //
        // PRECEDENCE IS THE ORIGINAL'S: the flashed `data` first, then a request id, then Khalti. The
        // request id outranked Khalti before, and it must still -- a buyer with a stale
        // `khalti_order_id` who then checks out through WhatsApp has to be shown the order they just
        // placed, not the one from last week.
        $order = null;
        $flashed = session('data');
        $requested = $request->input('data.order_id');
        $khalti = Session::get('khalti_order_id');

        /*
         * P1-ORD-13. THE SESSION'S OWN ORDER IDS COME FIRST, AHEAD OF THE FLASHED NUMBER.
         *
         * `product_order_id` is not an identifier: it is `'0' . date('YmdHis')` for a guest, with no
         * index and no uniqueness, so two orders placed in one store in one second share it.
         * Resolving the flashed NUMBER therefore had two possible answers and both were wrong --
         * `first()` showed one buyer the other's order (measured, P8), and P1-ORD-08's refusal sent
         * BOTH buyers back to the landing page having just paid.
         *
         * Every gateway return now records the order's PRIMARY KEY against the session that placed
         * it (OrderCompleteBinding::remember, ten sites), so the collision resolves correctly for
         * each buyer instead of being guessed or refused. The ids are matched against the flashed
         * number's own store, so a bound id from another store cannot be shown here.
         *
         * The number lookup is KEPT as the fallback, for a session whose binding is missing -- an
         * older session, a cookie-less client, or a handler not yet reached. It still refuses an
         * ambiguous number rather than guessing.
         */
        $boundHere = Order::whereIn('id', $this->orderCompleteBoundIds() ?: [0])
            ->where('store_id', $store->id)
            ->orderByDesc('id')
            ->get();

        if ($flashed && is_scalar($flashed)) {
            $order = $boundHere->firstWhere('product_order_id', (string) $flashed)
                ?? $this->soleStoreOrderByNumber($store, $flashed);
        } elseif ($boundHere->isNotEmpty() && ! $request->has('data.order_id') && ! ($khalti && is_scalar($khalti))) {
            /*
             * Nothing flashed and nothing ASKED FOR: the most recent order this session placed in
             * this store is the one it just paid for.
             *
             * `$request->has(...)` and not `! is_scalar($requested)`, which is what the first draft
             * of this branch tested and what
             * test_odd_shapes_of_the_request_id_are_not_coerced_into_a_match caught: an ARRAY
             * `data[order_id]` is not scalar either, so a malformed request id fell into this limb
             * and was answered with the session's most recent order instead of being refused. No
             * disclosure -- the session really did place it -- but a malformed identifier must be
             * refused rather than reinterpreted, which is the whole point of that test.
             */
            $order = $boundHere->first();
        } elseif (is_scalar($requested) && in_array(filter_var($requested, FILTER_VALIDATE_INT), $this->orderCompleteBoundIds(), true)) {
            $order = Order::where('id', (int) $requested)
                ->where('store_id', $store->id)
                ->first();
        } elseif ($khalti && is_scalar($khalti)) {
            /*
             * Same precedence as the flashed limb above, for the same reason: `khalti_order_id` is a
             * NUMBER two same-second orders in one store share. Khalti now binds the primary key as
             * well (KhaltiPaymnetController), so the collision resolves per buyer; the number lookup
             * stays as the fallback for a session placed before that, and still refuses an ambiguous
             * number rather than guessing.
             */
            $order = $boundHere->firstWhere('product_order_id', (string) $khalti)
                ?? $this->soleStoreOrderByNumber($store, $khalti);
        }

        if (isset($order) && !empty($order)) {
            $storeUrl = getFrontThemeUrl($store);
            $url = $storeUrl.'/' . $store->slug . '/order/' . \Illuminate\Support\Facades\Crypt::encrypt($order->id ?? '');
            return view('front_end.pages.order-complete', compact('url', 'order'));
        } else {
            return redirect()->route('landing_page', $store->slug);
        }
    }

    public function shippinglabel(Request $request, $id)
    {
        try {
            $id = crypt::decrypt($id);
            $order = Order::order_detail($id);
            $settings = Utility::Setting();

            // P1-SEC-11. The "FROM" block is THE ORDER'S STORE's address. Utility::Setting() resolves the viewer's tenant and CURRENT store and,
            // when that store has no rows of its own, falls back to every row of user id 1 across ALL stores (last row wins) -- so a label for
            // merchant A's order printed the address of whichever store the platform user configured last (EXECUTED:
            // ShippingLabelStoreSettingsTest). Read the five address names for the order's own store; a store with none prints an empty block,
            // never another store's.
            // Read the rows directly: Utility::GetValueByName() falls back to the same Utility::Setting() when the store has no row.
            $orderStore = (int) Order::where('id', $id)->value('store_id');
            $addressNames = ['store_address', 'store_city', 'store_state', 'store_zipcode', 'store_country'];
            $ownRows = $orderStore > 0
                ? \Illuminate\Support\Facades\DB::table('settings')->where('store_id', $orderStore)->whereIn('name', $addressNames)->orderBy('id')->pluck('value', 'name')->all()
                : [];
            foreach ($addressNames as $addressName) {
                $settings[$addressName] = (string) ($ownRows[$addressName] ?? '');
            }

            $product = [];
            $products = [];
            foreach ($order['product'] as $product_item) {
                if ($product_item['variant_id'] == '0')
                    $product[] = Product::where('id', $product_item)->pluck('product_weight', 'id')->first();
                else {
                    $products[] = ProductVariant::where('id', $product_item['variant_id'])->pluck('weight', 'id')->first();
                }
            }
            $newArray = [];

            foreach ($product as $key => $value) {
                $newArray[$key] = intval($value);
            }
            $product = array_merge($newArray, $products);
            $product_sum = array_sum($product);



            if (!empty($order['message'])) {
                return redirect()->back()->with('error', __('Order Not Found.'));
            }
            /*
             * P1-SEC-11 criterion 4, and criterion 1's remainder. The document is printed FOR AN ORDER, so
             * every setting it renders belongs to that order's store -- which criterion 1 established for
             * the five address names above and not for the other two things this view reads:
             *
             *   * `invoice_logo`, which the view fetched as `GetValueByName('invoice_logo')` with NO store
             *     id. That resolves `getCurrentStore()`, the VIEWER's store, so the platform operator
             *     printing a merchant's label got the OPERATOR's logo on it.
             *   * `SITE_RTL`, which the view did not read at all: its `<html>` was a hardcoded
             *     `lang="en"` with no `dir`, so the block of `html[dir="rtl"]` rules at the bottom of its
             *     stylesheet could never match and an Arabic store's label was always laid out
             *     left-to-right. That is criterion 4.
             *
             * Both are resolved HERE, from the order's own store, rather than in the view.
             */
            $documentLocale = \App\Services\DocumentDirection::localeFor($orderStore);
            $documentRtl = \App\Services\DocumentDirection::isRtl($orderStore);
            $invoice_logo = \App\Services\DocumentDirection::invoiceLogoFor($orderStore);

            return view('order.shippinglabel', compact('order', 'product_sum', 'settings', 'documentLocale', 'documentRtl', 'invoice_logo'));
        } catch (DecryptException $e) {
            return redirect()->back()->with('error', __('Something was wrong.'));
        }
    }

    public function order_receipt($id)
    {
        try {
            $id = Crypt::decrypt($id);
            $order = Order::order_detail($id);

            if (!empty($order['message'])) {
                return redirect()->back()->with('error', __('Order Not Found.'));
            }

            // P1-SEC-11 criteria 1 and 4 -- see the shipping label above for the full argument. Same two
            // reads, same two defects, resolved from the order's own store.
            $orderStore = (int) Order::where('id', $id)->value('store_id');
            $documentLocale = \App\Services\DocumentDirection::localeFor($orderStore);
            $documentRtl = \App\Services\DocumentDirection::isRtl($orderStore);
            $invoice_logo = \App\Services\DocumentDirection::invoiceLogoFor($orderStore);

            return view('order.receipt', compact('order', 'documentLocale', 'documentRtl', 'invoice_logo'));
        } catch (DecryptException $e) {
            return redirect()->back()->with('error', __('Something was wrong.'));
        } catch (\Exception $e) {
            /*
             * P2.5 -- THE CATCH-ALL NOW SAYS WHAT IT CAUGHT, and finding that out is the whole
             * reason for this change.
             *
             * `catch (\Exception)` returning a generic "Something was wrong." is indistinguishable
             * from a forged id, a missing order and a broken view. Driving this route in the
             * capture harness produced a redirect to /dashboard in all four combinations, and it
             * cost a long diagnosis to establish what was NOT wrong: the token decrypts
             * (measured, `Crypt::decrypt` -> '1'), the order resolves (`order_detail` returns no
             * `message`), the view renders (8,314 bytes, rendered directly with the same four
             * variables), and a browser navigating to the same URL with the same session gets
             * HTTP 200. Every one of those checks was needed only because the handler threw the
             * reason away.
             *
             * `redirect()->back()` is NOT changed -- the merchant still gets the same page and the
             * same message, and a stack trace is never shown to them. Only the log gains the
             * class, message and location. A caught exception that leaves no trace is a defect in
             * its own right, and this one is on a document a merchant prints for a customer.
             *
             * WHERE THIS LINE CAN TRAVEL, because the default channel is not only a local file.
             * `config/logging.php:55` makes `stack` = `['single', 'larabug']`, and larabug has an
             * off-site leg. It is closed by a CONTROL rather than being absent:
             * `AppServiceProvider:30` rebinds the singleton to `App\Services\ScrubbedLaraBug`,
             * whose `mayReportOutbound()` requires both a configured account and
             * `larabug.outbound_enabled`, which defaults to false (owner decision P1-SEC-14). So
             * there is no egress today, and whoever one day sets `LARABUG_OUTBOUND_ENABLED=true`
             * changes the destination of this line too.
             *
             * WHAT THE MESSAGE CAN CARRY, checked rather than assumed: every query inside the
             * `try` binds ids only (`Order::find`, `Order::where('id', ...)`, and inside
             * `order_detail()` reads keyed on id / order_id / customer_id / store_id), so a
             * QueryException's interpolated bindings are at worst an order id and a store id --
             * both already known to a caller whom `OrderDocumentAccessGuard` has authorised for
             * this order. No credential or email column is bound on this path, and the view is
             * rendered after the `return`, outside the `try`, so template data cannot reach here.
             */
            \Illuminate\Support\Facades\Log::warning('order receipt could not be rendered', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'at' => $e->getFile() . ':' . $e->getLine(),
            ]);

            return redirect()->back()->with('error', __('Something was wrong.'));
        }
    }

    /**
     * ORD-008 (GAP-185) — THE PICKING AND PACKING DOCUMENT, as a document.
     *
     * Plan text: `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md:287`,
     * section 04-C — «Picking وPacking والباركود والملصقات والفواتير». The label and the invoice
     * halves of that clause are `shippinglabel()` and `order_receipt()` above; this is the third.
     *
     * DERIVED EXACTLY AS `order_receipt()` DERIVES, LINE FOR LINE, and that is the point rather
     * than a convenience. This route reaches the same document WITHOUT the order screen around it,
     * so it must not become the one surface that resolves an order differently:
     *
     *   - the segment is `Crypt::decrypt()`ed, as the receipt's and the label's are;
     *   - `Order::order_detail($id)` is the only row read, and its own `message` key is the
     *     not-found branch;
     *   - the locale, direction and logo come from the ORDER's store through
     *     `App\Services\DocumentDirection`, never from `getCurrentStore()` — P1-SEC-11 criterion
     *     1 and 4, because the platform operator legitimately prints another store's document and
     *     `Utility::Setting()` would hand them their OWN logo and an `lang="en"` with no `dir`.
     *
     * NO OWNERSHIP QUESTION IS ASKED HERE, deliberately: `App\Http\Middleware\OrderDocumentAccessGuard`
     * owns that for every order document, keyed on the uri, so one rule covers them all and cannot
     * drift between them. This route is in its `TARGETS` map as of the same change that added the
     * route — the map is keyed on the URI, so resemblance to a guarded sibling guards nothing.
     * `OrderPackingListScreenTest` drives all three answers: the owning merchant (200 with the
     * lines), another store's order (403, which only the guard's `abort(403)` produces) and an id
     * naming no order (302, which only this handler produces). Those two statuses being different
     * is what makes "it was refused" mean the guard rather than a missing row.
     *
     * THE SLIP CARRIES NO MONEY. `App\Support\Orders\PackingSlip` builds its lines and the view
     * prints them; the priced document for an order is the receipt. That is the document's
     * definition, not a simplification, and it is why this needed no pricing decision.
     */
    public function order_packing_list($id)
    {
        try {
            $id = Crypt::decrypt($id);
            $order = Order::order_detail($id);

            if (!empty($order['message'])) {
                return redirect()->back()->with('error', __('Order Not Found.'));
            }

            $orderStore = (int) Order::where('id', $id)->value('store_id');
            $documentLocale = \App\Services\DocumentDirection::localeFor($orderStore);
            $documentRtl = \App\Services\DocumentDirection::isRtl($orderStore);
            $invoice_logo = \App\Services\DocumentDirection::invoiceLogoFor($orderStore);

            return view('order.packing-list', compact('order', 'documentLocale', 'documentRtl', 'invoice_logo'));
        } catch (DecryptException $e) {
            return redirect()->back()->with('error', __('Something was wrong.'));
        } catch (\Exception $e) {
            /* The same argument `order_receipt()`'s catch-all records: a caught exception that
               leaves no trace is a defect in its own right, and the bindings on this path are an
               order id and a store id, both already known to a caller the guard has authorised. */
            \Illuminate\Support\Facades\Log::warning('order packing list could not be rendered', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'at' => $e->getFile() . ':' . $e->getLine(),
            ]);

            return redirect()->back()->with('error', __('Something was wrong.'));
        }
    }

    public function order_return(Request $request)
    {
        /*
         * OWNERSHIP AND PERMISSION, WHICH THIS END OF THE WORKFLOW NEVER HAD. P1-INV-02 / S37-2.
         *
         * This method sat in the `auth` group and nothing else: three request fields went
         * straight into Order::product_return(), which resolves `Order::find($order_id)` on a
         * model that is NOT in config/tenancy.php's `scoped_models` and so reaches every tenant.
         * MEASURED by a prior session: a store-A merchant posting store B's order_id moved B's
         * variant stock 50 -> 59 and marked B's order returned, then 500'd AFTER the writes
         * landed.
         *
         * Its own sibling eighteen lines below, order_return_request(), already carries exactly
         * this check from GATE C. The two ends of one workflow diverged, and that divergence is
         * the whole defect.
         *
         * `updateStatus` is reused rather than inventing a permission name: OrderPolicy::allow
         * checks isPlatformAdmin BEFORE isAbleTo (so the operator is not locked out, since on a
         * from-source database no role holds 'Manage Order'), then requires the seeded
         * 'Manage Order', then sameStore. That is all three of this task's acceptance criteria in
         * one call.
         *
         * The null guard comes first because `authorize()` needs a model, and because
         * product_return() itself read `$Order->delivered_status` on the result of find() with no
         * check -- an absent id was a 500.
         */
        $order = Order::find($request->order_id);

        if (empty($order)) {
            return response()->json([
                'status' => 'error',
                'message' => __('Something was wrong.'),
            ]);
        }

        $this->authorize('updateStatus', $order);

        $data['product_id'] = $request->product_id;
        $data['variant_id'] = $request->variant_id;
        $data['order_id'] = $request->order_id;

        $responce = Order::product_return($data);
        if ($responce['status'] == 'success') {
            $return['status'] = 'success';
            $return['message'] = $responce['message'];
            return response()->json($return);
        } else {
            $return['status'] = 'error';
            $return['message'] = $responce['message'];
            return response()->json($return);
        }
    }

    /**
     * RET-002 — RECORD THE INSPECTED CONDITION OF ONE RETURNED LINE.
     *
     * The plan's 04-F clause is *"فحص حالة المنتج قبل إعادته للبيع"*. The gate that reads this is
     * `App\Services\ReturnInspection::blocksRestock()`, consulted by all three restock doors; this
     * is the door that writes the verdict, and without it the gate would be the F237 shape this
     * repository keeps re-finding — a mechanism recorded as DONE whose production callers never
     * existed, so a guard that read as working was inert for every real order.
     *
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * THE STORE COMES FROM THE ORDER, NOT FROM THE REQUEST
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * `$order->store_id` is the tenancy predicate the verdict is filed under. A `store_id` taken
     * from request input would not be a tenant check at all — it would only compare the caller's
     * own two values, which CLAUDE.md records as having produced four separate defects — and
     * `getCurrentStore()` would be wrong for the platform operator, who legitimately acts on
     * another store's order and whose own `current_store` names a different one (the P1-SEC-71
     * shape: edits stored in a folder no store's id is part of).
     *
     * **AUTHORISED EXACTLY AS THE SIBLING RETURN DOOR IS**, by `OrderPolicy::updateStatus`, which
     * tests `isPlatformAdmin` FIRST and only then `isAbleTo('Manage Order')` and store ownership —
     * the operator-first ordering CLAUDE.md requires, since `isAbleTo()` alone REFUSES the platform
     * operator. Recording the condition of a returned line is part of changing that order's return
     * state, so this is the existing ability for it and **no new permission is invented**.
     *
     * **THE LINE MUST BE ON THE ORDER.** A verdict against a product the order does not carry
     * would be inert (the gate is keyed on order + product + variant) but it would be junk filed
     * under a tenant, so it is refused and the reason is named. This is also what stops a verdict
     * being filed against another store's product id.
     *
     * It changes no stock, no money and no order total. It writes one row and one audit entry.
     */
    public function order_return_inspection(Request $request)
    {
        $order = Order::find($request->id);

        if (empty($order)) {
            return response()->json([
                'status' => 'error',
                'message' => __('Something was wrong.'),
            ], 404);
        }

        $this->authorize('updateStatus', $order);

        $verdict = (string) $request->verdict;

        if (! array_key_exists($verdict, \App\Services\ReturnInspection::VERDICTS)) {
            return response()->json([
                'status' => 'error',
                'message' => __('Choose a condition for the returned item.'),
            ], 422);
        }

        $productId = $request->product_id;
        $variantId = is_numeric($request->variant_id) && (int) $request->variant_id > 0
            ? (int) $request->variant_id
            : 0;

        if (! $this->orderCarriesLine($order, $productId, $variantId)) {
            return response()->json([
                'status' => 'error',
                'message' => __('That item is not on this order.'),
            ], 422);
        }

        $recorded = app(\App\Services\ReturnInspection::class)->record(
            $order->store_id,
            $order->id,
            $productId,
            $variantId,
            $verdict,
            auth()->id(),
            $request->units,
            $request->notes
        );

        if (! $recorded) {
            /* `record()` has already logged why. The merchant is told nothing was stored rather
               than being shown a verdict that does not exist — telling them their inspection was
               recorded when it was not is how damaged goods reach a shopper. */
            return response()->json([
                'status' => 'error',
                'message' => __('The condition could not be recorded. Nothing was changed.'),
            ], 500);
        }

        try {
            \App\Models\AuditLog::record('order.return_inspection', $order, [], [
                'order_id' => (int) $order->id,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'verdict' => $verdict,
                'resellable' => \App\Services\ReturnInspection::VERDICTS[$verdict],
            ]);
        } catch (\Throwable $e) {
            Log::error('A return inspection could not be attributed; the verdict itself stands', [
                'order_id' => $order->id ?? null,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'verdict' => $verdict,
            'resellable' => \App\Services\ReturnInspection::VERDICTS[$verdict],
            'message' => \App\Services\ReturnInspection::VERDICTS[$verdict]
                ? __('Condition recorded. This item can go back on sale.')
                : __('Condition recorded. This item will not be returned to sale.'),
        ]);
    }

    /**
     * `ORD-008` — MOVE ONE ORDER THROUGH THE PICKED AND PACKED FULFILMENT STAGES.
     *
     * The owner approved *"Add stages, additively"* on 2026-11-29 and ended the decision with *"Do
     * not close ORD-008 merely because the new status values exist"*. This is the workflow half: the
     * production caller of {@see \App\Services\OrderFulfilment}, without which the stage would be
     * the **F237 shape this repository keeps re-finding** — a mechanism recorded as DONE whose
     * production callers never existed.
     *
     * ──────────────────────────────────────────────────────────────────────────────────────────
     * IT WRITES NO COLUMN OF `orders`, AND THAT IS THE WHOLE COMPATIBILITY ARGUMENT
     * ──────────────────────────────────────────────────────────────────────────────────────────
     *
     * `orders.delivered_status` is read (to ask whether the order is settled) and never written, so
     * the shipped Flutter admin app — which reads the INTEGER and renders
     * `'status_unrecognised'.tr` for anything outside 0..8 — sees exactly the value it would have
     * seen had this feature never shipped. The response says so explicitly in `order_status` and
     * `order_status_key`, because a screen that moved a stage and reported nothing about the order
     * status is how the two representations get confused for each other.
     *
     * ──────────────────────────────────────────────────────────────────────────────────────────
     * THE SAME ABILITY ITS SIBLING DOORS USE. IT INVENTS NO PERMISSION.
     * ──────────────────────────────────────────────────────────────────────────────────────────
     *
     * `$this->authorize('updateStatus', $order)` — `OrderPolicy::updateStatus`, which is operator
     * FIRST (there is no super-admin bypass here and `isAbleTo()` alone refuses the platform
     * operator), then `Manage Order`, then the order's own store. `order_return_inspection()` above
     * is gated the same way for the same reason: a NEW permission name would be a row no role
     * holds, and the skill records that gating on one is a permanent 403.
     *
     * **OWNERSHIP IS THE POLICY'S `sameStore()` LIMB AND NOTHING ELSE SUPPLIES IT.** `Order` is not
     * in `config/tenancy.php`'s `scoped_models`, so `Order::find()` below reaches every tenant's
     * orders; the policy is the only control on the row, and the store the stage is filed under is
     * taken from `$order->store_id` AFTER the policy has admitted it — never from request input,
     * which would only compare the caller's own two values.
     *
     * ──────────────────────────────────────────────────────────────────────────────────────────
     * EVERY REFUSAL CARRIES ITS OWN REASON
     * ──────────────────────────────────────────────────────────────────────────────────────────
     *
     *     404  only the missing row
     *     403  only `OrderPolicy` (as an `AuthorizationException`)
     *     422  only `FulfilmentStage`, and the SENTENCE says which of its four rules refused
     *     503  only an environment where the migration has not been run
     *     500  only a write that was attempted and did not land
     *
     * CLAUDE.md: *a refusal asserted without its reason* is satisfied by a crash, by an earlier
     * rule, or by a gate that refuses everything — so `Ord008FulfilmentStageDoorTest` keys each
     * hostile case on the sentence rather than on the status.
     *
     * **THE OUTCOME IS VERIFIED BY RE-READING THE STORE OF RECORD, not by trusting the writer's
     * boolean.** `clear()` answers false when it deleted nothing, which is also true of a row that
     * had already gone — so a merchant would have been shown a 500 for a state that was in fact
     * correct. The post-state read is the authority, and it goes through the raw table, so no
     * `Cachable` model can serve a pre-write row to the very screen this redirects back to.
     */
    public function order_fulfilment_stage(Request $request)
    {
        $order = Order::find($request->id);

        if (empty($order)) {
            return response()->json([
                'status' => 'error',
                'message' => __('Something was wrong.'),
            ], 404);
        }

        $this->authorize('updateStatus', $order);

        if (! \App\Services\OrderFulfilment::available()) {
            /*
             * THE MIGRATION IS DEVELOPMENT-AND-TEST ONLY UNTIL AN OWNER AUTHORISES IT, so this is
             * the honest answer in production rather than a 500 from a missing table. Nothing else
             * about the order screen depends on it.
             */
            return response()->json([
                'status' => 'error',
                'message' => __('Fulfilment stages are not available on this installation yet.'),
            ], 503);
        }

        $fulfilment = app(\App\Services\OrderFulfilment::class);

        $from = $fulfilment->stageFor($order->store_id, $order->id);
        $to = $request->stage;

        /*
         * THE RAW COLUMN VALUE, NEVER A `(int)` CAST. `FulfilmentStateMachine::stateOf()`'s
         * docblock records that casting changes what a `'-'` row may do — `(int) '-'` is 0 while
         * `'-' == 0` is false under PHP 8 — and `FulfilmentStage` delegates the reading to it.
         */
        $refusal = \App\Support\Orders\FulfilmentStage::refusalFor($from, $to, $order->delivered_status);

        if ($refusal !== null) {
            return response()->json([
                'status' => 'error',
                'stage' => $from,
                'message' => $refusal,
            ], 422);
        }

        if ($to === \App\Support\Orders\FulfilmentStage::NOT_STARTED) {
            $fulfilment->clear($order->store_id, $order->id);
        } else {
            $fulfilment->record(
                $order->store_id,
                $order->id,
                $to,
                auth()->id(),
                $request->warehouse_id
            );
        }

        $landed = $fulfilment->stageFor($order->store_id, $order->id);

        if ($landed !== $to) {
            /*
             * The service has already logged why. The merchant is told nothing was stored rather
             * than being shown a stage the record does not hold — telling them a parcel is packed
             * when the record says otherwise is how an unpacked parcel reaches a courier.
             */
            return response()->json([
                'status' => 'error',
                'stage' => $landed,
                'message' => __('The fulfilment stage could not be recorded. Nothing was changed.'),
            ], 500);
        }

        try {
            \App\Models\AuditLog::record(
                'order.fulfilment_stage',
                $order,
                ['stage' => $from],
                [
                    'stage' => $to,
                    'order_id' => (int) $order->id,
                    'store_id' => (int) $order->store_id,
                    'delivered_status_unchanged' => $order->delivered_status,
                ]
            );
        } catch (\Throwable $e) {
            Log::error('An order fulfilment stage change could not be attributed; the stage itself stands', [
                'order_id' => $order->id ?? null,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'stage' => $to,
            'stage_label' => \App\Support\Orders\FulfilmentStage::label($to),

            /*
             * SAID OUT LOUD: the order status did not move. Taken from the row this handler read
             * and never re-queried, because nothing between here and there writes it.
             */
            'order_status' => $order->delivered_status,
            'order_status_key' => \App\Support\Api\OrderStatusContract::key(
                $order->delivered_status === null ? null : (int) $order->delivered_status
            ),
            'message' => __('Fulfilment stage updated.'),
        ]);
    }

    /**
     * Is `(product_id, variant_id)` really a line of this order?
     *
     * Read from the order's own `product_json`, the same place every return door resolves lines
     * from, with `variant_id` collapsed to 0 for a simple product — the spelling
     * `restoreReturnedStock()` and `Order::performProductReturn()` already use.
     */
    /**
     * `RET-003` / `RET-004` — RECORD AN EXCHANGE AGAINST A DELIVERED ORDER.
     *
     * The owner's `J41` of 2026-12-02: *"Implement exchanges as auditable operations linked to the
     * original delivered order. Do not reopen the delivered order. Use the actual original
     * refundable amount and the explicitly quoted replacement price. Any difference must be
     * collected or refunded through approved financial rails. No fabricated settlement or double
     * inventory movement."*
     *
     * **THIS HANDLER DECIDES NOTHING.** Every rule lives in `App\Services\OrderExchange`, which is
     * also where the authorisation is asked a second time — the service is a public static method
     * the whole application can reach, and `OrderReplacement` records why a gate on a door is not a
     * gate on an operation. This method resolves the order, hands the request through and translates
     * the service's named state into a status code.
     *
     * **WITHOUT IT THE SERVICE WOULD BE THE `F237` SHAPE this repository keeps re-finding** — a
     * mechanism recorded as DONE whose production callers never existed, so a guard that read as
     * working was inert for every real order.
     *
     * ──────────────────────────────────────────────────────────────────────────────────────────
     * THE STORE COMES FROM THE ORDER, NEVER FROM THE REQUEST
     * ──────────────────────────────────────────────────────────────────────────────────────────
     *
     * `Order::find()` has no tenant predicate — `Order` is absent from `config/tenancy.php`'s
     * `scoped_models` — so the ownership question is `OrderPolicy::updateStatus`'s, which is
     * operator-FIRST (there is no super-admin bypass here and `isAbleTo()` alone refuses the
     * platform operator) and then the order's own store. The service then derives the store from
     * `$order->store_id` and validates the replacement product against it: a `store_id` from request
     * input would only compare the caller's own two values.
     *
     * The same ability as its two sibling doors above, so **no permission is invented**: an exchange
     * against a delivered order is a change to that order's commercial state, and a new permission
     * name would be a row no role holds — a permanent 403.
     *
     * ──────────────────────────────────────────────────────────────────────────────────────────
     * IT WRITES NO COLUMN OF `orders`, WHICH IS THE RULING'S SECOND CLAUSE
     * ──────────────────────────────────────────────────────────────────────────────────────────
     *
     * Not even `updated_at`. The Flutter admin app reads `delivered_status` as an integer and
     * renders `'status_unrecognised'.tr` outside 0..8; after an exchange it sees exactly the value
     * it would have seen had this feature never shipped.
     */
    public function order_exchange(Request $request)
    {
        $order = Order::find($request->id);

        if (empty($order)) {
            return response()->json([
                'status' => 'error',
                'message' => __('Something was wrong.'),
            ], 404);
        }

        $this->authorize('updateStatus', $order);

        [$state, $exchange, $reason] = \App\Services\OrderExchange::record($order, [
            'product_id' => $request->product_id,
            'variant_id' => $request->variant_id,
            'replacement_product_id' => $request->replacement_product_id,
            'replacement_variant_id' => $request->replacement_variant_id,
            'replacement_price' => $request->replacement_price,
            /* `J332` component 4. Forwarded rather than resolved: the service refuses a value that
               is not a usable amount and treats an absent one as no carriage charge, which is what
               an exchange with no redelivery fee is. Nothing here infers it from a shipping table
               or from the original order's own delivery charge. */
            'replacement_shipping_charge' => $request->replacement_shipping_charge,
            'units' => $request->units,
            'notes' => $request->notes,
        ], auth()->user());

        if ($state !== \App\Services\OrderExchange::EXCHANGED) {
            /*
             * ONE STATUS PER KIND OF REFUSAL, and the state is returned beside the sentence so a
             * client can branch on the state rather than on the prose. 403 only for the
             * authorisation refusal: a 403 for "out of stock" would tell a merchant they lack a
             * permission they hold.
             */
            return response()->json([
                'status' => 'error',
                'state' => $state,
                'message' => $this->exchangeRefusalMessage($state),
                /*
                 * **THE SERVICE'S SENTENCE, NEVER AN ENGINE MESSAGE.** This echoed `$reason`
                 * straight out, and an independent review found that a duplicate-key insert
                 * reached it as a `QueryException` message carrying the full INSERT statement and
                 * every bound value — out to the client, over HTTP. `OrderExchange::refusalFor()`
                 * now returns this class's own wording for every arm and logs the engine text
                 * instead, so this key is safe; it is kept because a client branches on `state` and
                 * a human reads `reason` beside it.
                 */
                'reason' => $reason,
            ], $state === \App\Services\OrderExchange::REFUSED_NOT_AUTHORISED ? 403 : 422);
        }

        return response()->json([
            'status' => 'success',
            'state' => $state,
            'exchange_id' => (int) ($exchange->id ?? 0),
            /*
             * THE FIGURES, SO THE MERCHANT SEES WHAT WAS RECORDED RATHER THAN BEING TOLD "SAVED".
             * The difference and its direction are the whole commercial content of an exchange, and
             * a screen that hid them would leave the merchant to discover later who owes whom.
             *
             * **FORMATTED TO TWO PLACES HERE, AND A `(string)` CAST WAS WRONG FOR A MEASURED
             * REASON.** The columns are `decimal(15,2)`, and the two engines hand them back
             * differently: MySQL returns the string `"200.00"`, SQLite's type affinity returns the
             * number `200`, so `(string)` produced `"200.00"` in production and `"200"` under test.
             * A client formatting money would have been handed two different shapes for one figure
             * depending on the engine. Caught by
             * `J41OrderExchangeDoorTest::test_the_owning_merchant_records_an_exchange_and_is_told_the_figures`,
             * which is SQLite's affinity doing something useful for once rather than hiding a
             * defect. `number_format` with an explicit decimal point and no thousands separator, so
             * the answer does not move with the application locale either.
             */
            'original_refundable' => number_format((float) ($exchange->original_refundable ?? 0), 2, '.', ''),
            /*
             * `J332` — THE FOUR COMPONENTS, REPORTED SEPARATELY SO NO CLIENT CAN DOUBLE-COUNT THEM.
             *
             * The owner's ruling keeps the original merchandise credit, the original shipping refund
             * entitlement, the replacement merchandise price and the replacement carriage charge
             * apart, and a response that gave only the first and third would leave a merchant's
             * screen to infer the other two from the difference — which is exactly the
             * reconstruction the ruling forbids. `original_shipping_source` says WHY the shipping
             * component is what it is, so a 0.00 can be told from "another exchange on this order
             * already carries the delivery charge".
             */
            'original_shipping_refundable' => number_format((float) ($exchange->original_shipping_refundable ?? 0), 2, '.', ''),
            'original_shipping_source' => (string) ($exchange->original_shipping_source ?? ''),
            'replacement_price' => number_format((float) ($exchange->replacement_price ?? 0), 2, '.', ''),
            'replacement_shipping_charge' => number_format((float) ($exchange->replacement_shipping_charge ?? 0), 2, '.', ''),
            'shipping_policy_confirmed' => (bool) ($exchange->shipping_policy_confirmed ?? false),
            'difference' => number_format((float) ($exchange->difference ?? 0), 2, '.', ''),
            'direction' => (string) ($exchange->direction ?? ''),
            'settlement_state' => (string) ($exchange->settlement_state ?? ''),
            'settlement_rail' => $exchange->settlement_rail ?? null,
            'message' => __('Exchange recorded against this order.'),
        ]);
    }

    /**
     * `J330` — ASK THE CUSTOMER FOR THE EXCHANGE DIFFERENCE, OR WITHDRAW THE ASK.
     *
     * Owner ruling, 2026-12-05: *"Build the actual collection rail ... Provide an explicit payment
     * request and customer acceptance flow."* This is the merchant half of that flow; the shopper's
     * half is `AccountProfileController::exchange_payment_response()`.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * IT DECIDES NOTHING AND COMPUTES NO MONEY
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * The amount, the currency, the customer and the store are all read off the exchange row and
     * the order by `App\Services\ExchangeDifferenceCollection`. This handler supplies two things:
     * the ORDER (resolved and authorised) and the exchange id the merchant clicked. **It passes no
     * figure and no identifier of its own** — a `$request->amount` here would be a merchant
     * choosing what a customer owes, which is the opposite of `J41`'s *"use the actual original
     * refundable amount"*.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * THE OWNERSHIP RULE IS THE POLICY, AND THE STORE IS NEVER READ FROM THE REQUEST
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * `Order::find()` has no tenant predicate — `Order` is absent from `config/tenancy.php`'s
     * `scoped_models` — so `authorize('updateStatus', $order)` IS the ownership question, exactly
     * as it is for `order_exchange()` three methods above. The service then takes the store from
     * `$order->store_id` and validates the exchange id against both that store and that order, so
     * an exchange id belonging to another tenant is a named refusal rather than a predicate.
     *
     * `$this->authorize()` is called as well as the service's own gate, which is not redundancy for
     * its own sake: it is what makes the HTTP answer a 403 rather than a 422 for an unauthorised
     * caller, and the service's gate is what protects the operation from a future second caller.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * TWO BRANCHES, AND BOTH ARE DRIVEN BY A TEST
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * The merchant screen posts a plain HTML form, so the ordinary answer is a redirect carrying a
     * flash; a JSON client gets JSON. `GatewayReference::available()`'s own docblock records what
     * happens when only one branch is tested — eleven tests drove `getJson()` and the HTML branch
     * was an unconditional HTTP 500 for every merchant who opened the page. So
     * `J330ExchangeCollectionDoorTest` drives both.
     */
    public function order_exchange_collection(Request $request)
    {
        $order = Order::find($request->id);

        if (empty($order)) {
            return $this->exchangeCollectionAnswer($request, 'error', 'not_found', __('Something was wrong.'), 404);
        }

        $this->authorize('updateStatus', $order);

        $rail = app(\App\Services\ExchangeDifferenceCollection::class);

        /*
         * TWO ACTIONS AND NO DEFAULT. An unrecognised action is a refusal rather than a guess:
         * guessing between "ask the customer for money" and "withdraw the ask" is not a decision a
         * handler may make from a typo, and the safe-set form means a spelling nobody thought of is
         * refused rather than silently taking the first branch.
         */
        $action = strtolower(trim((string) $request->input('action')));

        if ($action === 'request') {
            [$state, , $reason] = $rail->request($order, $request->input('exchange_id'), auth()->user());
        } elseif ($action === 'withdraw') {
            [$state, , $reason] = $rail->cancel($request->input('request_id'), $order, auth()->user());
        } else {
            return $this->exchangeCollectionAnswer(
                $request,
                'error',
                'unknown_action',
                __('That action is not recognised.'),
                422
            );
        }

        $succeeded = in_array($state, [
            \App\Services\ExchangeDifferenceCollection::REQUESTED,
            \App\Services\ExchangeDifferenceCollection::CANCELLED,
        ], true);

        return $this->exchangeCollectionAnswer(
            $request,
            $succeeded ? 'success' : 'error',
            $state,
            $this->exchangeCollectionMessage($state),
            $succeeded ? 200 : ($state === \App\Services\ExchangeDifferenceCollection::REFUSED_NOT_AUTHORISED ? 403 : 422),
            $reason
        );
    }

    /**
     * One answer in two shapes, so the HTML form and a JSON client cannot drift apart.
     *
     * The REASON is carried for a human and the STATE for a client to branch on — the division
     * `order_exchange()` already uses. Neither ever carries an engine message: an independent
     * review found a duplicate-key `QueryException` reaching a client with the whole INSERT
     * statement and every bound value in it, so the service returns its own wording for every arm.
     */
    private function exchangeCollectionAnswer(
        Request $request,
        string $status,
        string $state,
        string $message,
        int $code,
        string $reason = ''
    ) {
        if ($request->expectsJson()) {
            return response()->json([
                'status' => $status,
                'state' => $state,
                'message' => $message,
                'reason' => $reason,
            ], $code);
        }

        return redirect()->back()->with($status === 'success' ? 'success' : 'error', $message);
    }

    /**
     * A sentence per collection outcome.
     *
     * A `match` with no default, for the reason {@see exchangeRefusalMessage()} gives: a state added
     * to the service cannot reach a merchant as its storage key, because PHP raises
     * `UnhandledMatchError` and the next reader has to word it.
     */
    private function exchangeCollectionMessage(string $state): string
    {
        return match ($state) {
            \App\Services\ExchangeDifferenceCollection::REQUESTED =>
                __('The customer has been asked to pay the difference.'),
            \App\Services\ExchangeDifferenceCollection::CANCELLED =>
                __('The payment request has been withdrawn.'),
            \App\Services\ExchangeDifferenceCollection::REFUSED_NOT_AUTHORISED => __('Permission denied.'),
            \App\Services\ExchangeDifferenceCollection::REFUSED_MECHANISM_UNAVAILABLE =>
                __('Collecting an exchange difference is not available on this installation.'),
            \App\Services\ExchangeDifferenceCollection::REFUSED_EXCHANGE_NOT_ON_ORDER =>
                __('That exchange is not on this order.'),
            \App\Services\ExchangeDifferenceCollection::REFUSED_REQUEST_NOT_FOUND =>
                __('That payment request could not be found.'),
            \App\Services\ExchangeDifferenceCollection::REFUSED_NOT_A_COLLECTION =>
                __('The customer owes nothing on this exchange.'),
            \App\Services\ExchangeDifferenceCollection::REFUSED_NO_CUSTOMER_ON_ORDER =>
                __('This order has no customer account to send a payment request to.'),
            \App\Services\ExchangeDifferenceCollection::REFUSED_ALREADY_REQUESTED =>
                __('The customer has already been asked to pay this difference.'),
            \App\Services\ExchangeDifferenceCollection::REFUSED_ALREADY_SETTLED =>
                __('This difference has already been paid.'),
            \App\Services\ExchangeDifferenceCollection::REFUSED_NOT_OPEN =>
                __('That payment request is already closed.'),
            \App\Services\ExchangeDifferenceCollection::REFUSED_WRITE_FAILED =>
                __('The payment request could not be recorded. Nothing was changed.'),
        };
    }

    /**
     * A sentence per refusal state.
     *
     * A `match` with no default, so a state added to `OrderExchange` cannot reach a merchant as its
     * storage key: PHP raises `UnhandledMatchError` and the next reader has to word it. That is the
     * opposite trade from the condition select's `@default` arm, deliberately — a verdict printing
     * its key reads badly, while an unworded refusal on a money path leaves a merchant unable to act.
     */
    private function exchangeRefusalMessage(string $state): string
    {
        return match ($state) {
            \App\Services\OrderExchange::REFUSED_NOT_AUTHORISED => __('Permission denied.'),
            \App\Services\OrderExchange::REFUSED_TABLE_ABSENT => __('Exchanges are not available on this installation.'),
            \App\Services\OrderExchange::REFUSED_NOT_DELIVERED => __('An exchange can only be recorded for a delivered order.'),
            \App\Services\OrderExchange::REFUSED_UNREADABLE_LINES => __('This order\'s items could not be read.'),
            \App\Services\OrderExchange::REFUSED_LINE_NOT_ON_ORDER => __('That item is not on this order.'),
            \App\Services\OrderExchange::REFUSED_LINE_NOT_RETURNED => __('Mark the item returned first; there is nothing to exchange yet.'),
            \App\Services\OrderExchange::REFUSED_ALREADY_EXCHANGED => __('This item has already been exchanged.'),
            \App\Services\OrderExchange::REFUSED_NO_QUOTED_PRICE => __('Enter the price of the replacement item.'),
            /* `J332`: the replacement carriage charge is quoted, never inferred. Absent means none,
               so this sentence is only ever reached by a value that is not a usable amount. */
            \App\Services\OrderExchange::REFUSED_NO_QUOTED_SHIPPING => __('Enter the delivery charge for the replacement as an amount, or leave it empty if there is none.'),
            \App\Services\OrderExchange::REFUSED_REPLACEMENT_FOREIGN => __('That replacement item does not belong to this store.'),
            \App\Services\OrderExchange::REFUSED_REPLACEMENT_MISSING => __('That replacement item could not be found.'),
            \App\Services\OrderExchange::REFUSED_REPLACEMENT_UNAVAILABLE => __('There is not enough stock of the replacement item.'),
            \App\Services\OrderExchange::REFUSED_ENTITLEMENT_UNREADABLE => __('What this order has already paid back could not be read. Nothing was changed.'),
            \App\Services\OrderExchange::REFUSED_REFUND_IN_FLIGHT => __('A refund on this order is approved and not yet paid. Settle or cancel it first.'),
            \App\Services\OrderExchange::REFUSED_UNREADABLE_LINE_SHAPE => __('This order\'s items could not be read.'),
            \App\Services\OrderExchange::REFUSED_UNITS_EXCEED_RETURN => __('You have asked for more units than this item records as returned. The replacement price is the total for the units being sent.'),
            \App\Services\OrderExchange::REFUSED_WRITE_FAILED => __('The exchange could not be recorded. Nothing was changed.'),
        };
    }

    private function orderCarriesLine(Order $order, $productId, int $variantId): bool
    {
        if (! is_numeric($productId) || (int) $productId <= 0) {
            return false;
        }

        $lines = json_decode((string) $order->product_json, true);

        foreach (is_array($lines) ? $lines : [] as $line) {
            if (! is_array($line) || ! isset($line['product_id'])) {
                continue;
            }

            $lineVariant = isset($line['variant_id']) && is_numeric($line['variant_id'])
                ? (int) $line['variant_id']
                : 0;

            if ((int) $line['product_id'] === (int) $productId && $lineVariant === $variantId) {
                return true;
            }
        }

        return false;
    }

    public function order_return_request(Request $request)
    {
        $id = $request->id;
        $status = $request->status;

        $order = Order::find($id);
        if (!empty($order)) {
            // GATE C, THE HALF THAT WAS MISSING.
            //
            // Phase 1C moved order.return.request behind `auth`, which closed ANONYMOUS
            // access. It did not close cross-tenant access: this method resolved the order
            // with a bare Order::find($id) and had NO ownership check of any kind, so any
            // authenticated merchant could approve or reject a return on ANY order in ANY
            // store -- and, with $status == 2, restore stock onto another store's products.
            // The route owner and the handler owner each took the other end to be carrying
            // the control, so neither end did, and Git reported no conflict because the two
            // changes were in different files.
            //
            // 'updateStatus' is the existing ability for "may change this order's state"
            // and is reused deliberately rather than inventing a new permission name: it
            // requires the SEEDED 'Manage Order' (Utility.php:2755) and OrderPolicy::allow
            // checks isPlatformAdmin BEFORE isAbleTo, so platform operators are not locked
            // out of the support workflow.
            $this->authorize('updateStatus', $order);

            /*
             * IDEMPOTENCY. The restock below used to run on EVERY call carrying
             * $status == 2, with no reference to the return state the order was
             * already in. `return_status` is not single-assignment -- this same
             * method writes it, and nothing refuses a second POST -- so an
             * authenticated merchant replaying one approval added `qty` back to
             * every line again, without limit.
             *
             * That is the SAME unbounded inventory-inflation primitive that was
             * closed on `status.cancel` (see the comment in status_cancel()
             * about the loop that ran before the success branch was examined).
             * It was left open here because the two fixes were made for two
             * different endpoints, and nothing tied them together.
             *
             * The marker is the order's OWN `return_status`, read BEFORE
             * anything is written: 2 is "Return" (App\Models\Order.php:145), so
             * an order already at 2 has already had its goods counted back in.
             * No note row and no cache key is needed -- the durable state is
             * already on the row this method updates, and it is updated inside
             * the same transaction as the stock it accounts for.
             */
            $previousReturnStatus = (int) $order->return_status;
            $isNewApproval = ((int) $status === 2) && $previousReturnStatus !== 2;

            /*
             * TRANSACTION BOUNDARY, around the LOCAL writes only. This method
             * makes no external call -- the e-mail and webhook side effects of
             * the order flow live in other methods -- so the boundary covers
             * exactly the stock restore and the order row that records it.
             *
             * Before this, the restock loop and `$order->save()` were separate
             * autocommitted writes. A throw part-way through the loop left some
             * lines restocked and `return_status` NEVER written, so the order
             * stayed un-approved while its inventory had already moved -- and
             * because the guard above reads `return_status`, the next attempt
             * then restocked the surviving lines a second time.
             */
            DB::transaction(function () use ($order, $status, $isNewApproval) {
                if ($isNewApproval) {
                    $this->restoreReturnedStock($order);
                }

                $order->return_price = $order->final_price;
                $order->return_status = $status;
                $order->save();
            });
        }

        $return['message'] = __('Return request approve successfully');
        if ($status == 3) {
            $return['message'] = __('Return request reject successfully');
        }
        return response()->json($return);
    }

    /**
     * Put an approved return's goods back into stock, exactly once per line.
     *
     * ATOMIC. Each line used to be `$model->stock += $qty; $model->save();` --
     * a read-modify-write, i.e. the lost update
     * App\Services\ProductStockService exists to remove. Two concurrent
     * approvals both read the same stock and both wrote `stock + qty`, so the
     * second overwrote the first and returned goods vanished from inventory.
     * The service issues an `increment()`, which the database applies to the
     * row's current value.
     *
     * The CALLER owns both the transaction and the replay guard; this method
     * only does the arithmetic, so it must not be called without them.
     */
    /**
     * RET-002 — has a merchant inspected these goods and recorded that they cannot be sold again?
     *
     * The plan's 04-F clause is *"فحص حالة المنتج قبل إعادته للبيع"* — inspect the product's
     * condition before returning it to sale. Before `App\Services\ReturnInspection` existed this
     * door credited a damaged return to sellable stock on exactly the same evidence as a pristine
     * one: nothing on it, nor on the two sibling restock doors, asked what state the goods came
     * back in.
     *
     * TRUE ONLY WHEN A VERDICT EXISTS AND SAYS NOT RESELLABLE. No verdict means no block, so this
     * changes nothing for a store that has recorded none — which is every store on the platform
     * today. The gate can only ever credit LESS stock, never more.
     *
     * THE CALLER SKIPS THE LINE RATHER THAN STAMPING IT. `restoreReturnedStock()` collects
     * `$restored` indexes and writes `Order::LINE_STOCK_RESTORED` onto each; stamping a line whose
     * stock was withheld would be the false "the goods are back" claim `OrderReturnMarkerHonestyTest`
     * exists to prevent, and it would suppress a legitimate later restock once the item is
     * re-inspected. So a blocked line is left unmarked and the approval itself still stands: the
     * return is RECORDED (RET-007), only the shelf is withheld.
     */
    /**
     * `J40` — THE MESSAGE BELOW IS TRUE OF ONE OF THE TWO REASONS A LINE CAN BE WITHHELD, SO IT IS
     * NOW GUARDED BY THE STATE RATHER THAN BY THE BOOLEAN.
     *
     * Since the owner's `J40` of 2026-12-02 there are two independent causes: a recorded verdict
     * (this message) and a store that requires an inspection with none recorded. The second has no
     * *"recorded condition"* at all, so logging this sentence for it would be a false statement
     * about what the merchant did. `ReturnInspection::restockEligibility()` owns that case and logs
     * it once, naming this door through `$site`, which is why there are not three near-identical
     * new rows in `docs/security/P01-OBSERVABILITY-INVENTORY.md`.
     */
    private function returnedGoodsAreNotSellable(Order $order, $storeId, $productId, $variantId): bool
    {
        $eligibility = app(\App\Services\ReturnInspection::class)
            ->restockEligibility($storeId, $order->id, $productId, $variantId, 'OrderController::restoreReturnedStock');

        if ($eligibility['eligible']) {
            return false;
        }

        if ($eligibility['state'] === \App\Services\ReturnInspection::INELIGIBLE_RECORDED) {
            Log::warning('Return approval withheld a line from sale: its recorded condition is not resellable', [
                'order_id' => $order->id,
                'store_id' => $storeId,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'verdict' => $eligibility['verdict'],
                'decision' => 'RET-002',
            ]);
        }

        return true;
    }

    private function restoreReturnedStock(Order $order): void
    {
        $lines = json_decode((string) $order->product_json, true);

        if (!is_array($lines)) {
            Log::warning('Return approval restored no stock: order carries no readable product_json', [
                'order_id' => $order->id,
            ]);

            return;
        }

        /*
         * The store comes from the ORDER, not from getCurrentStore().
         *
         * OrderPolicy::allow checks isPlatformAdmin BEFORE isAbleTo, so a
         * platform operator may legitimately approve a return on a store that is
         * not their current_store. Scoping this lookup to getCurrentStore()
         * would silently restore nothing for exactly that supported workflow.
         * The order has already passed authorize('updateStatus'), so its own
         * store_id is the authorised one.
         */
        $storeId = $order->store_id;

        /*
         * ONE RETURN, ONE STOCK CREDIT -- the half of P1-INV-15 (E) that lives on this side.
         * OWNER DECISION 5: "Restock only when a return is actually accepted. Prevent duplicate
         * stock credits and duplicate refunds."
         *
         * THE DOUBLE CREDIT. This loop walks EVERY line with no reference to what the other
         * endpoint has already done. `Order::product_return()` lets a merchant mark ONE LINE
         * returned and puts that line's goods back immediately; approving the return request then
         * put the same goods back AGAIN. Each endpoint's own replay guard was correct about its
         * own endpoint and blind to the other, which is why the two-step merchant workflow --
         * mark the line, then approve -- inflated inventory by the returned quantity.
         *
         * The marker is written into the line inside `product_json` by whichever endpoint credits
         * it first, and both now consult it. See Order::LINE_STOCK_RESTORED for why the marker is
         * per-LINE rather than per-order.
         *
         * $restored collects the indexes credited by THIS pass so they can be stamped in the same
         * transaction as the status write. The caller owns that transaction (:950).
         */
        $restored = [];

        foreach ($lines as $index => $line) {
            if (!is_array($line)) {
                continue;
            }

            if (Order::lineStockAlreadyRestored($line)) {
                Log::warning('Return approval skipped a line whose stock was already credited', [
                    'order_id' => $order->id,
                    'product_id' => $line['product_id'] ?? null,
                ]);

                continue;
            }

            $productId = $line['product_id'] ?? null;
            $variantId = $line['variant_id'] ?? null;
            $qty = $line['qty'] ?? null;

            /*
             * `qty` is read out of a JSON blob on the order row, so it is
             * neither typed nor validated. A negative value would have
             * SUBTRACTED stock through a restore path, and a non-numeric one was
             * coerced to 0 silently. Both are skipped and logged rather than
             * applied.
             */
            if ($productId === null || !is_numeric($qty) || (int) $qty <= 0) {
                Log::warning('Return approval skipped a line with an unusable product id or quantity', [
                    'order_id' => $order->id,
                    'product_id' => $productId,
                ]);

                continue;
            }

            $qty = (int) $qty;

            /*
             * The store predicate is new. `product_id` comes from the order's own
             * product_json, which is a JSON blob rather than a validated foreign
             * key, so the previous bare `Product::find($product_id)` would have
             * written product_stock onto a product in ANY store.
             */
            $product = Product::where('id', $productId)
                ->where('store_id', $storeId)
                ->first();

            if (!$product) {
                Log::warning("Return approval skipped a line whose product is not in the order's store", [
                    'order_id' => $order->id,
                    'product_id' => $productId,
                    'store_id' => $storeId,
                ]);

                continue;
            }

            if ($variantId == 0 || empty($variantId)) {
                /* E13-C residual: RECORDED, not merely performed. Without a context
                   `recordMovement()` writes nothing, so this restore was invisible to the
                   record and `movedOutFor()` could not net it against the placement. */
                if ($this->returnedGoodsAreNotSellable($order, $storeId, $product->id, 0)) {
                    continue;
                }

                $this->stockService()->restoreProductStock($product->id, $qty, [
                    'store_id' => $storeId,
                    'order_id' => $order->id,
                    'reason' => \App\Services\StockMovement::REASON_ORDER_RETURN,
                ]);
                $restored[] = $index;

                continue;
            }

            /*
             * BOTH predicates are kept. Looking a variant up by `id` alone would
             * accept a variant belonging to a different product, and looking it
             * up by `product_id` alone is the wrong-row write already fixed in
             * OrderRefundController::RefundStock.
             */
            $variant = ProductVariant::where('id', $variantId)
                ->where('product_id', $product->id)
                ->first();

            if (!$variant) {
                Log::warning('Return approval skipped a line whose variant does not belong to its product', [
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'variant_id' => $variantId,
                ]);

                continue;
            }

            if ($this->returnedGoodsAreNotSellable($order, $storeId, $product->id, $variant->id)) {
                continue;
            }

            $this->stockService()->restoreVariantStock($variant->id, $qty, [
                'store_id' => $storeId,
                'order_id' => $order->id,
                'reason' => \App\Services\StockMovement::REASON_ORDER_RETURN,
            ]);
            $restored[] = $index;
        }

        /*
         * PERSIST THE MARKERS, in the caller's transaction, so a later call to either endpoint
         * can see that these goods are already back in. Written only when something actually
         * moved, so an approval that restocked nothing does not rewrite the column.
         *
         * `$order->save()` is NOT called here: the caller writes `return_status` and
         * `return_price` on the same instance immediately afterwards, inside the same
         * transaction, and that save persists this too. Saving twice would be two statements for
         * one state change.
         */
        if ($restored !== []) {
            foreach ($restored as $index) {
                $lines[$index][Order::LINE_STOCK_RESTORED] = 1;
            }

            $order->product_json = json_encode($lines);
        }
    }

    /**
     * E13 REQUIREMENT D — CANCEL AND ISSUE A LINKED REPLACEMENT. Reachable as of **D-32**.
     *
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * WHY THIS ENTRY POINT EXISTS ONLY NOW
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * `OrderReplacement::cancelAndReplace()` was built under D-15 and deliberately left with NO
     * caller, because the design's Q1 — may a replacement differ from the original? — was a
     * commercial rule the owner had not settled, and wiring a money path to an unsettled rule is
     * what the standing limits forbid. A test asserted the absence and named what would unblock it.
     *
     * **D-32 answers Q1: identical products, identical quantities, identical prices.** That is the
     * narrowest of the three readings, and it is the one the design said makes Q2 (a partially-paid
     * original) and Q3 (original prices or today's) *fall away* — so no refund, settlement or
     * stock rule is invented by opening this door. Different-item replacements are Phase 04.
     *
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * NO NEW PERMISSION, WHICH IS D-15 CONDITION 5
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * The service itself gates on `OrderPolicy::updateStatus` — the existing status-change gate,
     * because cancelling IS a status change and this operation is a cancel plus a reissue. This
     * method therefore performs **no authorisation of its own**: duplicating the check here would
     * create two gates free to disagree, and the one that matters is the one inside the
     * transaction. What this method does is resolve the order, call the service, and translate its
     * named outcome into a response.
     *
     * `$request->route('id')` and not `$request->id`, for the reason the sibling method documents
     * at length: `Request::__get` reads `all()` BEFORE the route parameters, so a posted `id`
     * would win over the URL segment — measured on that sibling to act on a victim's order.
     *
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * EVERY REFUSAL IS A NAMED STATE, NOT A BOOLEAN
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * The service returns one of seven outcomes and each gets its own message, because "something
     * went wrong" on a money path is what sends a merchant to support instead of to the fix. The
     * HTTP shape matches the sibling's exactly — `{status, message}` over 200 — so the existing
     * caller conventions on this screen are unchanged, and **no 401 is ever used for a business
     * refusal** (CLAUDE.md: the shipped Flutter app force-logs-out on any 401; this is a web
     * route, but the rule is the project's and there is no reason to depart from it here).
     */
    public function order_replace(Request $request)
    {
        $orderId = $request->route('id');
        $original = Order::find($orderId);

        if (empty($original)) {
            return response()->json([
                'status' => false,
                'message' => __('Something was wrong.'),
            ]);
        }

        [$state, $replacement, $reason] = \App\Services\OrderReplacement::cancelAndReplace(
            $original,
            \Auth::user()
        );

        if ($state !== \App\Services\OrderReplacement::REPLACED) {
            /* Named, so the merchant is told which of the seven things happened. The service's
               `$reason` is for the log and is deliberately NOT surfaced -- it names internal
               columns. */
            $messages = [
                \App\Services\OrderReplacement::REFUSED_NOT_AUTHORISED =>
                    __('You do not have permission to perform this action.'),
                \App\Services\OrderReplacement::REFUSED_ALREADY_DISPATCHED =>
                    __('The order has been delivered. So you cannot cancel the order.'),
                \App\Services\OrderReplacement::REFUSED_ALREADY_REPLACED =>
                    __('This order has already been replaced.'),
                \App\Services\OrderReplacement::REFUSED_UNREADABLE_LINES =>
                    __('This order\'s items cannot be reissued.'),
                \App\Services\OrderReplacement::REFUSED_COLUMN_ABSENT =>
                    __('Order replacement is not available on this installation.'),
                \App\Services\OrderReplacement::REFUSED_CANCEL_FAILED =>
                    __('The order could not be replaced and nothing was changed.'),
            ];

            \Illuminate\Support\Facades\Log::warning('Order replacement refused.', [
                'state' => $state,
                'reason' => $reason,
                'original_order_id' => $original->id,
                'user_id' => \Auth::id(),
            ]);

            return response()->json([
                'status' => false,
                'message' => $messages[$state] ?? __('Something was wrong.'),
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => __('Order replaced successfully.'),
            'data' => [
                'replacement_order_id' => $replacement->id,
                'replacement_order_number' => $replacement->product_order_id,
            ],
        ]);
    }

    public function order_status_change(Request $request)
    {
        /*
         * OWNERSHIP AND PERMISSION. P1-ORD-04.
         *
         * This method had NO permission check of any kind -- the route (routes/web.php:1179)
         * carries only the `auth` group, and `index()`'s isAbleTo('Manage Order') guards the
         * LISTING, not this -- and no ownership predicate: `$request->id` went straight into
         * Order::order_status_change(), which does a bare `Order::find()` (Order.php:537) on a
         * model with no global scope and no `scoped_models` entry.
         *
         * AND THE CANCEL LIMB IS A MONEY WRITE, which is why this outranks a status tweak. It
         * sets `payment_status = 'Unpaid'` and saves (Order.php:546-554), and
         * OrderObserver::updated fires OrderFinancialService::syncFromOrder on exactly that
         * column changing (OrderObserver.php:32-38) -- so cancelling walks back the order's
         * wallet record. The finance half is invisible to the test suite because
         * `store_order_financials` is a GATE F table created by no migration, so the regression
         * test pins the order columns that trigger it and says so.
         *
         * Same three lines as order_return, and the same reasoning: `updateStatus` via
         * OrderPolicy::allow checks isPlatformAdmin BEFORE isAbleTo (so the operator keeps the
         * support workflow on a database where no role holds 'Manage Order'), then requires the
         * seeded 'Manage Order', then sameStore.
         *
         * THE ID COMES FROM THE ROUTE, NOT THE BODY. `Request::__get` reads `all()` before the
         * route parameters, so a posted `id` previously WON over the URL segment -- measured: a
         * POST to /order-status-change/<own id> carrying `id=<victim id>` acted on the victim.
         * The route declares `{id}`, so the segment is always present, and the shipped caller
         * (resources/views/order/view.blade.php:655-662) sends both with the same value. Reading
         * the segment removes the ambiguity rather than leaving the authorization and the write
         * free to disagree about which order they mean.
         */
        $orderId = $request->route('id');

        $order = Order::find($orderId);

        if (empty($order)) {
            return response()->json([
                'status' => false,
                'message' => __('Something was wrong.'),
            ]);
        }

        $this->authorize('updateStatus', $order);

        /*
         * P2.5-ORD-12. NO STATUS CHOSEN IS NOT A STATUS CHANGE, AND IT MUST NOT LOOK LIKE ONE.
         *
         * The order BOARD is the only caller that can post an unset value. Its move control is a
         * `<select name="delivered">` whose first option is `<option value="">Move to…</option>`
         * (resources/views/order/partials/kanban-card.blade.php), and the board carries no
         * JavaScript at all -- `grep -c '<script'` is 0 in kanban.blade.php, in the card partial
         * and in partials/filters.blade.php -- so pressing `Move` before touching the select
         * posts an empty `delivered`. The detail page cannot reach here with one: it sends a
         * chosen `data-value`.
         *
         * WHAT USED TO HAPPEN, measured. `$data['order_status']` became '' (Laravel's
         * ConvertEmptyStringsToNull makes it null), `Order::order_status_change()` matched no arm
         * and returned `status => error` -- AND THE NOTIFICATION BLOCK BELOW RAN ANYWAY, because
         * it sat above `if ($responce['status'] == 'success')`. A `Status Change` e-mail and a
         * WhatsApp/SMS reading "Your Order is , !Hi ORD-2043" went to the BUYER, and
         * `OrderNote::order_note_data()` wrote the order's own timeline a line reading
         * "Order status changed to ." (app/Models/OrderNote.php:181) -- for a change that did not
         * happen. The merchant saw only "That order status is not recognised." and had no way to
         * know a message had left the system.
         *
         * THIS IS A GUARD, NOT A BUSINESS-RULE CHANGE. It changes no status vocabulary, no
         * permission, no transition and no money: every value the writer accepts is still
         * accepted, and every value it rejects is still rejected. It refuses the ABSENCE of a
         * value before the write is attempted, and says so in words a merchant can act on --
         * the old message blamed the data for a control that let them submit nothing.
         *
         * THE MODEL IS NOT THE PLACE FOR IT. `Order::order_status_change()` already answers ''
         * with `error` and writes nothing (F81, OrderStatusUnknownValueTest); what was wrong was
         * never the write, it was everything this controller did before reading the answer. The
         * second half of the repair -- moving that block inside the success branch -- is below,
         * and it is what protects the other error arms (a cancel on a delivered order, a return
         * before delivery, an unknown status) that this guard does not see.
         *
         * THE BOARD ALSO GUARDS ITSELF, in the markup, and that is deliberately not the only
         * guard: `required` plus a `disabled` placeholder stops the slip in the browser, and a
         * client-side control is not a control at all for a request that does not come from one.
         */
        if (trim((string) $request->input('delivered', '')) === '') {
            return $this->statusChangeResponse($request, [
                'status' => false,
                'message' => __('Choose a status to move this order to.'),
            ], false);
        }

        $data['order_id'] = $orderId;
        $data['order_status'] = $request->delivered;
        $responce = Order::order_status_change($data);
        $order = Order::order_detail($data['order_id']);
        $d_order = Order::find($data['order_id']);

        /*
         * THE GOODS COME BACK HERE TOO.  P4-F034.
         *
         * MEASURED before this block: a merchant cancelling a pending, undispatched order through
         * this screen left a 3-unit line's stock at 4 where 7 was due. The storefront customer's
         * own cancel door credited it; this one did not, and nothing on the `orders` row
         * distinguished the two -- `cancel_date` and `delivered_status = 2` are identical.
         *
         * `=== 'success'` IS THE REPLAY GUARD, and it is the same one the storefront door relies
         * on: `Order::order_status_change()` answers `error` for a cancel from any non-pending
         * state (app/Models/Order.php:702), so a second attempt never reaches this line. The
         * trait's per-line markers bound it a second time, because five other doors share that
         * loop and not all of them have a transition guard of their own.
         *
         * NOT inside `Order::order_status_change()` itself: that is what
         * `OrderReplacement::cancelAndReplace()` calls, and the cancel-plus-reissue pair must net
         * -N rather than restore.
         */
        if (($responce['status'] ?? null) === 'success'
            && strtolower(trim((string) ($data['order_status'] ?? ''))) === 'cancel'
            && $d_order) {
            $this->restoreCancelledOrderStock($d_order, is_array($order['product'] ?? null) ? $order['product'] : []);
        }

        /*
         * ========================================================================================
         *  DELIVERED IS NOT PAID. THE COD SETTLEMENT BLOCK THAT STOOD HERE IS WITHDRAWN.
         *  Owner decision, 2026-10-24, FINAL.
         * ========================================================================================
         *
         *     "Withdraw the Delivered-based COD payment/settlement trigger now. Delivered must
         *      never, by itself, mark COD as Paid or credit a merchant wallet. Require a separate
         *      verified cash collection event, recording the collector (merchant, courier or
         *      delivery company), collection amount, time and supporting evidence. Keep order
         *      delivery reporting separate from cash collection and financial settlement
         *      reporting."
         *
         * WHAT USED TO BE HERE, so the removal is legible rather than a gap. On a successful
         * 'delivered' status change this block wrote `payment_status = Paid` and fired
         * OrderPaymentStatus, whose listeners reach OrderFinancialService and credit the merchant
         * wallet. It arrived with D-06, which made COD Pending at creation and needed SOMETHING to
         * move it to Paid; marking delivered was the only signal the product had.
         *
         * WHY IT IS GONE. A merchant clicking 'delivered' on their own order, through their own
         * web guard, is a PROXY for collection and not evidence of it -- the courier may not have
         * handed the cash over, and the click may be early, mistaken, or made to clear a
         * dashboard. D1 said so ("no wallet credit for creation *or* for 'Delivered'") and the
         * 2026-10-24 decision withdrew the trigger outright.
         *
         * SO THIS METHOD NOW CHANGES ONE THING: the order's DELIVERY status. It does not touch
         * payment_status, it fires no payment event, and it credits nothing. That separation --
         * delivery reporting apart from cash collection apart from financial settlement -- is
         * itself part of the decision, not a side effect of removing code.
         *
         * WHAT SETTLES A COD ORDER NOW. `App\Services\CodCollectionService` records a verified
         * cash collection event naming the collector, amount, time and evidence, and
         * `PaymentVerificationService::codMayBeSettled()` consults it. Until GATE F provides
         * `cod_collection_events` no event can exist, so a COD order stays Pending until a human
         * asserts payment through `order_payment_status()` -- a deliberate separate act, which is
         * the point.
         *
         * HISTORICAL ROWS ARE UNTOUCHED, per the same decision: COD orders already marked Paid by
         * the withdrawn trigger keep that status. Nothing is reversed or back-filled.
         *
         * CodStateMachineTest pins every sentence above, including that a 'delivered' change
         * leaves payment_status alone and fires no OrderPaymentStatus event.
         */
        if ($responce['status'] == 'success') {
            /*
             * P2.5-ORD-12. THE BUYER IS TOLD ONLY WHAT ACTUALLY HAPPENED.
             *
             * Everything from here to the end of the SMS try/catch used to sit ABOVE this `if`,
             * so it ran for EVERY answer the writer could give -- and three of those answers are
             * refusals that change nothing:
             *
             *   - an unset `delivered` from the board's move control (now refused earlier still),
             *   - `cancel` on an order already delivered   (app/Models/Order.php:640-644),
             *   - `return` on an order not yet delivered   (app/Models/Order.php:699-703),
             *   - any status no arm matches, `pre_order` with the module off among them (F81).
             *
             * On each of those the buyer received a `Status Change` e-mail and a WhatsApp/SMS
             * naming a status the order never took, and `OrderNote::order_note_data()` wrote the
             * order's timeline a matching false entry -- while the merchant was told the change
             * had failed. An e-mail and an SMS cannot be recalled; a false line in an order's own
             * history is the record a dispute is later settled against.
             *
             * NOTHING IN THE BLOCK ITSELF CHANGES -- not the template name, not the recipient,
             * not the payload, not the order-note fields, not the message text, not the two
             * try/catch arms that swallow transport failure. It is the same code, one level in.
             * `$store` is still `getStoreById($d_order->store_id)` when the e-mail is composed
             * and is still re-read as `Store::find(getCurrentStore())` for the webhook below,
             * exactly as before.
             *
             * WHY NOT ALSO SUPPRESS IT WHEN THE STATUS DID NOT MOVE (writer said success but the
             * column already held that value)? Because that is a different question -- the writer
             * reports success for an idempotent re-send -- and answering it here would be a
             * business-rule change. This commit only stops notifications for writes the writer
             * itself reports as FAILED.
             */
            $store = getStoreById($d_order->store_id);
            $dArr = [
                'order_id' => $data['order_id'],
                'order_status' => $data['order_status']
            ];
            $owner = User::find($store->created_by);
            try {
                $order_id = Crypt::encrypt($data['order_id']);
                $resp = Utility::sendEmailTemplate('Status Change', $order['delivery_informations']['email'], $dArr, $owner, $store, $order_id);
            } catch (\Exception $e) {
                $smtp_error = __('E-Mail has been not sent due to SMTP configuration');
            }

            if (module_is_active('ReviewReminder')) {

                event(new SendOrderReviewMail($data, $order, $dArr, $owner, $store, $order_id));
            }

            OrderNote::order_note_data([
                'customer_id' => $d_order->customer_id,
                // P1-ORD-04: the ROUTE order, not the posted one. `order_notes.order_id` is a
                // NULLABLE FK, so the body's value attached a note row to ANY order id on the
                // platform while carrying the attacker's store_id. Litter in another tenant's id
                // space rather than a disclosure -- order-note reads are store-filtered -- but it
                // is the same one-token mistake as the webhook sink below.
                'order_id' => $orderId,
                'status' => 'Order status change',
                'changeble_status' => $request->delivered,
                'store_id' => $d_order->store_id
            ]);
            try {
                $mobile_no = $order['delivery_informations']['phone'];
                $order_id = $order['order_id'];
                $msg = __("Hello, Welcome to $store->name .Your Order is $request->delivered, !Hi $order_id, Thank you for Shopping");

                $resp = Utility::SendMsgs('Status Change', $mobile_no, $msg);
            } catch (\Exception $e) {
                $smtp_error = __('Invalid OAuth access token - Cannot parse access token');
            }

            $module = 'Status Change';

            /*
             * P01-B1 / P01-B2 -- THE SINK IS THE ORDER'S STORE, NOT THE CALLER'S.
             *
             * This read `Store::find(getCurrentStore())` and looked the webhook up by that store's
             * id, OVERWRITING the `$store` resolved from `$d_order->store_id` forty lines above --
             * which the e-mail template, the review event and the SMS all use correctly. So
             * everything else on this path already followed the ORDER and only the webhook followed
             * the ACTOR.
             *
             * WHO COULD REACH IT, precisely: `OrderPolicy::allow()` returns true on
             * `isPlatformAdmin($actor)` BEFORE it compares stores, so the platform operator
             * legitimately changes any store's order status, and `getCurrentStore()` is whichever
             * store they have selected (CLAUDE.md records it answering the literal `1` when that is
             * empty). The order detail -- customer name, street, city, country, postcode, e-mail,
             * phone, every line item and total -- was then POSTed to a DIFFERENT tenant's configured
             * endpoint. A merchant could not reach it: for them the two stores are the same one.
             *
             * NOT the body-vs-route defect the comment below still warns about. That half is closed:
             * `$orderId` is `$request->route('id')` and `authorize('updateStatus')` runs on it.
             *
             * THE SHAPE IS COPIED FROM `Utility::paymentWebhook()`, given this same repair under
             * P1-ORD-01 for the New Order webhook -- the order's store first, a `getCurrentStore()`
             * fallback only when the order carries none, and a log line rather than a fatal when
             * neither resolves. The Status Change sink beside it was missed. A SEPARATE VARIABLE, so
             * no later reader inherits a `$store` that is not the order's.
             */
            $webhookStoreId = $d_order->store_id ?? null;

            if (empty($webhookStoreId)) {
                $webhookStoreId = getCurrentStore();
            }

            $webhookStore = empty($webhookStoreId) ? null : Store::find($webhookStoreId);

            if (empty($webhookStore)) {
                \Log::warning('Status Change webhook skipped: no store could be resolved for the order', [
                    'order_id' => $orderId,
                ]);
            }

            $webhook = empty($webhookStore) ? null : Utility::webhook($module, $webhookStore->id);
            if ($webhook) {
                /*
                 * THE WEBHOOK PAYLOAD READS THE ROUTE ORDER. P1-ORD-04, and this sink was a LIVE
                 * CROSS-TENANT PII EXFILTRATION THAT THE FIRST VERSION OF THIS FIX DID NOT STOP.
                 *
                 * Pinning the id for the authorization and the write left this read on the POSTED
                 * value, and `Order::order_detail()` is a bare `Order::find()` on a model with no
                 * global scope. So: a merchant creates a `Status Change` webhook pointing at
                 * their own URL (WebhookController::store has no permission check and forces
                 * store_id to the caller's own), then POSTs
                 * /order-status-change/<their own order> with the victim's id in the body. The
                 * authorization passes on their own order, the status change succeeds -- and then
                 * the VICTIM's order detail is JSON-encoded and POSTed to the attacker's
                 * endpoint: customer name, street, city, country, postcode, EMAIL, PHONE, every
                 * line item and total. One request per id enumerates the platform's order book.
                 *
                 * Found by an adversarial review of this fix, which observed that the comment
                 * above claimed the pinning "removes the ambiguity" when it had removed it for
                 * the authorize and the write only. The fix did not survive its own promise.
                 */
                $order = Order::order_detail($orderId);
                $parameter = json_encode($order);

                // 1 parameter is  URL , 2 parameter is data , 3 parameter is method
                $status = Utility::WebhookCall($webhook['url'], $parameter, $webhook['method']);
                if ($status != true) {
                    $msgs = 'Webhook call failed.';
                }
            }

            $return['status'] = 'success';
            $return['order_status'] = ucfirst($data['order_status']) ?? '';
            $return['message'] = $responce['message'] . ((isset($msgs)) ? '<br> <span class="text-danger">' . $msgs . '</span>' : '');

            return $this->statusChangeResponse($request, $return, true);
        } else {
            $return['status'] = false;
            $return['message'] = $responce['message'];

            return $this->statusChangeResponse($request, $return, false);
        }
    }

    /**
     * P2.5-R-05 -- answer this route in the shape the CALLER asked for.
     *
     * This handler has two callers and they are not alike. The order detail page calls it by AJAX
     * (resources/views/order/view.blade.php:853) and reads `data.status` and `data.order_status`
     * off the JSON to retitle its status button; that contract is shipped and must not move. The
     * order board posts a plain form (order/partials/kanban-card.blade.php) -- and a plain form
     * POST answered with `response()->json()` lands the merchant on a page of raw JSON at
     * /order-status-change/<id> with no way back to the board. Measured in a browser before this
     * was written.
     *
     * `expectsJson()` separates them exactly: jQuery sets `X-Requested-With: XMLHttpRequest` and
     * accepts any content type, so the detail page still gets its JSON byte for byte, while a form
     * submission is redirected back with a flash. `OrderKanbanMoveTest::
     * test_the_detail_pages_ajax_contract_is_unchanged` is the control on that, and it fails if
     * the redirect ever leaks into the AJAX path.
     *
     * NOTHING ABOUT THE WRITE CHANGES HERE. This runs after `Order::order_status_change()` has
     * already returned; it only decides how to report what happened.
     *
     * THE NOT-FOUND LIMB AT :1647 DELIBERATELY DOES **NOT** COME THROUGH HERE, and that is not an
     * oversight to tidy up later. `OrderStatusChangeOwnershipTest::test_an_absent_order_id_does
     * _not_crash` posts plainly to a non-existent id and asserts `assertOk()` plus
     * `assertJson(['status' => false])` on exactly that branch. Routing it through this method
     * would turn that answer into a 302 and red the security suite. The board cannot reach it in
     * practice — it renders live ids — so the cost of the inconsistency is a merchant who deletes
     * an order in another tab and then clicks Move seeing raw JSON once.
     */
    private function statusChangeResponse(Request $request, array $return, bool $ok)
    {
        if ($request->expectsJson()) {
            return response()->json($return);
        }

        return redirect()->back()->with(
            $ok ? 'success' : 'error',
            strip_tags((string) ($return['message'] ?? ''))
        );
    }

    public function order_payment_status(UpdateOrderPaymentStatusRequest $request)
    {
        // NEW-order-payment-status / SEC-F7. Was: Order::find(), assign, save --
        // no authentication, no permission, no tenant scope, no validation. The
        // route also sat outside the `auth` group, so this was an ANONYMOUS
        // arbitrary payment_status write on any order in any store.
        //
        // findOrFail so a bad id is a 404 rather than a null dereference 500.
        $order = Order::findOrFail($request->input('order_id'));

        $this->authorize('updatePaymentStatus', $order);

        $newPaymentStatus = $request->input('payment_status');
        $oldPaymentStatus = (string) $order->payment_status;

        /*
         * GAP-257 -- A SETTLED ORDER'S PAYMENT EDIT LEAVES A TRACE ON THIS DOOR TOO.
         * =========================================================================================
         *
         * `$order->save()` below reaches `OrderObserver::updated()` ->
         * `OrderFinancialService::syncFromOrder()`, and a `Paid` there runs
         * `markFinancialAsPaid()`, which CREDITS the store wallet. P4-F124's guard refuses that
         * only when the financial row is already `cancelled` or `refunded`, and two states reach
         * here without being either -- both MEASURED through this route in
         * `SettledOrderPaymentCreditTest`, not inferred:
         *
         *   - A RETURNED order (`delivered_status` 3). Nothing calls `OrderEntitlementReversal`
         *     for a return; the row is moved to `refunded` only by `OrderRefundController`. So a
         *     returned-but-not-refunded order's row sits at `unpaid` and a `Paid` here credits the
         *     full `customer_total`: wallet 0.00 -> 100.00 on a fixture whose goods came back.
         *   - A CANCELLED order whose row is non-terminal (a reversal that threw, or a
         *     cancellation predating P4-F124, whose unconditional update wrote the row back after
         *     the debit). Measured: the ledger ends with TWO `order_paid` credits and one
         *     `order_cancelled` debit for one order, and the wallet keeps 100.00.
         *
         * THIS IS AN AUDIT LINE AND NOT A REFUSAL, and the distinction is the whole point. It was
         * written while both candidate fixes for the money half -- treating `delivered_status` 2/3
         * as terminal for the `paid` direction, or routing a settled-order correction through the
         * finance surface -- were reserved to the owner.
         *
         * **THE OWNER TOOK THEM BOTH ON 2026-11-29 AS `J20`: "Terminal for credit, pay what it is
         * now worth."** THIS LINE IS STILL AN AUDIT LINE AND STILL NOT A REFUSAL, which is exactly
         * what the ruling asked for: refusing HERE would re-break recording a genuine late payment
         * on a settled order, the regression the echo fix exists to close. The CREDIT is refused
         * one layer down, in `OrderFinancialService::markFinancialAsPaid()`, where both callers of
         * the credit inherit it -- so this handler still writes `payment_status`, still answers
         * success, and the wallet simply does not move. The deliberate route to the credit is the
         * existing `StoreFinanceController::addBalance()`, with an explicit amount and a reason.
         * The two measurements above are therefore the BEFORE figures; both now read 0.00, and
         * `SettledOrderPaymentCreditTest` carries them inverted.
         *
         * WHAT IS FIXED IS THAT ON THIS DOOR NOBODY COULD TELL. The same line has shipped on the
         * admin API twin (`Api\DashboardController`) since the echo fix, and that site's own
         * comment names THIS handler as the older and wider one -- behind the same `Manage Order`
         * ability, with no `delivered_status` predicate of any kind. GAP-257's recorded mitigation
         * is "an audit line already ships, so a double credit is reconstructible in the meantime";
         * it shipped on one of the two doors. The predicate is identical to the twin's so the two
         * traces are comparable. Under `J20` it is no longer duplicated at all: both doors read
         * the ONE copy, `SettledOrderRule::isSettled()`, and so does the credit guard -- see below.
         */
        /*
         * J20 -- THE PREDICATE IS ONE COPY NOW, AND IT IS WIDER.
         *
         * OWNER DECISION 2026-11-29. This read
         * `in_array((int) $order->delivered_status, [2, 3], true)`, and the same literal list lived
         * in the twin door -- so the rule had TWO copies, which is the drift this codebase records
         * as its own defect class. `SettledOrderRule::isSettled()` is the single copy, and the
         * credit refusal in `OrderFinancialService::markFinancialAsPaid()` reads the same one, so
         * the trace and the money rule cannot disagree about what "settled" means.
         *
         * AND THE WIDENING IS THE POINT, not tidiness. `Order::product_return()` -- the LINE-level
         * return -- does NOT move `delivered_status`; it stays 1, and writes `return_price` and
         * `final_price` down. The order-level `3` comes from `order_status_change()`'s `return`
         * arm, which leaves `final_price` alone. So TWO different things are called a return, and
         * the old list covered the one that does not touch the money while missing the one that
         * does. `delivered_status = 3 OR return_price > 0` is the platform's own wider test,
         * already used by `Api\ApiController`'s returned-orders query.
         */
        if (\App\Services\SettledOrderRule::isSettled($order->delivered_status, $order->return_price)
            && strcasecmp((string) $newPaymentStatus, $oldPaymentStatus) !== 0
        ) {
            \Illuminate\Support\Facades\Log::warning('Payment status changed on a settled order', [
                'order_id' => $order->id,
                'product_order_id' => $order->product_order_id,
                'store_id' => $order->store_id,
                'actor_id' => auth()->id(),
                'delivered_status' => (int) $order->delivered_status,
                /* J20: so an operator can tell a LINE-level return (delivered_status 1, a positive
                   return_price) from an order-level one. The two are different doors. */
                'return_price' => $order->return_price,
                'old_payment_status' => $oldPaymentStatus,
                'new_payment_status' => $newPaymentStatus,
            ]);
        }

        /*
         * `J57` -- AN UNEVIDENCED COD SETTLEMENT, ONCE THE APPROVED MECHANISM EXISTS.
         * =========================================================================================
         *
         * OWNER RULING, verbatim: **"COD payment settlement must not be represented as completed
         * without authoritative cash-collection evidence. Complete the approved collection and
         * settlement workflow rather than declaring the functionality complete through a disabled
         * door alone."** The owner REFUSED the engineering recommendation to leave COD settlement
         * unavailable and say so here in a comment.
         *
         * THE RULE IS ONE COPY AND THE CREDIT READS THE SAME ONE.
         * {@see \App\Services\CodSettlementRule} is asked here, by the admin API twin, and inside
         * `OrderFinancialService::markFinancialAsPaid()` -- which is `J20`'s own lesson, recorded
         * two guards above this one: a predicate written twice drifts, and one written in a single
         * caller is bypassable through the other.
         *
         * **THIS LINE NOW REFUSES, AND THE PARAGRAPH BELOW IS WHY IT DID NOT BEFORE 2026-12-04.**
         * `P04-COD-01` added `database/migrations/2026_12_04_000100_create_cod_collection_events_table.php`,
         * so `CodSettlementRule::mechanismIsAvailable()` answers true in any environment where that
         * migration has RUN, and this door then requires an authoritative collection event before it
         * will record `Paid` on a COD order. **No code here changed to achieve that** -- the rule was
         * already keyed on the schema, which is what the superseded paragraph predicted and what
         * `CodPaidAfterCreationTest` was inverted to pin in the promoting commit.
         *
         * **IT STILL ANSWERS NULL WHERE THE MIGRATION HAS NOT RUN, AND THAT IS `J20` RATHER THAN A
         * SOFTENED RULE.** That is not a hypothetical: decision D-15 gates every production
         * migration on verified backups and a restoration rehearsal, and the 2026-12-04 authorisation
         * says *"No production execution is authorized"* in terms -- so production is such an
         * environment until the owner acts. There, a merchant has no route to record a collection and
         * refusing this write would remove a legitimate action and put nothing in its place;
         * `OWNER-DECISION-PACKAGE.md`'s own `J57` measurement calls that "a worse product than the
         * hole". The MONEY is closed in both environments: the credit guard refuses an unevidenced
         * COD wallet credit whether or not the table exists, because "there is no event" is exactly
         * what an absent table means. Both halves are tested -- `CodSettlementWorkflowTest` drops the
         * table inside its own transaction to keep the unmigrated behaviour under measurement rather
         * than deleting the coverage when the migration landed.
         *
         * THE REFUSAL USES THIS DOOR'S OWN ENVELOPE. HTTP 200 with `status => false`, which is what
         * the detail page's AJAX already reads (`resources/views/order/view.blade.php`) and what
         * `OrderStatusChangeOwnershipTest` pins for the sibling route's not-found limb. NOT 401 --
         * the shipped Flutter admin app force-clears its session on any 401 -- and not 409, which
         * no caller of this route expects; decision `H3` keeps each door in its own client's shape.
         */
        $codRefusal = \App\Services\CodSettlementRule::refusalForAssertedSettlement($order, $newPaymentStatus);

        if ($codRefusal !== null) {
            \Illuminate\Support\Facades\Log::warning('COD settlement refused: no authoritative cash-collection evidence', [
                'order_id' => $order->id,
                'product_order_id' => $order->product_order_id,
                'store_id' => $order->store_id,
                'actor_id' => auth()->id(),
                'payment_type' => $order->payment_type,
                'old_payment_status' => $oldPaymentStatus,
                'new_payment_status' => $newPaymentStatus,
            ]);

            return response()->json([
                'status' => false,
                'message' => $codRefusal,
            ]);
        }

        $order->payment_status = $newPaymentStatus;
        $order->save();

        $return['status'] = 'success';
        $return['message'] = __('Payment status has been changed.');
        return response()->json($return);
    }

    public function orderDetails(Request $request)
    {
        try {
            $id = decrypt($request->route('id'));
            $order = Order::order_detail($id);
            $store = getStore($request->route('storeSlug'));
            $order_data = Order::where('id', $id)->where('store_id', $store->id)->first();
            if (!$order_data) {
                abort(404);
            }
            
            $order_note = OrderNote::where('order_id', $order['id'])
                ->where('note_type', 'to_customer')
                ->get();

            if (!empty($order['message'])) {
                return redirect()->back()->with('error', __('Order Not Found.'));
            }

            return view('front_end.pages.order-detail', compact('order', 'store','order_data', 'order_note'));
        } catch (DecryptException $e) {
            return redirect()->back()->with('error', __('Something was wrong.'));
        } catch (\Exception $e) {
            return redirect()->back()->with('error', __('Something was wrong.'));
        }
    }

    public function status_cancel(Request $request, $slug)
    {
        // CRITICAL, AND ANONYMOUS. This endpoint took `order_id` straight off the request
        // and had NO ownership check of any kind. Its route --
        // routes/customer.php:142 `POST {storeSlug?}/status-cancel` -- sits in the
        // storefront group whose only middleware is [ActiveTheme, themelanguage], so it
        // required no session at all. An anonymous caller who guessed a numeric order id
        // could cancel ANY order on the platform, in any store.
        //
        // AND IT INFLATED INVENTORY WITHOUT LIMIT. The stock-restore loop below used to run
        // BEFORE `$responce['status']` was examined, so it added `qty` back to every line
        // even when Order::order_status_change() REFUSED the cancellation. Repeating the
        // same request therefore kept adding stock: order_status_change rejects a second
        // attempt (`delivered_status != 0`, app/Models/Order.php), but the loop had already
        // run. One guessed id was an unbounded inventory-inflation primitive.
        //
        // THE CONTROL, following the pattern orderDetails() already uses on this same route
        // group (resolve the store from the slug, then filter and 404):
        //   1. the store must resolve from the slug;
        //   2. there must be an authenticated CUSTOMER -- this is a customer self-service
        //      action, not a public one;
        //   3. the order must belong to BOTH that store and that customer.
        //
        // DISCLOSED BEHAVIOUR: a GUEST order cannot be cancelled through this endpoint. That is
        // deliberate. Self-service cancellation of a guest order over an endpoint keyed on a
        // guessable integer is the vulnerability itself, not a feature; a guest cancellation has
        // to go through the merchant.
        //
        // SEC-INTAKE #188 CORRECTION. This used to be expressed as "`orders.customer_id` defaults
        // to 0, so a guest order can no longer be cancelled" -- and THAT ASSUMPTION IS FALSE for a
        // whole class of guest orders, which is how the rule leaked. Measured in
        // `app/Services/PaymentService.php:3019-3033`: a guest checkout whose billing e-mail
        // matches an existing customer of this store is written with that customer's REAL id and
        // `is_guest = 1`, because nobody is signed in. `customer_id` answers "whose record is this
        // attached to"; `is_guest` answers "was anybody signed in when it was placed". The rule
        // wants the second, so it now TESTS the second -- the same column
        // `App\Support\Marketing\RecoveryCandidates` already filters on.
        //
        // The e-mail match itself is NOT changed here and must not be: it is the returning-guest
        // flow, it follows from per-store e-mail uniqueness (an owner decision), and
        // `UnscopedCustomerEmailLookupTest::test_a_guest_checkout_still_finds_its_own_stores_customer`
        // pins it. What changes is only what THIS endpoint will act on.
        //
        // NOT A DISCLOSURE. The measured read paths hand the guest nothing of the matched
        // customer's: `Order::order_detail()` reads the `Customer` row and its `DeliveryAddress`
        // only inside the `else` of `if ($order->payment_type != 'POS')`, and `'POS'` is absent
        // from `getValidPaymentTypes()`, so a storefront order's billing and delivery fields come
        // from `order_billing_details` -- what the guest typed. This is an account-integrity
        // defect: the matched customer could cancel, and RESTOCK, an order they never placed.
        $store = getStore($slug);

        if (! $store) {
            abort(404);
        }

        $customer = auth('customers')->user();

        if (! $customer) {
            abort(403);
        }

        $order = Order::where('id', $request->order_id)
            ->where('store_id', $store->id)
            ->where('customer_id', $customer->id)
            // SEC-INTAKE #188: the fact the rule above actually depends on. A guest order carries
            // `is_guest = 1` whatever its `customer_id` happens to be.
            ->where('is_guest', 0)
            ->first();

        if (! $order) {
            abort(404);
        }

        /*
         * THIS ROUTE DOES ONE THING, AND UNTIL NOW IT DID WHATEVER IT WAS TOLD.
         *
         * `order_status` arrived from the request with no validation and went straight into the
         * shared `Order::order_status_change()`. Only that method's `cancel` arm carries an
         * idempotency guard (`delivered_status != 0`, app/Models/Order.php:637-641); its
         * `confirmed`, `pickedup`, `shipped` and `delivered` arms each set a date, save, and
         * return `success` UNCONDITIONALLY. The restore loop below is gated on
         * `$responce['status'] == 'success'` — so posting `order_status=confirmed` to a route
         * named `status-cancel` ran the restore loop, and ran it again on every repeat.
         *
         * MEASURED: five `confirmed` requests against one two-unit line added ten units of stock
         * that nobody returned. That is the SAME unbounded inventory-inflation primitive this
         * method's docblock above records as fixed — moving the loop inside the success branch
         * closed it for `cancel` and left it open for the four arms that always succeed. No test
         * saw it because every test posted `'cancel'`.
         *
         * THE REFUSAL IS HERE RATHER THAN IN `order_status_change()` DELIBERATELY. That method is
         * shared with the merchant admin and the two API doors, which legitimately set
         * `confirmed`, `pickedup`, `shipped` and `delivered`; adding guards there is a separate,
         * wider change. What is wrong is that a CUSTOMER self-service cancellation endpoint
         * accepts any lifecycle transition at all. Found by independent review of the E13
         * evidence-consult slice.
         */
        $requestedStatus = is_string($request->order_status) ? trim($request->order_status) : '';

        if ($requestedStatus !== 'cancel') {
            Log::warning('Customer cancellation endpoint refused a status it does not serve', [
                'order_id' => $order->id,
                'store_id' => $order->store_id,
                'customer_id' => $customer->id,
                'requested_status' => substr($requestedStatus, 0, 32),
            ]);

            $return['status'] = 'error';
            $return['message'] = __('This action is not available.');

            return response()->json($return);
        }

        $data['order_id'] = $order->id;
        $data['order_status'] = 'cancel';

        $responce = Order::order_status_change($data);

        // STOCK IS RESTORED ONLY IF THE CANCELLATION ACTUALLY SUCCEEDED. Moving this inside
        // the success branch is what makes the endpoint repeat-safe: a second attempt is
        // refused by order_status_change and now adds nothing.
        if ($responce['status'] == 'success') {
            $order_detail = Order::order_detail($request->order_id);

            /*
             * ATOMIC, AND TRANSACTIONAL. Each line was
             * `$model->stock += $item['qty']; $model->save();` -- the same
             * read-modify-write lost update App\Services\ProductStockService
             * exists to remove: two concurrent cancellations both read the same
             * stock and both wrote `stock + qty`, so the second overwrote the
             * first and a cancelled order's goods never came back.
             *
             * THE BOUNDARY COVERS THIS LOOP ONLY, deliberately. It does NOT
             * extend over the Order::order_status_change() call above, because
             * that method fires `event(new OrderPaymentStatus($order))`
             * (app/Models/Order.php:554) whose listeners send notifications --
             * an external HTTP call must never sit inside a transaction, and a
             * wallet listener behind GATE F must not be rolled back by a stock
             * failure either. The replay guard stays exactly where it was: this
             * loop still runs only on `$responce['status'] == 'success'`, which
             * a second attempt never reaches.
             *
             * The store predicate is new, for the same reason as in
             * restoreReturnedStock(): `product_id` comes out of the order's
             * product_json, so the previous unscoped lookup could add stock to a
             * product in another store.
             */
            /*
             * THE RESTORE NOW LIVES IN A TRAIT, BECAUSE FIVE OTHER DOORS NEEDED IT.  P4-F034.
             *
             * This loop was inline here and this was the ONLY door that ran it, so a merchant
             * cancelling through the order screen, the Flutter app or a courier webhook got no
             * stock back at all -- measured at 4 where 7 was due. See
             * App\\Http\\Controllers\\Concerns\\RestoresCancelledOrderStock for the census and for the
             * two markers the loop now consults, which it did not need while it had one caller.
             *
             * It stays in the CALLER rather than moving into Order::order_status_change(): that
             * method is what OrderReplacement::cancelAndReplace() calls, and the replacement pair
             * must net -N.
             */
            $this->restoreCancelledOrderStock($order, $order_detail['product'] ?? []);

            $return['status'] = 'success';
            $return['message'] = __('Order cancel successfully!');
            return response()->json($return);
        } else {
            $return['status'] = 'error';
            $return['message'] = $responce['message'];
            return response()->json($return);
        }
    }

    public function destroy(Order $order)
    {
        // SEC-F7. The 'Delete Order' permission was checked but ownership was
        // not, so the implicitly bound id was the only authorization token and
        // any holder deleted any store's order.
        $this->authorize('delete', $order);

        // The cascade was four unrelated statements; a failure part-way left
        // orphaned detail rows behind.
        \DB::transaction(function () use ($order) {
            OrderTaxDetail::where('order_id', $order->id)->delete();
            OrderCouponDetail::where('order_id', $order->id)->delete();
            OrderBillingDetail::where('order_id', $order->id)->delete();
            Order::where('id', $order->id)->delete();
        });

        return redirect()->back()->with('success', __('Order Delete succefully.'));
    }

    public function updateStatus(Request $request, $id)
    {
        // SEC-F7. No permission check and no tenant scope, and Order::find()
        // returned null for a bad id which the next line dereferenced into a
        // 500 (NEW-unauthenticated-500s).
        //
        // NOTE: OrderPolicy::updateStatus deliberately carries NO delivery-boy limb.
        // An earlier revision of this comment claimed it did; that was false and is
        // corrected here. A limb comparing $order->deliveryboy_id to $actor->id was
        // considered and refused for two reasons, recorded in OrderPolicy:74-91:
        // the actor here is type-hinted User (the web guard) while delivery boys
        // authenticate on the separate deliveryboy guard against the separate
        // delivery_boys table, so it could never fire; and the two id sequences are
        // unrelated and both start at 1, so it would have let a merchant whose
        // users.id collided with an order's deliveryboy_id change that order's
        // status in ANY store. The delivery-boy flow has its own guard and routes.
        $order = Order::findOrFail($id);

        $this->authorize('updateStatus', $order);

        /*
         * `P04-P4-03`. THIS DOOR ASSIGNED `delivered_status` AND ASKED THE STATE MACHINE NOTHING,
         * WHICH IS THE ONE THING `FulfilmentStateMachine::refusalForTargetState()`'s DOCBLOCK
         * FORBIDS IN TERMS: *"COMPOSE ALL THREE AT EVERY DOOR THAT ASSIGNS `delivered_status`
         * ITSELF"*. It is the quick-view modal's `Delivered` control
         * (`order/order_show.blade.php`), the THIRD merchant order surface -- the board and the
         * detail page were intersected with `permits()` under P4-F033 and this one was missed,
         * because `OrderBoardOffersOnlyPermittedMovesTest` names only those two.
         *
         * WHAT IT DID. `if ($order->delivered_status == 0)` wrote Delivered out of Pending and
         * nothing anywhere else -- then `$order->save()` and, unconditionally, *"Order Status
         * change successfully."*. The caller shows a toast on any 2xx
         * (`$(".delivered-button-status").click` in that view), so pressing it on a CANCELLED order
         * told the merchant the order had been delivered. Measured in Arabic too: the row stayed at
         * 2 and the response read *"تغيير حالة الطلب نجح"*.
         *
         * `0 -> 1` IS PERMITTED, so no illegal state was reachable; the hand-written guard agreed
         * with the matrix by coincidence on the single transition it performed. The cost was in the
         * other direction -- the matrix permits `delivered` out of 0, 4, 5, 6, 7 and 8, so five
         * legitimate moves were unreachable from this surface -- and in the lie.
         *
         * AN UNRECOGNISED FROM-STATE IS ADMITTED, which widens this door to such rows on purpose.
         * `refusalFor()` documents it: *"an unrecognised state is left as movable as it is today"*,
         * because `Api\ApiController` writes the literal `-` into this column and stranding rows
         * shipped code creates would be a new defect in place of a fix. Both integer doors take the
         * same posture.
         *
         * THE ECHO IS NOT A REFUSAL. An order already at Delivered is already where this push would
         * put it, so it answers success and writes nothing -- it does not re-stamp `delivery_date`,
         * which `ReturnWindowPolicy` runs the return clock off and which a second press would
         * otherwise move forward.
         *
         * HTTP 200 EITHER WAY, AND `status` IS ADDITIVE. The three keys this door has always
         * answered with are kept byte for byte; the caller's error branch only hides the loader, so
         * a refusal sent as 4xx would be a blank screen instead of a sentence. `status` =>
         * `success`/`error` with `message` is this controller's own established shape (see
         * `product_return()` above). Pinned by `OrderQuickViewDeliveredDoorTest`.
         */
        $alreadyDelivered = \App\Support\Orders\FulfilmentStateMachine::stateOf($order->delivered_status)
            === \App\Support\Orders\FulfilmentStateMachine::STATE_DELIVERED;

        $refusal = \App\Support\Orders\FulfilmentStateMachine::refusalForLeaving($order->delivered_status)
            ?? \App\Support\Orders\FulfilmentStateMachine::refusalForTargetState(
                $order->delivered_status,
                \App\Support\Orders\FulfilmentStateMachine::STATE_DELIVERED
            )
            ?? \App\Support\Orders\FulfilmentStateMachine::refusalFor(
                $order->delivered_status,
                \App\Support\Orders\FulfilmentStateMachine::DELIVERED
            );

        if ($refusal !== null) {
            return response()->json([
                'status' => 'error',
                'delivered_status' => $order->delivered_status,
                'delivery_date' => $order->delivery_date,
                'message' => $refusal,
            ]);
        }

        if (! $alreadyDelivered) {
            $order->delivered_status = 1;
            $order->delivery_date = Carbon::now();
            $order->save();
        }

        return response()->json([
            'status' => 'success',
            'delivered_status' => $order->delivered_status,
            'delivery_date' => $order->delivery_date,
            'message' => __('Order Status change successfully.')
        ]);
    }

    /**
     * S14 / order export. THIS CHECKED NO PERMISSION AT ALL -- any authenticated web principal
     * could download the whole order book as a spreadsheet, including a staff member whose role
     * grants no order permission whatsoever, while the order LIST they are refused sits behind
     * 'Manage Order' (index():483).
     *
     * IT IS NOT, HOWEVER, A CROSS-TENANT LEAK, and the finding that reached me said it was.
     * App\Exports\OrderExport::collection() does `Order::where('store_id', $store->id)` with
     * `$store = getStoreById(getCurrentStore())`, so the rows are already the caller's own
     * store's. Reporting it as cross-tenant would have overstated it; the real defect is that
     * the permission boundary around the order book had a file-shaped hole in it.
     *
     * Gated on 'Manage Order' -- the permission the order list already uses, seeded by
     * Utility::addNewData() and granted to the merchant role. No new name is introduced.
     * Operator-first because isAbleTo() has no super-admin bypass here.
     *
     * The empty-store guard also closes a 500: with no store context `getStoreById(null)` returns
     * null and OrderExport dereferences `$store->id`.
     */
    public function fileExport()
    {
        $user = auth()->user();
        // P1-SEC-11 criterion 3: this was already normalised but against a HARDCODED LITERAL rather
        // than the constant -- correct behaviour via a fourth copy of the decision.
        $isOperator = \App\Policies\UserPolicy::isOperator($user);

        if (!$user || (!$isOperator && !$user->isAbleTo('Manage Order'))) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        /*
         * P1-SEC-11 criterion 2: `empty(getCurrentStore())` is NOT the whole question, because the
         * helper hardcodes 1 for an operator with no `current_store` -- so this guard passes and
         * the export then resolved a store that may not exist. Ask whether the store RESOLVES, not
         * merely whether the helper returned something: a deployment whose stores do not start at
         * 1 (a deleted first store is enough) gave a 500 from OrderExport dereferencing null, and
         * where store 1 DOES exist and is not the operator's, `Order.xlsx` quietly held that
         * store's orders with nothing in the response naming it.
         */
        // F149: through `resolvedCurrentStoreId()`, which is this check extracted verbatim. The
        // reasoning above is why the helper tests BOTH conditions; it is kept here because this
        // is where it was learned.
        if ($this->resolvedCurrentStoreId() === null) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $fileName = 'Order.xlsx';
        return Excel::download(new OrderExport, $fileName);
    }

    public function additionalnote(Request $request, $slug)
    {
        $store = getStore($slug);
        if (!$store) {
            $return['html_data'] = null;
            $return['message'] = __('Store not found.');
            return response()->json($return);
        }
        
        $return['html_data'] = view('front_end.sections.additional_note', compact('slug'))->render();
        return response()->json($return);
    }

    public function order_assign(Request $request, DeliveryBoyNotificationService $notificationService)
    {
        $request->validate([
            'order_id' => 'required|integer|exists:orders,id',
            'delivery_boy' => 'required|integer|exists:delivery_boys,id',
        ]);

        // SEC-F7. The validate() above is INPUT validation, not authorization --
        // the clearest instance of that confusion in the codebase. Without the
        // authorize() below, any authenticated user reassigned any store's order
        // and, via the DeliveryEarning delete three lines down, destroyed
        // another store's financial records.
        $order = Order::findOrFail($request->order_id);

        $this->authorize('assign', $order);

        $deliveryBoy = \App\Models\DeliveryBoy::find($request->delivery_boy);

        /*
         * P1-PLT-08. THE SCOPE IS NOT THE CONTROL OF RECORD HERE, and driving this route is how that
         * turned up. `DeliveryBoy` is allowlisted now, so the `find()` above returns null for another
         * merchant's driver -- but the write three lines down took `$request->delivery_boy` VERBATIM,
         * not `$deliveryBoy->id`, so the order was still stamped with the foreign driver's id. The
         * validator does not stop it either: `exists:delivery_boys,id` runs on the query BUILDER, which
         * global scopes do not touch, so a cross-store id passes validation. Only the commission block
         * below depended on the lookup, and it simply went quiet.
         *
         * So the refusal has to be explicit. For the platform operator the scope is bypassed, so this
         * resolves any driver and the limb is inert for them.
         */
        if ($deliveryBoy === null) {
            \Log::warning('Order assignment refused: the delivery boy is not in a store this caller owns', [
                'order_id' => $order->id,
                'delivery_boy' => $request->delivery_boy,
                'user_id' => \Auth::id(),
            ]);

            /*
             * 403 AND JSON, matching the shape this route already produces: `authorize('assign', ...)`
             * four lines up throws an AuthorizationException, and the success arm returns JSON, so a
             * redirect would be the odd one out on an AJAX endpoint.
             *
             * AND THE MERCHANT IS SHOWN IT, which the first cut got wrong twice over. That cut said the
             * refusal was unreachable without tampering "because the dropdown is built from the order's
             * own store (OrderController:535)". It is not: :533-535 reads `getStoreById(getCurrentStore())`
             * -- the caller's CURRENT store, not the order's. Both are the caller's, so there is no
             * isolation defect, but a multi-store merchant viewing an order in a non-current owned store
             * is offered the CURRENT store's drivers, so the refusal is reachable by ordinary use. The
             * AJAX caller had a `success` callback and no `error` one (the same gap P1-SEC-34 found in
             * SpamPrevent's widget), so the merchant would have seen nothing at all; the callback is
             * added in resources/views/order/view.blade.php.
             */
            return response()->json([
                'status' => 'error',
                // "not one of your stores'" rather than "not in this store": the predicate the scope
                // applies is the caller's OWNED stores, which is wider than OrderPolicy::sameStore()'s
                // current-store test. Saying "this store" overstated what was checked (review N4).
                'message' => __('That delivery boy is not one of your stores\' drivers.'),
            ], 403);
        }

        if ($order->deliveryboy_id != $request->delivery_boy) {
            \App\Models\DeliveryEarning::where('order_id', $order->id)->delete();
        }

        /*
         * The RESOLVED driver, not the request value (review N3).
         *
         * MEASURED AS AN EQUIVALENT MUTANT, and recorded as that rather than claimed as a fix: putting
         * `$request->delivery_boy` back here fails no test, and it should not, because the two cannot
         * differ. The row was fetched BY that id, so they agree numerically; and the shape that would
         * separate them on MySQL -- a junk-suffixed `'7abc'`, which `WHERE id = ?` coerces to row 7 while
         * the write stores the string -- is rejected by this handler's own `'delivery_boy' =>
         * 'required|integer|exists:delivery_boys,id'` before any of this runs.
         *
         * It is changed anyway because the guard above exists precisely because this line used to read
         * request input, and leaving it reading request input makes the next person re-derive that
         * equivalence argument from scratch.
         */
        $order->deliveryboy_id = $deliveryBoy->id;
        $order->save();

        $shippingMethod = \App\Support\Shipping\OrderShippingMethod::methodForStore($order->delivery_id, $order->store_id); // P04-RET-01 RESIDUAL: the fourteenth reader. `ShippingMethod` is not in `scoped_models`, and this row's `method_name` is the WHOLE gate on the driver's commission -- see `OrderShippingMethod::methodForStore()` for the arithmetic in both directions. Kept to ONE LINE so no `OrderController.php:<n>` citation moves.

        if (
            $shippingMethod &&
            $deliveryBoy &&
            \App\Support\Shipping\ShippingMethodKind::ofForDriverCommission($shippingMethod) === \App\Support\Shipping\ShippingMethodKind::LOCAL_PICKUP && // GAP-1421: the identity the two PRICING doors already read, with the lenient legacy name this gate has always accepted preserved -- see ShippingMethodKind::ofForDriverCommission() for why that lenience is kept and what the one behaviour change is. Kept to ONE LINE so no `OrderController.php:<n>` citation moves.
            $deliveryBoy->is_commission_enabled == 1
        ) {
            $commissionPercentage = (float) ($deliveryBoy->commission_percentage ?? 0);
            $shippingCost = (float) ($order->delivery_price ?? 0);

            /*
             * P1-SEC-42 -- ONE COMMISSION ROW PER ORDER. Re-submitting the SAME driver used to
             * credit the driver again, every time.
             *
             * The cleanup above is gated on a CHANGE of driver
             * (`if ($order->deliveryboy_id != $request->delivery_boy)`). The insert below was
             * gated on nothing of the kind, so an UNCHANGED driver skipped the delete and still
             * inserted. MEASURED through this route, with a `local pickup` method, delivery_price
             * 20 and a driver at 10%: 1 POST -> 1 row / 2.00; 2 POSTs -> 2 rows / 4.00; 3 POSTs ->
             * 3 rows / 6.00, where 2.00 is what is owed. A merchant double-clicking the assign
             * button, or the AJAX caller retrying, is enough.
             *
             * It was LATENT while `delivery_earnings` was declared by no migration -- the insert
             * answered 500 to every caller -- and became LIVE the moment GATE F's
             * 2026_11_02_000600_create_delivery_earnings_table.php landed. Found by independent
             * review of the GATE F wave-4 diagnosis and re-measured before being changed.
             *
             * WHY `exists()` AND NOT AN UNCONDITIONAL DELETE OR `updateOrCreate`. Both of those
             * also fix the duplication, and both LOSE MONEY STATE: a row already moved to
             * `paid` would be deleted and re-created, or overwritten, as `pending`. Doing nothing
             * when the earning is already recorded is the only one of the three that is idempotent
             * in the `status` column too. Evaluated here -- AFTER the delete -- so a genuine driver
             * change still replaces the row: the delete removes it, `exists()` is false, and the
             * new driver's earning is written.
             *
             * `DeliveryEarning` is one of the models that are NOT `Cachable` (CLAUDE.md keeps the
             * census; this comment deliberately does not restate it), so this read sees
             * the delete above rather than a cached pre-delete row.
             */
            $alreadyRecorded = \App\Models\DeliveryEarning::where('order_id', $order->id)->exists();

            if ($commissionPercentage > 0 && $shippingCost > 0 && ! $alreadyRecorded) {
                $earningAmount = ($shippingCost * $commissionPercentage) / 100;

                \App\Models\DeliveryEarning::create([
                    'delivery_boy_id'       => $deliveryBoy->id,
                    'order_id'              => $order->id,
                    'shipping_method_id'    => $shippingMethod->id,
                    'shipping_cost'         => $shippingCost,
                    'commission_percentage' => $commissionPercentage,
                    'commission_amount'     => $earningAmount,
                    'status'                => 'pending',
                ]);
            }
        }

        if ($order && $deliveryBoy) {
            try {
                $notificationService->orderAssigned($order, $deliveryBoy);
            } catch (\Exception $e) {
                Log::error('Failed to send delivery boy notification in order_assign', [
                    'order_id' => $order->id,
                    'delivery_boy_id' => $deliveryBoy->id,
                    'error' => $e->getMessage()
                ]);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => __('Order assigned successfully.')
        ]);
    }

    /**
     * P2-04-10. THE PERMISSION WAS FROM THE WRONG DOMAIN, and that single word did three things.
     *
     * This view's only content is ORDERS -- `Order::where('store_id', getCurrentStore())` -- and
     * it was gated on `isAbleTo('Manage Products')`. Measured, by driving it:
     *
     *   * a staff member holding `Manage Products` and NO order permission got **200** and read
     *     every order in the store -- while being REFUSED the order list itself (`GET order` =
     *     302), so the same principal could not open the list and could open a grid of the same
     *     rows. Intra-tenant, not cross-tenant: `getCurrentStore()` reads the authenticated
     *     user's own `current_store`, so the predicate is a real store scope. What breaks is
     *     privilege separation INSIDE one store, and what it discloses is customer names and
     *     mobile numbers;
     *   * a staff member holding `Manage Order` got **302 "Permission denied."** -- for the
     *     "Grid View" button that `resources/views/order/index.blade.php:18` renders for them,
     *     inside a page they reached legitimately;
     *   * the platform operator got **302** as well, because a bare `isAbleTo()` refuses them.
     *     There is no super-admin bypass in this codebase; the rule is recorded three times over.
     *
     * `mayUseOrderScreen('Manage Order')` is `index()`'s own gate -- this view is an alternative
     * presentation of the same list -- and it tests the operator first, through the one helper,
     * rather than adding a fourth spelling of that decision.
     *
     * THE WRONG NAME WAS A COPY-PASTE: `ProductController.php:4373` carries the identical shape
     * on a product surface, where `Manage Products` is the RIGHT name and the missing
     * operator-first limb is still wrong. Named here so the next pass fixes the source and not
     * only this copy.
     */
    public function order_grid_view(Request $request)
    {
        if ($this->mayUseOrderScreen('Manage Order')) {
            // F149. THE SAME UNGUARDED PREDICATE as the list had, on the alternative view of the
            // same data -- `where('store_id', null)` is `WHERE store_id IS NULL`. Fixing only the
            // DataTable would have left this reachable at `order-grid`.
            $storeId = $this->resolvedCurrentStoreId();

            if ($storeId === null) {
                return redirect()->back()->with('error', __('No store is selected.'));
            }

            /*
             * P2.5-ORD-10. THE CARD VIEW NOW HONOURS THE FILTERS IT ARRIVES WITH.
             *
             * This method took a `Request` and never read it. The whole query was
             * `Order::where('store_id', $storeId)->orderBy('created_at','desc')->paginate(16)`,
             * and `resources/views/order/grid.blade.php` carried no filter, search or sort control
             * at all -- grep count 0 for `ss-select`/`ss-input` in all 302 lines. So a merchant
             * who filtered the list to "returns, last 7 days" and clicked the cards icon got EVERY
             * order in the store, with no warning and no way to re-filter, and no way to reach a
             * specific order from this screen.
             *
             * THE AGGRAVATOR MADE IT LOOK LIKE THE LIST'S FAULT. `index()` restores a remembered
             * filter from `TableFilterMemory` even on a bare `/order`, so list -> cards -> list
             * came back filtered while the cards never were -- and nothing on the card screen
             * stated its scope.
             *
             * ONE IMPLEMENTATION, NOT A SECOND ONE. The ORDER BOARD already solved this the right
             * way: `order_kanban()` builds its rows from `(new OrderDataTable())->query(new
             * Order())` with the comment "calling it rather than re-reading the `ss_*` parameters
             * here is what makes 'the board and the list agree' a property of one implementation
             * instead of a coincidence between two". This is the same call. It carries the store
             * predicate, F149's `1 = 0` refusal for a principal with no store, and every `ss_*`
             * filter -- including any added later -- without this handler knowing one of their
             * names. `applyFilters()` adds only `where` limbs, so it can only narrow.
             *
             * THE GUARD ABOVE STAYS. `resolvedCurrentStoreId()` refuses before the query, which is
             * where the owner's requirement is met; the DataTable's own predicate is the second
             * layer, exactly as on the list and the board.
             *
             * `withQueryString()` IS NOT COSMETIC. 16 cards a page: without it page 2 of a
             * filtered set is unfiltered, which is worse than no filter at all because the first
             * page looked right.
             *
             * `CustomerData` IS EAGER-LOADED for the same reason the board does it: each card
             * reads the buyer's name, and lazy loading it is one query per card.
             */
            $orders = (new \App\DataTables\OrderDataTable())
                ->query(new Order())
                ->with(['CustomerData'])
                ->paginate(16)
                ->withQueryString();

            return view('order.grid', compact('orders'));
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * HOW MANY CARDS ONE COLUMN MAY DRAW. Not a tuning knob: it is the point past which the
     * board stops being a glance and becomes a list the merchant already has, and the header
     * keeps the true count beside a link to the rest so the truncation is visible rather than
     * silent.
     */
    private const BOARD_COLUMN_CAP = 50;

    /**
     * P2-04-7 / WS E — THE ORDER BOARD (Kanban).
     *
     * A PRESENTATION OF THE EXISTING DATA AND NOTHING ELSE. Three things it deliberately does not
     * do, because the brief forbids each of them:
     *   - it creates NO update path. A card's status control posts to `order.status.change`, the
     *     same route the detail page uses, whose handler reads the id from the ROUTE SEGMENT,
     *     checks `OrderPolicy::allow('updateStatus')` operator-first and then `sameStore`, and
     *     whose cancel limb is a MONEY WRITE that `OrderObserver` forwards to
     *     `OrderFinancialService`. A second writer would have to re-earn all of that.
     *   - it touches no stock and no payment. It reads.
     *   - it reuses the SAME filter vocabulary as the list, so a board and a list carrying the
     *     same query string show the same orders.
     *
     * THE COLUMNS ARE THE FULFILMENT STAGES, AND TWO STATUSES ARE DELIBERATELY NOT COLUMNS.
     * `orders.delivered_status` holds NINE values and ledger F0 records that two of them are not
     * fulfilment states at all: 7 is Partially Paid (a PAYMENT state) and 8 is Pre Order (an
     * ORDER TYPE). A board that rendered them as pipeline stages would assert a delivery stage
     * that does not exist -- so they are grouped separately, labelled as what they are, and the
     * orders in them stay reachable. The filter bar already makes the same distinction with its
     * optgroup; this is the same honesty in a different shape.
     */
    public function order_kanban_view(Request $request)
    {
        if (! $this->mayUseOrderScreen('Manage Order')) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        // F149. Refuse before the query: `where('store_id', null)` is `WHERE store_id IS NULL`.
        $storeId = $this->resolvedCurrentStoreId();

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store is selected.'));
        }

        /*
         * THE LIST'S OWN FILTERS, through the DataTable's own `applyFilters()`. Calling it rather
         * than re-reading the `ss_*` parameters here is what makes "the board and the list agree"
         * a property of one implementation instead of a coincidence between two.
         */
        $query = (new \App\DataTables\OrderDataTable())
            ->query(new Order())
            ->with(['CustomerData']);

        /*
         * THE COUNTS ARE AN AGGREGATE AND THE CARDS ARE CAPPED, and the two halves are separate
         * on purpose.
         *
         * THIS USED TO BE `$orders = $query->get()` -- the WHOLE filtered result set, with no
         * `limit` anywhere: `OrderDataTable::query()` adds only an eager load, an `orderBy` and
         * the store predicate, and `applyFilters()` adds only `where` limbs. Each row then drew
         * one card, and a card is not cheap: `CustomerData` lazy-loaded, `Order::find()` and
         * `getAdminAllSetting()` inside `order_currency_format_with_sym()`, plus a
         * `Crypt::encrypt()`. So N orders cost ~4N round trips on the one screen a busy merchant
         * leaves open, and at volume it does not render slowly -- it exhausts memory, and a board
         * that will not load shows ZERO orders.
         *
         * `toBase()->reorder()` IS LOAD-BEARING, not tidying. `query()` applies
         * `orderBy('created_at', 'desc')`; carried into a GROUP BY that is accepted by SQLite --
         * which is what the suite runs -- and REFUSED by MySQL under ONLY_FULL_GROUP_BY, which is
         * what production runs. A green Feature run cannot see that, so the clause is dropped
         * here rather than relied upon to be harmless.
         */
        $counts = (clone $query)->toBase()->reorder()
            ->select('delivered_status', DB::raw('count(*) as c'))
            ->groupBy('delivered_status')
            ->pluck('c', 'delivered_status')
            /*
             * THE KEY IS THE RAW STATUS, NOT `(int) $s`, AND THE CAST WAS A MEASURED DEFECT: the
             * board COUNTED an order it could never DRAW.
             *
             * `Api\ApiController` writes the literal `'-'` into `orders.delivered_status` for a
             * storefront order placed without one. `(int) '-'` is 0, so the cast FOLDED such a row
             * into the Pending column's count -- its header read `(1)` and a spurious "See all 1 in
             * the list" overflow link appeared -- while the bucket query below is
             * `where('delivered_status', $status)` and `'-' = 0` is FALSE on both engines, so no
             * card rendered there. A merchant saw a column claiming an order they could not open.
             *
             * DROPPING UNKNOWN VALUES WOULD HAVE BEEN WRONG, and a first draft of this fix did
             * exactly that before `OrderKanbanTest::test_an_unknown_status_is_shown_rather_than_
             * dropped` refused it. This board has an ESTABLISHED rule in the opposite direction:
             * the loop below iterates `$counts->keys()` precisely because that is "every value the
             * table actually holds", so a status the pipeline does not name still gets its own
             * bucket and stays reachable. Routing the count through
             * `FulfilmentStateMachine::stateOf()` -- which answers null outside 0..8 -- would have
             * removed that back door and stranded the row completely, trading a wrong count for a
             * missing order.
             *
             * KEEPING THE RAW KEY SATISFIES BOTH RULES AT ONCE and is the whole fix: `'-'` gets its
             * own entry, so the back door renders it, AND Pending's count no longer includes it.
             * PHP converts a numeric string key to an int on insertion, so the integer lookups at
             * `$bucket(...)` below are unaffected -- which is what the cast was there for.
             *
             * GAP-254's REMAINING HALF IS A PRODUCT DECISION AND IS NOT SETTLED HERE: what such a
             * bucket should be LABELLED, given its heading is derived from a status vocabulary that
             * does not contain the value. Today it falls through to the board's existing
             * unknown-status handling, which is the behaviour the test above pins.
             */
            ->mapWithKeys(fn ($c, $s) => [$s => (int) $c]);

        $pipeline = [
            HomeController::ORDER_STATUS_PENDING,
            HomeController::ORDER_STATUS_CONFIRMED,
            HomeController::ORDER_STATUS_PICKED_UP,
            HomeController::ORDER_STATUS_SHIPPED,
            HomeController::ORDER_STATUS_DELIVERED,
            HomeController::ORDER_STATUS_CANCEL,
            HomeController::ORDER_STATUS_RETURN,
        ];

        // F0: a payment state and an order type, not stages.
        $notStages = [
            HomeController::ORDER_STATUS_PARTIALLY_PAID,
            HomeController::ORDER_STATUS_PRE_ORDER,
        ];

        /*
         * ONE BOUNDED QUERY PER NON-EMPTY BUCKET.
         *
         * `clone $query`, NEVER a mutated `$query`, and not `Order::query()` either. `Order` is in
         * no `scoped_models` list and registers no `StoreScope`, so the `where('store_id', ...)`
         * (and the `whereRaw('1 = 0')` refusal limb) that `OrderDataTable::query()` installed is
         * the ONLY thing keeping another merchant's orders off this board -- a rebuilt builder
         * loses it, and a mutated one stacks nine contradictory `delivered_status` predicates so
         * every column after the first renders empty, which looks exactly like a working cap.
         *
         * GUARDED ON THE AGGREGATE so an empty column costs no query at all: the typical board is
         * five orders in two statuses, and firing nine bucket queries at it would turn one query
         * into ten to fix a problem it does not have.
         */
        /*
         * NOT `fn (int $status)`, because the column holds values that are not integers and the
         * aside below is documented to name them "with their raw value". `Api\ApiController` writes
         * the literal `'-'`; an `int` hint coerced it to 0 here, so the bucket asked
         * `where('delivered_status', 0)` -- which `'-' = 0` does not satisfy on either engine -- and
         * the row drew no card. The pipeline statuses still arrive as ints and are unaffected.
         */
        $bucket = fn ($status) => ($counts[$status] ?? 0) === 0
            ? collect()
            : (clone $query)->where('delivered_status', $status)->limit(self::BOARD_COLUMN_CAP)->get();

        $columns = [];

        foreach ($pipeline as $status) {
            $columns[$status] = $bucket($status);
        }

        $aside = [];

        foreach ($notStages as $status) {
            $aside[$status] = $bucket($status);
        }

        /*
         * ANY OTHER VALUE IS SHOWN, NOT DROPPED. If a tenth status is ever written, a board that
         * silently omitted it would hide live orders from the only screen a merchant is looking
         * at -- the same failure mode as a filter offering 0..6. They go to the aside with their
         * raw value named, which is visible and reportable rather than invisible.
         */
        /*
         * AND THE AGGREGATE IS THE DISCOVERY MECHANISM. Iterating a fixed list of nine known
         * statuses would never ask about `delivered_status = 99`, and that order would vanish --
         * which is the failure this loop exists to prevent, so the cap must not reintroduce it by
         * the back door. `$counts->keys()` is every value the table actually holds.
         */
        foreach ($counts->keys() as $status) {
            /*
             * THE CAST THAT USED TO BE HERE IS THE SECOND HALF OF GAP-254, and it defeated the very
             * loop it sat in. `(int) '-'` is 0, and 0 IS in `$pipeline` -- so the condition below
             * was false, no aside bucket was built, and an order carrying the literal `'-'` was
             * counted (before the key fix above) and never drawn. The back door worked for 99,
             * which casts to 99 and is outside the pipeline, and failed for the one value a shipped
             * handler actually writes.
             *
             * The comment immediately above says these rows "go to the aside with their raw value
             * named". The cast contradicted that sentence two lines later, so the fix is to honour
             * the stated intent rather than to add a rule: no cast, strict comparison against the
             * pipeline, raw key into `$aside`. PHP converts a numeric string key to an int on
             * insertion, so a status of `'4'` still matches the pipeline's `4` and cannot
             * accidentally open a second bucket.
             */
            if (! in_array($status, $pipeline, true) && ! array_key_exists($status, $aside)) {
                $aside[$status] = $bucket($status);
            }
        }

        return view('order.kanban', [
            'ssColumns' => $columns,
            'ssAside' => $aside,
            'ssPipeline' => $pipeline,
            // The TRUE counts, so a capped column cannot claim the cap is the whole pipeline.
            'ssCounts' => $counts,
            // Every status, including the aside and any unknown one: summing only the seven
            // pipeline statuses would tell a store whose orders are all Partially Paid that it
            // has none, and the view's empty branch would then suppress the board entirely.
            'ssTotal' => (int) $counts->sum(),
        ] + $this->orderAttentionCounts());
    }

    private function getFrontThemeUrl($store)
    {
        $enable_storelink = Utility::GetValueByName('enable_storelink', $store->id);
        $enable_domain = Utility::GetValueByName('enable_domain', $store->id);
        $enable_subdomain = Utility::GetValueByName('enable_subdomain', $store->id);
        $domains = Utility::GetValueByName('domains', $store->id);
        $subdomain = Utility::GetValueByName('subdomain', $store->id);

        if ($enable_domain == 'on') {
            return 'https://' . $domains;
        } elseif ($enable_subdomain == 'on') {
            return 'https://' . $subdomain;
        } elseif ($enable_storelink) {
            return env('APP_URL');
        } else {
            return env('APP_URL');
        }
    }
}