<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Utility;
use App\Models\Store;
use App\Models\Product;
use App\Models\Order;
use App\Models\PurchasedProducts;
use App\Models\DeliveryAddress;
use App\Models\{Tax, TaxMethod, TaxOption};
use App\Models\OrderTaxDetail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PosController extends Controller
{
    /** The value a claim holds while the sale is being written. */
    private const POS_SALE_WRITING = 'writing';

    /**
     * How long one till sale's claim survives.
     *
     * Long enough to cover a double-click, a retried submit and the window in which a cashier
     * would plausibly press PAY again believing the first press failed. Short enough that a
     * genuine second sale of an identical basket -- two customers buying the same one item, at
     * the same till, minutes apart -- is not refused.
     */
    private const POS_SALE_CLAIM_SECONDS = 120;

    /**
     * F269 — THE TILL SALE WAS NOT IDEMPOTENT, AND THE CART WAS NEVER CONSUMED.
     *
     * `store()` read the basket from `session('pos_' . getCurrentStore())`, decremented stock,
     * wrote an `Order` and its `PurchasedProducts` — and the line that clears the basket was
     * COMMENTED OUT. The only code that cleared it lived in `printView()`, a different request on
     * a GET route fired by a second handler on the same click, whose response nothing checks.
     *
     * So a second PAY press re-sold the same basket: a second order, and stock decremented again.
     *
     * UNCOMMENTING THE CLEAR IS NOT THE FIX, and the owner's directive says so explicitly.
     * It closes the sequential replay and does nothing about two requests in flight at once: both
     * read the basket before either writes, both pass, and the session write-back of whichever
     * finishes last restores the basket for a third. Sessions are last-writer-wins without a lock.
     *
     * THE CONTROL IS AN ATOMIC CLAIM, taken before any stock moves and released only on a path
     * that wrote nothing. `Cache::add()` is a single atomic put-if-absent — on the production
     * `database` store it is an INSERT against a unique key, so exactly one of two concurrent
     * requests can take it. This is the same mechanism F226 uses for the admin API's order
     * intake, deliberately: one idempotency primitive in this codebase, not two.
     *
     * THE FINGERPRINT IS SERVER-DERIVED. It hashes the resolved store, the authenticated cashier
     * and a canonical form of the BASKET ITSELF — never caller input alone, which this project's
     * standing rule forbids and which would let one till evict another's claim. Two tills in one
     * store ringing up identical baskets are separate claims because the cashier differs; the
     * same till ringing the same basket twice inside the window is the double submit this exists
     * to stop.
     *
     * WHAT IT DOES NOT COVER, stated rather than implied: the cache is not durable. An eviction,
     * or a replay arriving after the TTL, is not refused by this. That is the same bound F226
     * records, and the same upgrade path — a persisted claim table — if the owner ever wants it.
     * What makes the bound tolerable here is that the basket is now genuinely consumed on
     * success, so a late replay has nothing to sell.
     *
     * ---------------------------------------------------------------------------------------------
     * THE PRESS ID IS IN THE FINGERPRINT, AND THE FIRST VERSION OF THIS CHANGE LEFT IT OUT.
     *
     * Independent review caught it, and the hole it left was WORSE than the defect being fixed.
     * Keyed on basket content alone, two separate walk-ins each buying one unit of the same SKU at
     * the same till 90 seconds apart hash identically — the POS screen posts byte-identical fields
     * (the `data:` payload of `pos/index.blade.php`'s `.payment-done-btn` click handler: `vc_name`,
     * `store_id`, `discount`, `price`). So the SECOND customer's sale was answered as a replay:
     * cash taken, no order row, no stock decrement, and a printed invoice for the FIRST sale. That
     * loses a sale silently, which is the opposite failure from the one this exists to stop.
     *
     * `new_pos_id_<store>` closes it, and it already existed: `create()` writes it each time the
     * payment modal is opened (:123-125), and `store()` reads and forgets it (:429-430). Two
     * presses of the SAME modal share it — including the concurrent pair, because neither has
     * saved its forget when the other reads — while the next customer's modal gets a new one. The
     * claim is therefore per-PRESS rather than per-basket, which is what idempotency means here.
     *
     * ITS GRANULARITY IS ONE SECOND (`create()` stores `time()`), so two modals opened inside the
     * same second still collide. A one-second window instead of a two-minute one, recorded rather
     * than hidden. If the press id is missing — a basket posted without the modal ever being
     * opened — the component is the empty string and the claim degrades to content-addressed,
     * which still refuses the concurrent duplicate.
     * ---------------------------------------------------------------------------------------------
     */
    private function posSaleFingerprint(
        array $sales,
        int $storeId,
        int $userId,
        $price,
        $discount,
        $pressId = null
    ): string {
        $lines = [];

        foreach ($sales as $line) {
            $lines[] = [
                'id' => (string) ($line['id'] ?? ''),
                'quantity' => (string) ($line['quantity'] ?? ''),
                /* `orignal_price` (sic) IS THE KEY THE CART REALLY WRITES. An earlier version of
                   this method read `$line['price']`, which `ProductController::addToCart()`
                   (:5035-5054) never creates — so that component was the empty string for every
                   real basket and the per-line price was not in the hash at all. Found by
                   independent review. */
                'price' => (string) ($line['orignal_price'] ?? ''),
                'variant_id' => (string) ($line['variant_id'] ?? ''),
            ];
        }

        /* Sorted, so the same basket assembled in a different order is the same basket. */
        usort($lines, fn ($a, $b) => [$a['id'], $a['variant_id']] <=> [$b['id'], $b['variant_id']]);

        /* A NON-SCALAR `discount` OR `price` WOULD HAVE THROWN HERE. `discount[]=1` on the request
           makes `(string) $discount` an "Array to string conversion" ErrorException. It throws
           before the claim and before any write, so it is fail-closed — but a 500 is not an
           answer, and the only caller who can send it already holds `Create Pos`. */
        $scalar = fn ($v) => is_scalar($v) ? (string) $v : '';

        return 'pos_sale:' . hash('sha256', json_encode([
            'store' => $storeId,
            'cashier' => $userId,
            'press' => $scalar($pressId),
            'price' => $scalar($price),
            'discount' => $scalar($discount),
            'lines' => $lines,
        ]));
    }

    public function index()
    {
        if (auth()->user() && auth()->user()->isAbleTo('Manage Pos')) {

            $settings = getAdminAllSetting();

            $tax_option = TaxOption::where('store_id', getCurrentStore())
            ->pluck('value', 'name')->toArray();
            
            $customers = Customer::where('store_id', getCurrentStore())->where('status',1)->get()->pluck('first_name', 'first_name');
            $customers->prepend(__('Walk-in-customer'), '');
            return view('pos.index',compact('customers', 'settings','tax_option'));
        }
        else{
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * THE TILL'S CUSTOMER AND THEIR ADDRESS, both derived from the SIGNED-IN PRINCIPAL.
     *
     * One shared predicate for the three doors that resolve a named customer at the till --
     * `create()`, `store()` and `printView()` -- which until 2026-12-01 each carried their own copy
     * of two statements with three defects between them. The copies are what made the defects
     * survive: a fix to one would have left the other two. `ApiController::resolveStoreCustomer()`
     * is the same shape on the storefront side.
     *
     * WHAT CHANGED, AND WHY EACH PART, measured by `PosCustomerAddressTenancyTest`:
     *
     *   1. THE STORE COMES FROM `getCurrentStore()`, NOT FROM `$request->store_id`. The old copies
     *      keyed both statements on a caller-supplied value while the SAME METHOD used
     *      `getCurrentStore()` for its session key, its store lookup and its tax options. For an
     *      ordinary merchant the request value could not actually reach another tenant -- `Customer`
     *      is scoped, so a foreign `store_id` made the FIRST statement miss and the handler raised
     *      on the null before the address was queried -- but `CLAUDE.md` is explicit that a
     *      predicate built from caller input is not a tenant check, and it stopped being inert for
     *      a principal the scope does not narrow: `StoreScope::MODE_SUPER_ADMIN` adds no predicate
     *      at all, so the platform operator working in one store could compose ANOTHER store's
     *      shopper onto this store's sale and receipt. That is misattribution of a real sale rather
     *      than a privilege escalation -- the operator's cross-store visibility is deliberate -- and
     *      it is closed by asking the principal rather than the request.
     *
     *   2. THE ADDRESS IS MATCHED ON `customer_id`, NOT ON `id`. The old copies read
     *      `DeliveryAddress::where('id', $customer_detail->id)`, i.e. an ADDRESS's primary key
     *      against a CUSTOMER's, although `delivery_addresses` carries a `customer_id` column with
     *      a foreign key on it. Measured: a customer who HAS an address in this store got a panel
     *      whose "Shipped To" read `-`, because the address's own id is not the customer's; and
     *      `store()` wrote that address id into `purchased_products.customer_id`. The row the old
     *      shape returned was whichever address happened to share a number.
     *
     *   3. A NAME THAT MATCHES NOTHING RETURNS NULLS instead of raising. `$customer_detail->id` was
     *      dereferenced with no null check, so one mistyped name at the till was an HTTP 500 on
     *      `pos/create` and on `printview/pos`. Both callers below treat a null customer exactly as
     *      they already treated "no name given": a walk-in sale.
     *
     * @return array{0: ?\App\Models\Customer, 1: ?\App\Models\DeliveryAddress}
     */
    private function tillCustomerAndAddress(?string $name): array
    {
        $storeId = getCurrentStore();

        if (empty($name) || empty($storeId)) {
            return [null, null];
        }

        $customer = Customer::where('first_name', $name)->where('store_id', $storeId)->first();

        if ($customer === null) {
            return [null, null];
        }

        return [
            $customer,
            DeliveryAddress::where('customer_id', $customer->id)->where('store_id', $storeId)->first(),
        ];
    }

    public function create(Request $request)
    {
        if (auth()->user() && auth()->user()->isAbleTo('Create Pos')) {

            $sess = session()->get('pos_' . getCurrentStore());
            if (isset($sess) && !empty($sess) && count($sess) > 0) {
                $user = auth()->user();
                $settings = getAdminAllSetting();
                [$customer_detail, $customer] = $this->tillCustomerAndAddress($request->vc_name);
                $new_pos_id = time();
                $session_key = 'new_pos_id_' . getCurrentStore();
                session()->put($session_key, $new_pos_id);

                $store = getStoreById(getCurrentStore());
                $details = [
                    'pos_id' => time(),
                    'customer' => $customer != null ? $customer->toArray() : [],
                    'store' => $store != null ? $store->toArray() : [],
                    'user' => $user != null ? $user->toArray() : [],
                    'date' => date('Y-m-d'),
                    'pay' => 'show',
                ];
                if (!empty($details['customer']) || !empty($customer_detail)) {
                    $storedetails = '<h7 class="text-dark">' . e(ucfirst($details['store']['name']))  . '</p></h7>';

                    if (!empty($details['customer'])) {
                        $customerdetails = '<h6 class="text-dark">' . e(ucfirst($customer_detail->name)) . '</h6> <p class="m-0 h6 font-weight-normal">' . e($customer_detail->phone) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['address']) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['city_name']) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['country_name']) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['postcode'] ?? '') . '</p>';

                        $shippdetails = '<h6 class="text-dark"><b>' . e(ucfirst($customer_detail->name)) . '</h6> </b>' . '<p class="m-0 h6 font-weight-normal">' . e($customer_detail->phone) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['address']) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['city_name']) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['country_name']) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['postcode']) . '</p>';
                    } else {
                        $customerdetails = '<h2 class="h6"><b>' . e(ucfirst($customer_detail->name)) . '</b><h2>';
                        $shippdetails = '-';
                    }
                } else {
                    $customerdetails = '<h2 class="h6"><b>' . __('Walk-in Customer') . '</b><h2>';
                    $storedetails = '<h7 class="text-dark">' . e(ucfirst($details['store']['name']))  . '</p></h7>';
                    $shippdetails = '-';
                }

                $store['city'] = !empty($store->city) ? ", " . e($store->city) . "," : '';
                $store['country'] = !empty($store->country) ? ", " . e($store->country) . "," : '';

                $userdetails = '<h6 class="text-dark"><b>' . e(ucfirst($details['user']['name'])) . ' </b><p class="m-0 font-weight-normal">' . e($store->address) . $store['city'] . '</p>' . '<p class="m-0 font-weight-normal">' . e($store->state) . $store['country']  . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($store->zipcode) . '</p>';
                $details['customer']['details'] = $customerdetails;
                $details['store']['details'] = $storedetails;
                $details['customer']['shippdetails'] = $shippdetails;

                $details['user']['details'] = $userdetails;
                $mainsubtotal = 0;
                $tax_option = TaxOption::where('store_id', getCurrentStore())
                    ->pluck('value', 'name')->toArray();

                $sales        = [];
                foreach ($sess as $key => $value) {
                    $product = Product::find($value['product_id']);
                    $subtotal = $value['orignal_price'] * $value['quantity'];

                    /*
                     * `GAP-1398`, THE TILL SCREEN'S OWN DERIVATION -- the amount the cashier reads
                     * off the Tax column and tells the customer.
                     *
                     * It derived `$subtotal x rate / 100` where `$subtotal` is
                     * `orignal_price x quantity`, i.e. the GROSS that already contains the band:
                     * 22.00 on 2 x 100.00 at 10% where 20.00 is contained. So the screen disagreed
                     * with the order the very next request writes.
                     *
                     * THE FIGURE NOW COMES FROM THE SESSION LINE, which is where
                     * `ProductController::addToCart()` records the contained share and where
                     * `store()` sums it. One definition, and the screen cannot drift from the sale.
                     * The per-method breakdown is the same shape; `counterLineComponents()` splits
                     * the contained total across the methods proportionally.
                     *
                     * `$subtotal + $tax_price` BELOW WAS A DEAD LOCAL and is gone: the row prints
                     * `$value['total_orignal_price']` and `$mainsubtotal` accumulates that same key,
                     * so the addition reached no figure. Removed because it is the defect's shape
                     * and a reader would have trusted it.
                     */
                    $tillComponents = \App\Support\Commerce\SingleTaxApplication::counterLineComponents([
                        'pre_discount' => (float) $subtotal,
                        'discount' => 0.0,
                        'product_id' => $value['product_id'] ?? ($product->id ?? 0),
                        'variant_id' => $value['variant_id'] ?? 0,
                        'qty' => (int) $value['quantity'],
                        'tax_id' => $product->tax_id ?? null,
                    ], $store->slug, getCurrentStore());

                    $tax_price = (float) ($value['tax'] ?? $tillComponents['tax']);
                    $product_tax = '';

                    foreach ($tillComponents['methods'] as $key1 => $method) {
                        $cart_array['tax_info'][$key1]["tax_name"] = $method['name'];
                        $cart_array['tax_info'][$key1]["tax_type"] = $method['rate'];
                        $cart_array['tax_info'][$key1]["tax_amount"] = $method['amount'];
                        $product_tax .= "<span class='badge bg-primary'>" . e($method['name']) . ' (' . e($method['rate']) . '%)' . "</span><br>";
                        $cart_array['tax_info'][$key1]["id"] = $method['id'];
                        $cart_array['tax_info'][$key1]["tax_price"] = SetNumber($method['amount']);
                    }

                    $sales['data'][$key]['name']       = $value['name'];
                    $sales['data'][$key]['quantity']   = $value['quantity'];
                    $sales['data'][$key]['orignal_price'] = currency_format_with_sym($value['orignal_price'], $store->id) ?? SetNumberFormat($value['orignal_price']);
                    //$sales['data'][$key]['tax']        = $tax_price;

                    $sales['data'][$key]['tax']        = $product_tax;
                    $sales['data'][$key]['tax_amount'] = currency_format_with_sym($tax_price, $store->id) ?? SetNumberFormat($tax_price);
                    $sales['data'][$key]['total_orignal_price']   = currency_format_with_sym($value['total_orignal_price'], $store->id) ?? SetNumberFormat($value['total_orignal_price']);
                    $mainsubtotal                      += $value['total_orignal_price'];
                }
                // test
                if ($request->discount <= $mainsubtotal) {
                    $discount = !empty($request->discount) ? $request->discount : 0;
                } else {
                    $discount = $mainsubtotal;
                }
                $sales['discount'] = currency_format_with_sym($discount, $store->id) ?? SetNumberFormat($discount);
                $total = $mainsubtotal - $discount;
                $sales['sub_total'] = currency_format_with_sym($mainsubtotal, $store->id) ?? SetNumberFormat($mainsubtotal);
                $sales['total'] = currency_format_with_sym($total, $store->id) ?? SetNumberFormat($total);

                $html = view('pos.create', compact('sales', 'details'))->render();
                return response()->json(
                    [
                        'status' => 'success',
                        'code' => 200,
                        'success' => __('Pos create form.'),
                        'html' => $html,
                    ]
                );
            } else {
                return response()->json(
                    [
                        'status' => 'error',
                        'code' => 400,
                        'success' => __('Add some products to cart!'),
                        'html' => null,
                    ]
                );
                // return response()->json(
                //     [
                //         'error' => __('Add some products to cart!'),
                //     ],
                //     '404'
                // );
            }
        } else {
            return response()->json(
                [
                    'status' => 'error',
                    'code' => 400,
                    'success' => __('Permission denied.'),
                    'html' => null,
                ]
            );
           // return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    public function store(Request $request)
    {
        if (auth()->user() && auth()->user()->isAbleTo('Create Pos')) {
            $discount = $request->discount;
            $user_id = auth()->user()->creatorId();

            $currency_symbol = Utility::GetValueByName('defult_currancy_symbol', getCurrentStore()) ?? '$';
            $price = floatval(str_replace(',', '.', str_replace($currency_symbol, '', $request->price)));
            [$customer, $cust_details] = $this->tillCustomerAndAddress($request->vc_name);
            $store = getStoreById(getCurrentStore());
            $sales = session()->get('pos_' . getCurrentStore());
            $loopPrice = 0;
            $loopQty = 0;
            $tax_amount = 0;
            if (isset($sales) && !empty($sales) && count($sales) > 0) {
                /*
                 * F269, PART ONE: THE CLAIM, TAKEN BEFORE ANY STOCK MOVES.
                 *
                 * Everything below this point spends something -- stock, an order row, a webhook
                 * delivery -- so the claim has to be in hand before the first of them, not after
                 * the last. `Cache::add()` is a single atomic put-if-absent (an INSERT against a
                 * unique key on the production `database` store), so of two requests arriving
                 * together exactly one can take it. That is the property the session cannot give
                 * us: sessions are read-modify-write with no lock, last writer wins.
                 *
                 * THE STORE IS RESOLVED FIRST AND REFUSED IF IT IS EMPTY. `$store->id` is
                 * dereferenced unconditionally further down, so a principal with no
                 * `current_store` got a 500 off a null; and a fingerprint keyed on an empty store
                 * would put every such principal on one shared claim. A stated refusal is both
                 * safer and more honest than either.
                 */
                $storeId = (int) getCurrentStore();

                if (empty($storeId) || empty($store)) {
                    return response()->json(
                        [
                            'code' => 404,
                            'status' => 'error',
                            'error' => __('No store is selected.'),
                            'success' => __('No store is selected.'),
                        ],
                        404
                    );
                }

                /* READ, NOT CONSUMED. The existing read-and-forget stays where it is, further
                   down (:429-430), because `printView()` races it for the same key and that
                   behaviour is not this change's to alter. */
                $pressId = session()->get('new_pos_id_' . $storeId);

                $saleClaim = $this->posSaleFingerprint(
                    $sales,
                    $storeId,
                    (int) optional(auth()->user())->id,
                    $price,
                    $discount,
                    $pressId
                );

                if (! Cache::add($saleClaim, self::POS_SALE_WRITING, now()->addSeconds(self::POS_SALE_CLAIM_SECONDS))) {
                    $held = Cache::get($saleClaim);

                    /*
                     * THE SALE ALREADY HAPPENED. The honest answer to a replay is the answer the
                     * first request got -- the same success, carrying the SAME order id -- not a
                     * second sale and not an error. The cashier sees their receipt, the ledger
                     * holds one order. The basket is consumed on this path too, because this
                     * request has its own session copy and that copy is what gets written back.
                     */
                    if (is_array($held) && ! empty($held['order_id'])) {
                        /*
                         * THE RECEIPT COPY IS WRITTEN HERE TOO, which the first version of this
                         * branch did not do — found by independent review.
                         *
                         * Sessions are last-writer-wins, the premise this whole design rests on.
                         * The loser of a real race returns fast but still SAVES its own session
                         * copy, and if that save lands after the winner's it removed `pos_` while
                         * carrying no `pos_receipt_` — wiping the winner's. `printView()` would
                         * then print "Cart is empty!" for a sale that completed. Writing the same
                         * copy on both answers makes the two idempotent in the session as well as
                         * in the ledger.
                         */
                        session()->put('pos_receipt_' . $storeId, [
                            'at' => time(),
                            'order_id' => $held['order_id'],
                            'sales' => $sales,
                        ]);
                        session()->forget('pos_' . $storeId);

                        return response()->json(
                            [
                                'status' => 'success',
                                'code' => 200,
                                'success' => __('Payment completed successfully!'),
                                'order_id' => \Crypt::encrypt($held['order_id']),
                            ]
                        );
                    }

                    /*
                     * THE FIRST REQUEST IS STILL IN FLIGHT, so there is no order id to hand back
                     * yet and nothing truthful to call a success. HTTP 409 is deliberate: the POS
                     * screen's own `error:` callback already shows `data.error` as a toast
                     * (the `error:` callback of `pos/index.blade.php`'s `.payment-done-btn` click
                     * handler, which calls `show_toastr(..., 'error')`), so the refusal is VISIBLE to the cashier
                     * without a line of new front-end code. A 200 would have been swallowed
                     * silently by the `data.code == 200` branch and read as a completed sale.
                     */
                    \Log::warning('POS sale refused as a duplicate submission', [
                        'store_id' => $storeId,
                        'user_id' => optional(auth()->user())->id,
                    ]);

                    return response()->json(
                        [
                            'code' => 409,
                            'status' => 'error',
                            'error' => __('This sale is already being processed. Please wait for the receipt.'),
                            'success' => __('This sale is already being processed. Please wait for the receipt.'),
                        ],
                        409
                    );
                }

                /*
                 * F269, PART ONE-AND-A-HALF: THE CLAIM IS RELEASED WHEN NOTHING WAS RECORDED —
                 * and the first version of this change did not release it anywhere, while the
                 * docblock above claimed it did. Found by independent review.
                 *
                 * `Cache::get() === WRITING` is the test, not a flag: once the order exists the
                 * claim carries `['order_id' => ...]`, so this cannot release a claim that is
                 * standing for a real sale. A death before that point leaves nothing in `orders`
                 * and must not leave the till refusing the same basket for two minutes.
                 *
                 * WHAT RELEASING COSTS, STATED: the stock loop runs before the order insert, so a
                 * death between them leaves stock already decremented, and the retry this release
                 * permits decrements it again. That is the PRE-CHANGE behaviour for this path, and
                 * the alternative is a till that cannot ring up the basket at all — so the
                 * release stands and the critical below is the operational signal, in the same
                 * shape `ProductStockService` uses when it drives stock negative.
                 */
                try {

                foreach ($sales as $key => $value) {
                    $product_id = $value['id'];
                    $original_quantity = ($value == null) ? 0 : (int)$value['originalquantity'];

                    /*
                     * P1-INV-03. TWO DEFECTS IN THE TWO LINES THIS REPLACES, and they were
                     * independent of one another:
                     *
                     *     $product_quantity = $original_quantity - $value['quantity'];
                     *     Product::where('id', $product_id)->update(['product_stock' => $product_quantity]);
                     *
                     * (1) NO STORE PREDICATE. `Product` is NOT in config/tenancy.php's
                     *     `scoped_models`, so `StoreScope` adds nothing and `where('id', ...)`
                     *     reaches EVERY tenant's catalogue. MEASURED: a POS session holding store
                     *     B's product moved B's `product_stock` 50 -> 49 from store A's till.
                     *
                     * (2) AN ABSOLUTE WRITE, NOT A DECREMENT. `originalquantity` is captured into
                     *     the session when the line is added to the cart and never re-read, so the
                     *     write OVERWROTE current stock with a figure derived from a snapshot.
                     *     MEASURED: stock 50 at add-time, other sales take it to 30, the till sells
                     *     1 -- the correct answer is 29 and the absolute write stored 49, INVENTING
                     *     twenty units that had already been sold. No error, no warning. Two tills
                     *     selling the same product clobber each other the same way.
                     *
                     * THE PRODUCT IS RESOLVED STORE-SCOPED and a line that does not resolve is
                     * SKIPPED rather than written: a till may only move its own store's stock, and
                     * a foreign line in a session is an anomaly to report, not an instruction.
                     *
                     * THE DECREMENT GOES THROUGH App\Services\ProductStockService, which already
                     * exists and whose single conditional UPDATE is atomic in the database --
                     * `UPDATE products SET product_stock = product_stock - ? WHERE id = ?`. No
                     * second stock engine is introduced, which is the same reason the order path
                     * uses it.
                     *
                     * `allowOversell: true` is deliberate and is what a till means. The goods are
                     * physically leaving the shop as the sale is rung up; refusing the write would
                     * not put them back, it would only make the recorded stock disagree with the
                     * shelf. The service logs a critical when that drives stock below zero on a
                     * product that forbids overselling, which is the operational signal a merchant
                     * needs.
                     */
                    if ($value != null && !empty($value)) {
                        $posProduct = Product::where('id', $product_id)
                            ->where('store_id', getCurrentStore())
                            ->first();

                        if (empty($posProduct)) {
                            \Log::warning('POS sale skipped a line whose product is not this store\'s', [
                                'product_id' => $product_id,
                                'store_id' => getCurrentStore(),
                                'user_id' => optional(auth()->user())->id,
                            ]);
                        } else {
                            app(\App\Services\ProductStockService::class)->decrementProductStock(
                                $posProduct,
                                $value['quantity'],
                                true
                            );
                        }
                    }
                    $loopPrice += ($value['orignal_price'] * $value['quantity']);
                    $loopQty += $value['quantity'];
                    
                    if (!empty($value['tax'])) {
                        $tax_amount += $value['tax'];
                    }
                }
                $is_guest = 1;
                if (auth()->check()) {
                    $product_order_id  = $request->customer_id . date('YmdHis');
                    $is_guest = 0;
                }
                $new_pos_id = session()->get('new_pos_id_' . getCurrentStore());
                session()->forget('new_pos_id_' . getCurrentStore());

                $tax_option = TaxOption::where('store_id', getCurrentStore())
                    ->pluck('value', 'name')->toArray();

                $pos                  = new Order();
                $pos->order_source = Order::SOURCE_POS;
                $pos->product_order_id = $new_pos_id;
                $pos->order_date = date('Y-m-d H:i:s');
                $pos->customer_id            = isset($customer->id) ? $customer->id : '0';
                $pos->is_guest = $is_guest;
                $pos->product_id = $product_id;
                $pos->product_json = json_encode($sales);
                /*
                 * `GAP-1398` / owner ruling 2026-12-03 §1 Q1 and Q2 — THE TILL CHARGED THE BAND
                 * TWICE AND RECORDED MERCHANDISE FROM REQUEST INPUT.
                 *
                 * `+ $tax_amount` IS GONE. `$loopPrice` is `Σ orignal_price x quantity`, and
                 * `orignal_price` is `getProductActualPrice()` -- `Product::ProductPrice()` -- which
                 * has already embedded the merchant's band. `$tax_amount` is `Σ $value['tax']`, the
                 * applicable tax CONTAINED in that charge now that
                 * `ProductController::addToCart()` records the contained share rather than a second
                 * derivation. Adding it charged the band again. MEASURED 2026-12-03 on 2 x 100.00
                 * at 10%: stored `final_price` 242.00, `tax_price` 22.00, `product_price` 220.00 --
                 * a row that RECONCILED perfectly while the shopper was overcharged 22.00.
                 *
                 * `product_price` IS NOW THE RULED `net_base` FIGURE and comes from the one
                 * definition the other fourteen writers use. The branch it replaces was wrong in
                 * both arms: the exclusive arm wrote `$loopPrice`, the GROSS, which under Q2 must be
                 * the net merchandise before separately recorded tax; and the inclusive arm wrote
                 * `$price`, which is `floatval($request->price)` -- **a figure the client posted**.
                 * MEASURED on an inclusive store: `product_price` 0.00 beside a `final_price` of
                 * 200.00, because the test posted no `price`. A merchant's own ledger took its
                 * merchandise value from the browser.
                 *
                 * THE DISCOUNT IS `coupon_price`, UNCHANGED. **AND THIS PARAGRAPH USED TO CLAIM A
                 * CLAMP THAT IS NOT ON THIS PATH:** *"`PosController`'s own clamp above
                 * (`$request->discount <= $mainsubtotal`) still bounds it"*. That clamp is in
                 * `create()`, a DIFFERENT method; `store()` reads `$discount = $request->discount`
                 * with no clamp, so the only bound on the payable is the `max(0.0, ...)` on the very
                 * next line -- which is enough for `J18` (*"the payable amount cannot become
                 * negative"*) and is NOT the same statement as "the discount is bounded by the
                 * subtotal". An oversized posted discount therefore zeroes the payable rather than
                 * being refused. Recorded for the independent financial review rather than clamped
                 * here, because clamping it changes what the till accepts at the counter.
                 */
                $pos->final_price = max(0.0, round($loopPrice - (float) $discount, 2));

                $pos->coupon_price = (float)$discount;
                /*
                 * `GAP-1398`. WAS THE EMPTY STRING, AND THAT IS WHY THE TILL ROW COULD NOT
                 * RECONCILE AT ALL. Owner ruling §1 Q2 binds `final_price` to reconcile against the
                 * components; `OrderTotalReconciler` refuses `''` as
                 * `component_not_representable:delivery_price` and answers `matches: false` for
                 * every till sale ever written, correct or not -- so the one instrument that would
                 * have caught the double application here was blind to this writer by construction.
                 *
                 * `orders.delivery_price` is `float NULLABLE DEFAULT 0` (the 2024_01_23 migration),
                 * so MySQL has been coercing this to 0.0 on the way in and nothing in `app/`,
                 * `packages/` or `resources/` compares the column with `''` -- both grepped. A till
                 * sale has no carriage, and 0 is that fact rather than the absence of one.
                 */
                $pos->delivery_price = 0;
                $pos->tax_price = $tax_amount;
                /*
                 * `GAP-1425`. THE FIRST ARGUMENT IS THE PAYABLE, NOT THE PRE-DISCOUNT BASKET, AND
                 * PASSING `$loopPrice` HERE OVERSTATED A RECORDED MONEY COLUMN BY A WHOLE DISCOUNT.
                 * ====================================================================================
                 *
                 * `productPriceFor()`'s first parameter is `$totalOwedForBasket` and its body is
                 * `total - tax - delivery + coupon`. `$loopPrice` is the basket BEFORE the discount,
                 * so `+ $couponPrice` added the discount back to a figure it had never been taken
                 * off. MEASURED on the real row written by the real handler, 2 x 100.00 at 10%
                 * exclusive with a 50.00 discount: `product_price` **250.00** beside a 220.00 gross
                 * basket and a 170.00 payable. 250.00 is not a merchandise value.
                 *
                 * `orders.product_price` is read as merchandise by the merchant reports, by the
                 * reward accrual and by the Flutter client, so a discounted till sale also accrued
                 * points on an inflated base. All FOURTEEN other writers pass the payable; this one
                 * was the exception, and the row could not reconcile either -- 250 + 20 + 0 - 50 =
                 * 220 against a `final_price` of 170, i.e. a violation of owner ruling §1 Q2 on
                 * every discounted sale. `$pos->final_price` is already floored and already written
                 * one statement above, so it is the figure the ruling's own definition names.
                 *
                 * FUTURE SALES ONLY. No row is backfilled and no migration is run; the correction
                 * changes what the till records from here on. Found by the independent review of
                 * `P01-C1`'s reconciler seam, which is what made the disagreement observable -- the
                 * case that should have caught it asserted only that the merchandise was not
                 * negative, which `productPriceFor()`'s own floor guarantees. Pinned now by
                 * `PosTillSingleTaxApplicationTest::
                 * test_a_till_discount_is_taken_once_and_cannot_make_the_sale_negative`, in the
                 * value AND through the reconciler.
                 */
                $pos->product_price = \App\Support\Commerce\OrderPriceComponents::productPriceFor(
                    $pos->final_price,
                    $pos->tax_price,
                    0,
                    $pos->coupon_price
                );
                /*
                 * `P01-C1` limb 1 -- THE TILL NOW DERIVES ITS TOTAL THROUGH THE ONE SEAM, AND THE
                 * FIRST THING IT REPORTS IS A LIVE DISAGREEMENT ON EVERY DISCOUNTED SALE.
                 * =====================================================================================
                 *
                 * The block above already said this writer needed it: *"`OrderTotalReconciler` refuses
                 * `''` as `component_not_representable:delivery_price` and answers `matches: false` for
                 * every till sale ever written, correct or not -- so the one instrument that would have
                 * caught the double application here was blind to this writer by construction."* The
                 * `delivery_price = 0` fix made the instrument usable; this is the call that uses it.
                 *
                 * WARN-ONLY. `assertConsistent()` would REFUSE a till sale, i.e. stop a cashier taking
                 * money at the counter; the cutover is `P1-ORD-02` criterion 1 and is the owner's.
                 *
                 * MEASURED 2026-12-16, AND REPORTED RATHER THAN FIXED HERE. On an UNDISCOUNTED sale the
                 * row reconciles exactly (2 x 100.00 at 10%: product 200.00 + tax 20.00 + carriage 0.00
                 * - coupon 0.00 = 220.00 = `final_price`). On a DISCOUNTED one it does not, by exactly
                 * the discount: `productPriceFor()`'s first argument is documented as *"THE TOTAL OWED
                 * FOR THE WHOLE BASKET"* and every one of the other thirteen writers passes
                 * `$order->final_price` (or, on the reward-redemption and partial-payment arms, the
                 * pre-reduction subtotal). This one passes `$loopPrice`, the GROSS basket BEFORE the
                 * discount, so the identity recovers `$loopPrice` while `final_price` is
                 * `$loopPrice - $discount`. On 2 x 100.00 at 10% with a 50.00 discount: `product_price`
                 * 250.00 -- ABOVE the 220.00 gross basket, which is not a merchandise value -- beside a
                 * `final_price` of 170.00, a 50.00 mismatch.
                 *
                 * CHANGING THAT ARGUMENT IS NOT THIS LIMB'S TO TAKE: `orders.product_price` is read as
                 * merchandise by the merchant's reports, the reward accrual and the Flutter client, so
                 * moving it is a material change to a recorded money column. It is recorded here, where
                 * the next reader of this writer will see it, and in the lane report. The call below
                 * makes the disagreement OBSERVABLE, which is this criterion's whole point, and is
                 * inert otherwise.
                 *
                 * `__METHOD__` resolves here (this write is not inside a closure, unlike the four
                 * sibling sites) and matches what the three pre-existing covered writers log.
                 */
                (new \App\Services\OrderTotalReconciler())->warnIfInconsistent(
                    [
                        'product_price' => $pos->product_price,
                        'tax_price' => $pos->tax_price,
                        'delivery_price' => $pos->delivery_price,
                        'coupon_price' => $pos->coupon_price,
                    ],
                    $pos->final_price,
                    __METHOD__
                );
                /*
                 * F146. THE LITERAL, NOT `__('POS')`.
                 *
                 * `App\Models\Order` compares `payment_type` against the literal 'POS' in three
                 * places -- the product-line reshape, the tax/coupon block and the customer
                 * block -- and all three shape the array `Order::order_detail()` returns, which
                 * IS the order-detail API response the Flutter admin app and Lynomia read. Going
                 * through the translator made the stored discriminator depend on the UI language
                 * of the session that rang up the sale, so a one-word edit to `ar.json` would
                 * have changed an API contract and the buyer name shown for every Arabic-created
                 * till order, with no code or data change anywhere.
                 *
                 * IT WAS LIVE, NOT LATENT, AND MY FIRST NOTE HERE SAID OTHERWISE. That note
                 * read "both shipped locales map POS to POS", having checked `ar.json` and
                 * `en.json` and stopped. Independent review checked the rest: **six other
                 * shipped locales translate it** -- `es` "Punto de venta", `fr` "Le point de
                 * vente", `pl` "Pozycja POS", `ru` "ПОЗ", `zh` "没有", `ja` "POS ポイント" --
                 * every one of them offered by `Utility`'s language list, and the locale is
                 * settable through `change-languages/{lang}`, a PUBLIC GET route that writes
                 * `users.language` straight from a route parameter. So a merchant working in
                 * Spanish has been storing `payment_type = 'Punto de venta'` on every till sale,
                 * which misses all three branches and renders '-' in the list's Payment Type
                 * cell. Recorded as F146 with its own ledger row; a merchant working in Arabic or
                 * English was never affected, which is why nobody saw it.
                 *
                 * THE WRITE-SITE CHANGE IS STILL EXACTLY THIS ONE LINE, and it is corrective
                 * rather than merely defensive. Under `ar`/`en` the row written is byte-identical,
                 * so nothing a current test or an Arabic merchant sees changes. EXISTING rows are
                 * untouched -- there is no UPDATE and no backfill here, so any mis-localised rows
                 * already written stay as they are. Whether to repair those is a live-data
                 * question for the owner, not a code one, and it is recorded as such.
                 * `PosPaymentTypeLocaleTest::test_the_landmine_is_real` arms the mechanism and
                 * measures the response difference it produced.
                 */
                $pos->payment_type = 'POS';
                $pos->payment_status = 'Paid';
                $pos->store_id = $store->id;
                $pos->save();

                /*
                 * F269, PART TWO: THE CLAIM NOW CARRIES THE ANSWER, written the instant "an order
                 * exists" becomes true and BEFORE the webhook.
                 *
                 * `Utility::WebhookCall()` is an outbound HTTP request to a merchant-configured
                 * URL. It can hang, and it can throw. If it does, this request dies after the
                 * order was written -- and the retry that follows must be told the order exists,
                 * not allowed to sell the basket again. Recording the order id here rather than
                 * at the end of the handler is what makes that retry idempotent instead of
                 * duplicating.
                 *
                 * WHAT THAT LEAVES, stated rather than implied: a death between here and the
                 * `PurchasedProducts` loop below leaves an order whose purchased-product rows
                 * were not written. That partial write is pre-existing -- there is no transaction
                 * around this handler and introducing one would change when the webhook fires --
                 * and the alternative is worse: a retry that sells the basket a second time.
                 * Recorded with F269 rather than silently preferred.
                 */
                Cache::put(
                    $saleClaim,
                    ['order_id' => $pos->id],
                    now()->addSeconds(self::POS_SALE_CLAIM_SECONDS)
                );

                //webhook
                $module = 'New Order';
                $webhook =  Utility::webhook($module, $store->id);
                if ($webhook) {
                    $parameter = json_encode($sales);
                    //
                    // 1 parameter is  URL , 2 parameter is data , 3 parameter is method
                    $status = Utility::WebhookCall($webhook['url'], $parameter, $webhook['method']);
                    if ($status != true) {
                        $msg  = 'Webhook call failed.';
                    }
                }
                foreach ($sales as $product_id) {
                    $purchased_products = new PurchasedProducts();
                    $purchased_products->product_id = $product_id['id'];
                    /*
                     * THE CUSTOMER, NOT THEIR ADDRESS. This read `$cust_details->id` -- the
                     * `delivery_addresses` row -- into a column named `customer_id`, so a till sale
                     * recorded an ADDRESS id as its customer. The sibling line that writes
                     * `$pos->customer_id` ten lines above already uses `$customer`, which is the
                     * `Customer`; these two disagreed about the same sale. Measured by
                     * `PosCustomerAddressTenancyTest`, and the mismatch only became visible once
                     * the address lookup started finding a row at all: before
                     * `tillCustomerAndAddress()` matched on `customer_id`, `$cust_details` was
                     * almost always null and this wrote the empty string.
                     *
                     * Nothing reads this table -- the only other mention of `PurchasedProducts` in
                     * `app/` or `packages/workdo/` is an unused import in `CashfreeController` --
                     * so no surface changes behaviour; the stored value simply stops being wrong.
                     */
                    $purchased_products->customer_id = isset($customer->id) ? $customer->id : '';
                    $purchased_products->order_id = $pos->id;
                    $purchased_products->store_id = $store->id;

                    $purchased_products->save();
                }


                /*
                 * F269, PART THREE: THE BASKET IS CONSUMED -- AND THE RECEIPT STILL HAS ITS DATA.
                 *
                 * The line this replaces was commented out, which is the whole sequential half of
                 * the defect: the basket survived a completed sale, the JS reloaded `#carthtml`
                 * and redrew it fully populated, and the next press of Cash Payment sold it
                 * again.
                 *
                 * BUT A BARE `forget` HERE WOULD HAVE BROKEN THE RECEIPT, which the directive
                 * names as a contract to preserve. `printView()` builds the printed invoice from
                 * this same session key, and the POS screen fires BOTH requests from one click
                 * (the `.payment-done-btn` click handler in `pos/index.blade.php` posts the
                 * sale, that view's `[data-pos-ajax-popup]` click handler gets the receipt), so they
                 * race. Clear the key and whichever request loses the race renders
                 * "Cart is empty!" instead of an invoice.
                 *
                 * So the basket moves rather than vanishing: into a single-use, timestamped
                 * receipt copy that `printView()` falls back to when the live key is already
                 * gone. The timestamp is what keeps it from resurfacing -- a copy older than the
                 * claim window is ignored, so it can serve the sale it belongs to and nothing
                 * else.
                 */
                session()->put('pos_receipt_' . $storeId, [
                    'at' => time(),
                    'order_id' => $pos->id,
                    'sales' => $sales,
                ]);
                session()->forget('pos_' . $storeId);

                $msg = response()->json(
                    [
                        'status' => 'success',
                        'code' => 200,
                        'success' => __('Payment completed successfully!'),
                        'order_id' => \Crypt::encrypt($pos->id),
                    ]
                );

                } catch (\Throwable $e) {
                    if (Cache::get($saleClaim) === self::POS_SALE_WRITING) {
                        Cache::forget($saleClaim);

                        \Log::critical('POS sale failed after stock may have moved; the claim was released so the till can retry', [
                            'store_id' => $storeId,
                            'user_id' => optional(auth()->user())->id,
                            'error' => $e->getMessage(),
                        ]);
                    }

                    throw $e;
                }

                return $msg;
            } else {
                return response()->json(
                    [
                        'code' => 404,
                        'success' => __('Items not found!'),
                    ]
                );
            }
        } else {
            return response()->json(
                [
                    'code' => 404,
                    'success' => __('Permission denied.'),
                ]
            );
            // return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    public function printView(Request $request)
    {
        /*
         * `GAP-397`. THE RECEIPT DOOR'S PERMISSION CHECK, AND IT IS THE FIRST STATEMENT OF THE
         * METHOD BECAUSE EVERYTHING BELOW EITHER READS OR FORGETS SESSION STATE.
         *
         * WHAT WAS MEASURED. `PosController` carried exactly three permission checks -- `index()`
         * on `Manage Pos`, `create()` and `store()` on `Create Pos` -- and this method, which
         * composes the customer's name, phone, street address, city, country and postcode into a
         * printable receipt, carried none. On one fixture, two principals, two doors:
         * `pos/create` answered "Permission denied." to the store's own owner holding no role and
         * to a staff member holding no role; `printview/pos` answered HTTP 200 with the address
         * rendered to both. Same resource, two doors, opposite answers.
         *
         * BOUNDED TO AUTHENTICATED PANEL USERS, measured rather than assumed: the route sits in
         * `routes/web.php`'s `Route::middleware(['web'])` group with no `auth` of its own, which
         * reads as open, and an anonymous GET answers 302 to `/login` -- something in the `web`
         * stack authenticates it. So this was a permission-parity gap on a PII surface, not an
         * anonymous exposure, which is why it is one `if` and not a middleware.
         *
         * WHY `Create Pos` AND NOT `Manage Pos`. Every legitimate caller of this route already
         * holds `Create Pos`, by two independent constructions: the only first-party link to
         * `printview/pos` is the `.payment-done-btn` in `resources/views/pos/create.blade.php`, a
         * view `create()` renders ONLY to a `Create Pos` holder; and the button that opens that
         * view is itself inside `@permission('Create Pos')` in `pos/index.blade.php`. So nobody who
         * can print a receipt today stops being able to. `Manage Pos` would have admitted a
         * principal who cannot reach the button and whom `create()` refuses the very same address,
         * which is this finding's own shape one permission narrower.
         *
         * THE OPERATOR LIMB IS FIRST AND THAT ORDER IS THE CONTROL. `CLAUDE.md`: there is no
         * super-admin bypass in this codebase -- operator status is a string comparison on
         * `users.type` and `isAbleTo()` ALONE REFUSES the platform operator -- so a permission-first
         * gate here would be a lockout rather than a tightening; `FinancePermission` (middleware)
         * records that happening once already, for six unseeded finance names.
         *
         * A NAMED ASYMMETRY WITH THE SIBLINGS, deliberately left: `index()`, `create()` and
         * `store()` have no operator limb, so a platform operator holding no permission is refused
         * by all three -- `PosCustomerAddressTenancyTest` has to grant them `Create Pos` to drive
         * `create()` at all. That is a pre-existing latent lockout of the same family and is NOT
         * repaired here, because `store()` is a sale door and widening one is not what this row
         * authorises. It is recorded on `GAP-397` instead.
         *
         * DEFAULT-DENY ON THE PRINCIPAL'S CLASS, which the siblings do not do. `GAP-307` measured a
         * handler admitting a principal that is not an `App\Models\User` once its middleware was
         * out of the path, and `auth()->user()->isAbleTo(...)` -- the siblings' shape -- is a fatal
         * error rather than a refusal for such a principal. Asking `instanceof` first makes the
         * answer a refusal. Not reachable from the API path today (`CustomAuth` sends a `Customer`
         * to the `customers` guard, never to `web`), which is why the siblings are left alone.
         *
         * THE REFUSAL'S SHAPE. `code`/`message` match the siblings' refusal so a reader sees one
         * shape; `success => false` matches THIS handler's own contract, whose success answer is
         * `success => true`; and `html` carries the reason because the caller is
         * `pos/index.blade.php`'s `[data-pos-ajax-popup]` handler, which puts `data.html` into the
         * modal body -- a bare refusal would open an empty modal. HTTP 200 for the same reason: the
         * popup's `error` branch renders nothing at all, so a 403 would be a silent dead click.
         * NOTE for anyone keying a test on this: `message` is NOT a discriminator by itself -- the
         * success path answers `message => __('Cart is empty!')` too (a pre-existing copy-paste in
         * the vendored handler, left alone because a client may read it) -- so a refusal is
         * `message === __('Permission denied.')`, and an admission is `success === true`.
         */
        $user = auth()->user();
        $isOperator = $user instanceof \App\Models\User
            && strtolower(trim((string) $user->type)) === 'super admin';

        if (! $user instanceof \App\Models\User
            || (! $isOperator && ! $user->isAbleTo('Create Pos'))) {
            return response()->json([
                'code' => 404,
                'success' => false,
                'html' => '<p class="mb-0">' . e(__('Permission denied.')) . '</p>',
                'message' => __('Permission denied.'),
            ], 200);
        }

        $sess = session()->get('pos_' . getCurrentStore());

        /*
         * F269. THE RECEIPT'S FALLBACK, and it exists because the POS screen fires two requests
         * from one click: the `.payment-done-btn` click handler in `pos/index.blade.php`
         * posts the sale, that view's `[data-pos-ajax-popup]` click handler gets this invoice, and
         * nothing orders them. `store()` now consumes the basket, so whichever of the two lands
         * second finds the live key gone -- and without this the invoice would read
         * "Cart is empty!" for a sale that completed perfectly.
         *
         * TIME-BOUNDED, AND SINGLE-USE ONLY BEST-EFFORT — the first version of this comment
         * overstated it, and independent review said so. The copy is forgotten at the end of this
         * handler, but `store()` is the slower of the two racing requests, so it typically saves
         * the session AFTER this forget and the copy survives for up to one claim window. What
         * that buys is bounded and benign: a second GET of `printview/pos` within the window
         * reprints THE PRINCIPAL'S OWN invoice for THEIR OWN store, from their own session. The
         * timestamp is what keeps it from reaching any later sale, and when the copy is absent or
         * stale the handler behaves exactly as it did before: cart is empty.
         */
        if (empty($sess)) {
            $receipt = session()->get('pos_receipt_' . getCurrentStore());

            if (is_array($receipt)
                && ! empty($receipt['sales'])
                && isset($receipt['at'])
                && (time() - (int) $receipt['at']) <= self::POS_SALE_CLAIM_SECONDS
            ) {
                $sess = $receipt['sales'];
            }
        }

        $new_pos_id = session()->get('new_pos_id_' . getCurrentStore());
        session()->forget('new_pos_id_' . getCurrentStore());
        $user = auth()->user();
        $store = getStoreById(getCurrentStore());
        $settings = getAdminAllSetting();

        [$customer_detail, $customer] = $this->tillCustomerAndAddress($request->vc_name);

        $details = [
            'pos_id' => $new_pos_id,
            'customer' => $customer != null ? $customer->toArray() : [],
            'store' => $store != null ? $store->toArray() : [],
            'user' => $user != null ? $user->toArray() : [],
            'date' => date('Y-m-d'),
            'pay' => 'show',
        ];
        if (!empty($details['customer']) || !empty($customer_detail)) {
            $storedetails = '<h7 class="text-dark">' . e(ucfirst($details['store']['name']))  . '</p></h7>';

            if (!empty($details['customer'])) {
                $customerdetails = '<h6 class="text-dark">' . e(ucfirst($customer_detail->name)) . '</h6> <p class="m-0 h6 font-weight-normal">' . e($customer_detail->phone) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['address']) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['city_name']) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['country_name']) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['postcode'] ?? '') . '</p>';

                $shippdetails = '<h6 class="text-dark"><b>' . e(ucfirst($customer_detail->name)) . '</h6> </b>' . '<p class="m-0 h6 font-weight-normal">' . e($customer_detail->phone) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['address']) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['city_name']) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['country_name']) . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($details['customer']['postcode']) . '</p>';
            } else {
                $customerdetails = '<h2 class="h6"><b>' . e(ucfirst($customer_detail->name)) . '</b><h2>';
                $shippdetails = '-';
            }
        } else {
            $customerdetails = '<h2 class="h6"><b>' . __('Walk-in Customer') . '</b><h2>';
            $storedetails = '<h7 class="text-dark">' . e(ucfirst($details['store']['name']))  . '</p></h7>';
            $shippdetails = '-';
        }


        $store['city'] = !empty($store->city) ? ", " . e($store->city) . "," : '';
        $store['country'] = !empty($store->country) ? ", " . e($store->country) . "," : '';

        $userdetails = '<h6 class="text-dark"><p class="m-0 font-weight-normal">' . e($store->address) . $store['city'] . '</p>' . '<p class="m-0 font-weight-normal">' . e($store->state) . $store['country']  . '</p>' . '<p class="m-0 h6 font-weight-normal">' . e($store->zipcode) . '</p>';

        $details['customer']['details'] = $customerdetails;
        $details['store']['details'] = $storedetails;

        $details['customer']['shippdetails'] = $shippdetails;

        $details['user']['details'] = $userdetails;
        $mainsubtotal = 0;
        $sales        = [];

        $tax_option = TaxOption::where('store_id', getCurrentStore())
            ->pluck('value', 'name')->toArray();
        if (!empty($sess)) {
            foreach ($sess as $key => $value) {
                $subtotal = $value['orignal_price'] * $value['quantity'];

                /*
                 * `GAP-1398`, THE PRINTED RECEIPT'S COPY. Same defect, same correction as the till
                 * screen's block above: it derived the band from the gross and printed 22.00 where
                 * 20.00 is contained, on the piece of paper the customer keeps.
                 *
                 * TWO DIFFERENCES FROM THAT BLOCK ARE PRESERVED RATHER THAN TIDIED: this one
                 * resolved `Tax::where('store_id', ...)->first()` -- the store's FIRST tax group
                 * rather than the product's own, which is a separate pre-existing defect (a store
                 * with two tax classes printed the wrong one's rates) -- and it required
                 * `!empty($value['tax'])`. Taking the tax class from the PRODUCT fixes the first as
                 * a consequence of using the one derivation; the second is kept as the session
                 * figure's own `?? 0`, so a line recorded with no tax still prints none.
                 *
                 * `$subtotal + $tax_price` below was a dead local here too and is gone.
                 */
                $tillComponents = \App\Support\Commerce\SingleTaxApplication::counterLineComponents([
                    'pre_discount' => (float) $subtotal,
                    'discount' => 0.0,
                    'product_id' => $value['product_id'] ?? 0,
                    'variant_id' => $value['variant_id'] ?? 0,
                    'qty' => (int) $value['quantity'],
                    'tax_id' => \App\Models\Product::find($value['product_id'] ?? 0)->tax_id ?? null,
                ], $store->slug, $store->id);

                $tax_price = (float) ($value['tax'] ?? 0);
                $product_tax = '';

                if (! empty($value['tax'])) {
                    foreach ($tillComponents['methods'] as $key1 => $method) {
                        $cart_array['tax_info'][$key1]["tax_name"] = $method['name'];
                        $cart_array['tax_info'][$key1]["tax_type"] = $method['rate'];
                        $cart_array['tax_info'][$key1]["tax_amount"] = $method['amount'];
                        $product_tax .= "<span class='badge bg-primary'>" . e($method['name']) . ' (' . e($method['rate']) . '%)' . "</span><br>";
                        $cart_array['tax_info'][$key1]["id"] = $method['id'];
                        $cart_array['tax_info'][$key1]["tax_price"] = SetNumber($method['amount']);
                    }
                }

                $sales['data'][$key]['name']       = $value['name'];
                $sales['data'][$key]['quantity']   = $value['quantity'];
                $sales['data'][$key]['orignal_price'] = currency_format_with_sym($value['orignal_price'], $store->id) ?? SetNumberFormat($value['orignal_price']);
                $sales['data'][$key]['tax']        = $product_tax;
                $sales['data'][$key]['tax_amount'] = currency_format_with_sym($tax_price, $store->id) ?? SetNumberFormat($tax_price);
                $sales['data'][$key]['total_orignal_price']   = currency_format_with_sym($value['total_orignal_price'], $store->id) ?? SetNumberFormat($value['total_orignal_price']);
                $mainsubtotal                      += $value['total_orignal_price'];
            }

            if ($request->discount <= $mainsubtotal) {
                $discount = !empty($request->discount) ? $request->discount : 0;
            } else {
                $discount = $mainsubtotal;
            }
            $sales['discount'] = currency_format_with_sym($discount, $store->id) ?? SetNumberFormat($discount);
            $total = $mainsubtotal - $discount;
            $sales['sub_total'] = currency_format_with_sym($mainsubtotal, $store->id) ?? SetNumberFormat($mainsubtotal);
            $sales['total'] = currency_format_with_sym($total, $store->id) ?? SetNumberFormat($total);
        } else {
            return response()->json(['html' => null, 'success' => false, 'message' => __('Cart is empty!')], '200'); 
           // return redirect()->back()->with('success', __('Cart is empty!'));
        }
        session()->forget('pos_' . getCurrentStore());
        session()->forget('pos_receipt_' . getCurrentStore());
        $html =  view('pos.printview', compact('details', 'sales', 'customer', 'customer_detail'))->render();
        return response()->json(['html' => $html, 'success' => true, 'message' => __('Cart is empty!')], '200'); 
    }

    public function cartDiscount(Request $request)
    {
        if ($request->discount) {
            $sess = session()->get('pos_' . getCurrentStore());
            $subtotal = !empty($sess) ? array_sum(array_column($sess, 'total_orignal_price')) : 0;
            $discount = $request->discount;
            $total = $subtotal - $discount;
            $total = currency_format_with_sym( $total, getCurrentStore()) ?? SetNumberFormat($total);
            $total_discount = currency_format_with_sym( $discount, getCurrentStore()) ?? SetNumberFormat($discount);

        }else{
            $sess = session()->get('pos_'.getCurrentStore());
            $subtotal = !empty($sess)?array_sum(array_column($sess, 'total_orignal_price')):0;
            $discount = 0;
            $total = $subtotal - $discount;
            $total = currency_format_with_sym( $total, getCurrentStore()) ?? SetNumberFormat($total);
            $total_discount = currency_format_with_sym( $discount, getCurrentStore()) ?? SetNumberFormat($discount);
        }

        return response()->json(['total' => $total, 'discount' => $total_discount], '200');
    }
}
