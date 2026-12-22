<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Services\NMIService;
use GuzzleHttp\Client;
use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\PlanCoupon;
use Session;
use App\Models\{Store,Utility,Coupon,User,Setting,Product,ProductVariant,Cart,Order,Customer,City,OrderBillingDetail,OrderCouponDetail,UserCoupon,TaxMethod,OrderTaxDetail,ActivityLog,OrderNote, PlanUserCoupon};
use App\Http\Controllers\Api\ApiController;
use App\Http\Controllers\CartController;
use App\Facades\ModuleFacade as Module;
use App\Events\AddAdditionalFields;
use App\Events\AddRewardClubPoint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Cache;
use App\Traits\ApiResponser;
use App\Support\Money\RewardPointDiscount;

class NMIPayController extends Controller
{
    protected $nmiService;
    use ApiResponser;

    /*
     * P01-COMMERCE-SEC-02. The same concern the seven storefront return handlers already use.
     * Nothing new is invented here: this handler was simply never wired to any of it. See
     * App\Http\Controllers\Concerns\GuardsGatewayReturn.
     */
    use \App\Http\Controllers\Concerns\GuardsGatewayReturn;
    use \App\Http\Controllers\Concerns\ResolvesPartialPaymentDeposit;
    /* P1-ORD-02: a pending balance is flipped to paid only for the customer who owes it. */
    use \App\Http\Controllers\Concerns\ResolvesPendingPartialPayment;

    /* Atomic stock decrement and give-back, shared with PaymentController's three writers. */
    use \App\Http\Controllers\Concerns\AppliesCartStockChanges;

    public function __construct(NMIService $nmiService)
    {
        $this->nmiService = $nmiService;
    }


    public function planPayWithNMIView(Request $request,$plan_id)
    {
        $couponCode = $request->input('coupon');
        $plan = Plan::find($plan_id);
        if(\Auth::user())
        {
            $currentTheme = '';
            $store = Store::find(getCurrentStore());
            $currantLang = \Cookie::get('LANGUAGE') ?? $store->default_language;
        }else{
            $currentTheme = '';
            $currantLang = \Cookie::get('LANGUAGE') ;
        }
        return view('payment.nmi-payment' ,compact('plan','couponCode','currentTheme','currantLang'));

    }

    public function planPayWithNMI(Request $request)
    {
        $payment_setting = getSuperAdminAllSetting();
        $planID = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);
        $plan = Plan::find($planID);
        $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
        $user = \Auth::user();
        if ($plan) {
            try {
                $price = $plan->price;

                if (!empty($request->coupon))
                {
                    $coupons = PlanCoupon::whereRaw('BINARY `code` = ?', [$request->coupon])->where('is_active', '1')->first();
                    if ($coupons) {
                        $coupon_code = $coupons->code;
                        $usedCoupun     = $coupons->used_coupon();
                        if ($coupons->limit <= $usedCoupun) {
                            return redirect()->back()->with('error', __('This coupon code has expired.'));
                        } else {
                            $discount_value = ($plan->price / 100) * $coupons->discount;
                            $price  = $price - $discount_value;
                            if ($price < -0.005) {
                                $price = $plan->price;
                            }
                            $coupon_id = $coupons->id;
                        }
                    }else {
                        return redirect()->back()->with('error', __('This coupon code is invalid or has expired.'));
                    }
                }
                $nmi_api_private_key = isset($payment_setting['nmi_api_private_key']) ? $payment_setting['nmi_api_private_key'] : '';

                $price = number_format((float)$price, 2, '.', '');

                list($year, $month) = explode('-', $request->nmi_expiration_date);
                $expiration_date = $month . substr($year, 2);

                $client = new Client();
                $response = $client->post('https://secure.networkmerchants.com/api/transact.php', [
                    'form_params' => [
                        'security_key' => $nmi_api_private_key,
                        'amount' => $price,
                        'ccnumber' => $request->nmi_card_number,
                        'ccexp' => $expiration_date,
                        'cvv' => $request->nmi_cvv_code,
                        'firstname' => $request->nmi_cardholder_name,
                        'lastname' => $request->nmi_cardholder_name,
                        'type' => 'sale',
                        'orderid' => $orderID,
                    ],
                ]);
                $responseBody = $response->getBody()->getContents();
                parse_str($responseBody, $parsedResponse);
                if ($parsedResponse['response'] == 1) {
                    if ($request->has('coupon') && $request->coupon != '') {
                        $coupons = PlanCoupon::whereRaw('BINARY `code` = ?', [$request->coupon])->where('is_active', '1')->first();

                        if (!empty($coupons)) {

                            // $discount_value = ($price / 100) * $coupons->discount;

                            $userCoupon            = new PlanUserCoupon();
                            $userCoupon->user_id  = $user->id;
                            $userCoupon->coupon_id = $coupons->id;
                            $userCoupon->order  = $orderID;
                            $userCoupon->save();

                            $usedCoupun = $coupons->used_coupon();
                            if ($coupons->limit <= $usedCoupun) {
                                $coupons->is_active = 0;
                                $coupons->save();
                            }
                            // $price = $price - $discount_value;
                        }
                    }
                    $order                 = new PlanOrder();
                    $order->order_id       = $orderID;
                    $order->name           = $user->name;
                    $order->card_number    = '';
                    $order->card_exp_month = '';
                    $order->card_exp_year  = '';
                    $order->plan_name      = $plan->name;
                    $order->plan_id        = $plan->id;
                    $order->price          = $price == null ? 0 : $price;
                    $order->price_currency = isset($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : '';
                    $order->txn_id         = $request->has('preference_id') ? $request->preference_id : '';
                    $order->payment_type   = 'NMI';
                    $order->payment_status = 'succeeded';
                    $order->receipt        = '';
                    $order->user_id        = $user->id;
                    $order->save();
                    $assignPlan = $user->assignPlan($plan->id, $request->payment_frequency);
                    if ($assignPlan['is_success']) {
                        return redirect()->route('plan.index')->with('success', __('Plan activated Successfully!'));
                    } else {
                        return redirect()->route('plan.index')->with('error', __($assignPlan['error']));
                    }
                } else {
                    // Payment failed
                    return redirect()->back()->with('error',__($parsedResponse['responsetext']));
                }
            } catch (\Exception $e) {
                return redirect()->route('plan.index')->with('error', __($e->getMessage()));
            }
        }
        else{
            return redirect()->back()->with('error',__('Something went wrong.'));
        }

    }

    /**
     * THE NINTH ORDER WRITER, AND THE SECOND CARD CHARGE. P01-COMMERCE-SEC-02.
     * =========================================================================================
     *
     * WHAT THIS HANDLER IS. `Route::any {storeSlug?}/get-payment-NMI` (routes/customer.php:355),
     * in the group whose only middleware is [web, ActiveTheme, themelanguage] -- no
     * authentication, no authorization, no throttle, and `any`, so it answers GET without a CSRF
     * token. It is not a gateway RETURN: the card number, expiry and CVV arrive in THIS request
     * and this method posts the `sale` to NMI itself. Like AuthorizeNet, what the caller could
     * choose here was not only what the ledger recorded but what the card was CHARGED.
     *
     * WHAT IT TRUSTED, BEFORE. Every item the P01-COMMERCE-SEC-01 package removed from the other
     * seven was still present here, plus one shape none of them had:
     *
     *   1. `Session::get('request_data')` with a caller fallback. See storedCheckoutState().
     *      The fallback was `json_encode($request->response_data)`, i.e. a STRING, so the
     *      `['slug']` read below it did not obey the caller so much as break -- the handler then
     *      ran with `$slug = ''`, `getStore('')` and a null store, and died on `$store->id`. That
     *      made it inert rather than safe, and it is removed rather than relied upon.
     *   2. THE BASKET AND EVERY TOTAL CAME BACK THROUGH THE BROWSER. Further down the method:
     *      `$response = json_decode($request->input('response_data'), true)` -- the hidden field
     *      the payment view prints at resources/views/front_end/payment/nmi-payment.blade.php:98
     *      -- supplied `product_list` (the product ids and the line quantities that drive every
     *      stock decrement), `total_final_price` and `total_sub_price` (the order's recorded
     *      money). That path needs no expired session and no missing cookie: it is the SUCCESS
     *      path, with a perfectly valid state sitting unread in the session. See
     *      GuardsGatewayReturn::storedCheckoutCartList().
     *   3. The amount charged to the card was `$requests_data['cartlist_final_price']` taken raw.
     *      It is now serverPayableAmount(), the same control AuthorizeNet got in 81db1700.
     *   4. No quantity guard anywhere, so a cart line of -5 ADDED stock and one of 2147483647
     *      took it as far negative as the column goes. Both are refused before the card is
     *      charged, not merely before the stock loop: refusing after a capture would leave a
     *      shopper paid-for and orderless.
     *   5. The state was never consumed, so the same return could be replayed -- each replay a
     *      FRESH CHARGE on the card plus another order. `Session::forget()` makes it single-use,
     *      which is what the other six do and the only replay control this platform has (there is
     *      still no idempotency key; see S32).
     *
     * WHAT IS STILL NOT CLAIMED. NMI itself is not reachable from this environment and no test
     * here sends a card number anywhere. The charge is routed through the injected
     * App\Services\NMIService so a test can substitute the gateway's ANSWER and drive the order
     * writer; that is a seam for the writer's guards, NOT evidence that any payment was verified.
     * What IS new is that the answer is recorded through PaymentVerificationService, so this
     * becomes the first of the nine whose Paid is backed by a recorded gateway verification
     * rather than asserted -- the status it produces today is identical.
     */
    public function getNMIProductStatus(Request $request)
    {
        $requests_data = $this->storedCheckoutState($request, 'nmi');

        if ($requests_data === null) {
            return $this->gatewayReturnRefusal();
        }

        $slug = !empty($requests_data['slug']) ? $requests_data['slug'] : '';
        $store = getStore($slug);

        if (empty($store)) {
            return $this->gatewayReturnRefusal();
        }

        $this->adoptStoredCheckoutState($request, $requests_data);
        /*
         * `GAP-214` / `GAP-203` RESIDUAL. THE DISCOUNT IS PRICED FROM THE STORED CUSTOMER AND THE POINTS
         * ARE TAKEN FROM THE ORDER'S. The reward block below reads
         * `Customer::find($requests_data['customer_id'])`, the customer who INITIATED; this handler writes
         * the order for `auth('customers')->id()` when somebody is signed in at the return, and the
         * vendored `AddRewardClubPointLis` debits the ORDER's customer. Measured: A (500 points) starts
         * the checkout, B completes the return, and B's whole balance pays for a 50.00 discount priced
         * from A -- whose points were never spent and could be redeemed again.
         *
         * Owner option (a), D6 stage 2: the redemption is withdrawn, the order is still written, and no
         * amount moves when the two customers are the same. The array must be taken BACK -- it is what
         * the reward block reads and what `event(new AddRewardClubPoint(...))` is built from.
         * See GuardsGatewayReturn::withdrawRedemptionFromASwitchedPrincipal().
         */
        $requests_data = $this->withdrawRedemptionFromASwitchedPrincipal($request, 'nmi', $requests_data);

        $storedCartList = $this->storedCheckoutCartList($requests_data);
        $storedProducts = $storedCartList['product_list'] ?? [];

        if (empty($storedProducts)) {
            return $this->gatewayReturnRefusal();
        }

        if ($this->basketHasUnusableQuantity($storedProducts)) {
            return $this->gatewayReturnQuantityRefusal($request, 'nmi');
        }

        /*
         * AND THE BASKET MUST BE THIS STORE'S, decided BEFORE the capture rather than inside
         * the stock loop. See GuardsGatewayReturn::basketHasForeignProduct() for why the
         * per-line check this replaced was in the wrong place on both counts: it could only
         * refuse after the card had been charged, and it covered one of the loop's two branches
         * -- the variant branch resolves its row through a predicate built from the caller's own
         * `variant_id` and `product_id`, and `ProductVariant` is scoped by nothing at all.
         */
        if ($this->basketHasForeignProduct($storedProducts, $store)) {
            return $this->gatewayReturnForeignProductRefusal($request, 'nmi');
        }

        $cartlist_final_price = $this->serverPayableAmount($requests_data);

        if ($cartlist_final_price === null) {
            return $this->gatewayReturnRefusal();
        }

        /*
         * The charged figure, kept under its own name because `$cartlist_final_price` is
         * REASSIGNED further down (to the basket subtotal, and again by the coupon branch) and
         * the order row needs the amount the card was actually charged.
         */
        $serverPayableAmount = $cartlist_final_price;

        $nmi_api_private_key = \App\Models\Utility::GetValueByName('nmi_api_private_key', $store->id);

        /*
         * The expiry arrives as `YYYY-MM` from a month input. `list()` on a short explode()
         * raised "Undefined array key 1" and 500d, which is a crash on a card form rather than a
         * message -- and it ran BEFORE any of the guards above when it was the first statement.
         */
        $expirationParts = explode('-', (string) $request->nmi_expiration_date);

        if (count($expirationParts) < 2) {
            return redirect()->back()->with('error', __('Please enter a valid card expiration date.'));
        }

        [$year, $month] = $expirationParts;
        $expiration_date = $month . substr($year, 2);
        $orderID = ($requests_data['customer_id'] ?? '') . date('YmdHis');

        /*
         * SINGLE USE, AND NOT ONE STEP EARLIER. Consuming the state is what stops a replayed
         * return reaching the gateway twice, so it has to happen before the charge -- but it
         * used to happen before the GUARDS, which made every refusal above, and every decline
         * below, destroy the checkout. A shopper who mistyped a CVV got
         * "We could not confirm your checkout details" on their next attempt instead of
         * another try. Declines are a routine few percent of card traffic, not an edge case.
         *
         * So: consumed here, and PUT BACK on every path that did not take money. A failed
         * charge re-opens nothing, because nothing was captured.
         */
        /*
         * P1-PAY-02. ONE CHECKOUT, AND ONE PAYMENT, PRODUCE AT MOST ONE ORDER -- and the control
         * is NOT the session. The forget below makes the stored state single-use, which stops a
         * SEQUENTIAL replay; it cannot stop two returns that OVERLAP, because Laravel holds no
         * session lock for the life of these requests and both read the state before either
         * writes the forget. That is the read-check-use straddle already fixed on the Paymera
         * path, where it produced a second order, a second stock decrement and a second wallet
         * credit.
         *
         * TAKEN HERE AND NOT WITH THE OTHER GUARDS, for the same reason the forget is here and
         * not with them: everything above this line can refuse WITHOUT taking money, and this
         * handler is one of the two that let the shopper come back to the same stored state
         * afterwards. The first version of this change claimed above the card-expiry check, so a
         * bare GET to this route -- `Route::any`, so GET is routed, and the expiry check returns
         * before the forget -- burned a live checkout's claim while leaving its state intact, and
         * the shopper's real attempt was then refused as a replay. An independent review caught
         * it. The claim belongs exactly where the money does.
         */
        /*
         * `P01-D2`. CACHE CLAIM ONLY, AND THE REASON IS THE DECLINED CARD BELOW.
         *
         * Every other guarded return also takes a DURABLE claim in `order_gateway_references`, so
         * a replay survives the cache claim's 48-hour TTL. This handler must not: it claims BEFORE
         * the charge, and this method's own DECLINE branch releases the claim so a mistyped CVV
         * does not kill the checkout. The durable claim has no release — owner decision D-29.4
         * forbids one and `GatewayReference` has no such method — so a durable row taken here
         * would outlive the release and refuse the shopper's genuine retry.
         *
         * MEASURED, not reasoned: with the durable claim on, the retry after a decline never
         * reached the gateway at all and `UnguardedOrderWriterTrustBoundaryTest::
         * test_a_declined_card_leaves_the_checkout_retryable` went red.
         *
         * SO THIS IS A NAMED RESIDUAL: NMI is the one guarded return whose replay protection is
         * still the cache claim alone. Closing it needs a SECOND claim taken after a successful
         * charge, which is a separate slice and a separate review.
         */
        if (! $this->claimGatewayReturn($request, 'nmi', $requests_data, false)) {
            return $this->gatewayReturnReplayRefusal();
        }

        \Session::forget(self::CHECKOUT_STATE_KEY);

        $parsedResponse = $this->nmiService->chargeSale([
            'security_key' => $nmi_api_private_key,
            'amount' => $cartlist_final_price,
            'ccnumber' => $request->nmi_card_number,
            'ccexp' => $expiration_date,
            'cvv' => $request->nmi_cvv_code,
            'firstname' => $request->nmi_cardholder_name,
            'lastname' => $request->nmi_cardholder_name,
            'type' => 'sale',
            'orderid' => $orderID,
        ]);

        if (($parsedResponse['response'] ?? null) == 1) {
            /*
             * THE GATEWAY'S OWN ANSWER, RECORDED. `response == 1` is NMI's success code and this
             * handler made the capture itself, so unlike the five pure returns there really is a
             * server-side verification to record. Recording it through the platform's existing
             * service rather than writing the literal 'Paid' is what makes the posture
             * measurable; resolveOrderPaymentStatus() returns the same 'Paid' today.
             */
            $this->gatewayReturnVerifier()->recordVerification(
                'nmi',
                \App\Services\PaymentVerificationResult::verified(
                    'NMI sale response=1 (transactionid ' . ($parsedResponse['transactionid'] ?? 'unknown') . ')',
                    isset($parsedResponse['amount']) ? (string) $parsedResponse['amount'] : null,
                    (string) $cartlist_final_price
                ),
                $cartlist_final_price,
                /*
                 * BOUND TO THIS CHECKOUT, 2026-10-24. NMI has the same record-to-consume distance
                 * the AuthorizeNet plant exploited -- the record is taken here, the order is
                 * written ~730 lines below, and several refusals sit in between. It was blunted
                 * only because 'nmi' is amount-enforced, which is a weaker control than naming
                 * the checkout. Producer and consumer are wired together deliberately: wiring one
                 * without the other would make every NMI order Pending.
                 */
                $this->checkoutNonceOf($requests_data)
            );

            $customer_id = $requests_data['customer_id'] ?? '';

            if(!empty($requests_data['method_id'])){

                $request['method_id'] = $requests_data['method_id'];
            }
            /*
             * P4-F014 / P4-F024. THE STORE'S OWN OWNER, not `User::where('type','admin')->first()`
             * -- which is the first merchant in the shared database, by lowest id, and was cached
             * under one global key for an hour. One arbitrary tenant's plan decided whether every
             * other tenant's orders carry a delivery charge, while the shopper was QUOTED from the
             * right plan (CartController::cart_list_sidebar:38-40,
             * PaymentController::processOrder:1845-1846) -- a divergence inside one request.
             * The predicate below is unchanged; only the user asked is. See App\Support\Commerce\StorePlan.
             */
            $user = \App\Support\Commerce\StorePlan::ownerOf($store);
            $plan = null;
            if ($user && $user->type == 'admin') {
                $plan = Plan::find($user->plan_id);
            }

            /*
             * `$plan->shipping_method` is read four times below and `$plan` was only ever
             * assigned inside the `type == 'admin'` test above -- so on a platform whose admin
             * row is missing, is `super admin`, or whose `plan_id` no longer resolves, this
             * method died on a null property read. On THIS handler that 500 lands after the
             * card has been charged, which is why it is fixed here and not only in the sibling
             * `whatsapp()` that the same package guarded.
             */
            $planShippingMethod = $plan->shipping_method ?? 'off';

            if (module_is_active('PartialPayments')) {
                if($plan && strpos($plan->modules, 'PartialPayments') !== false && \Auth::guard('customers')->user())
                {
                    /*
                     * `&&`, WHERE IT USED TO SAY `||`.  P1-ORD-02 criterion 2.
                     *
                     * `isset()` alone is true for ANY value of a caller-supplied key, so posting
                     * `partial_payment_type=x` on an ORDINARY checkout diverted this return into the
                     * settle-a-balance branch. That branch answers redirect()->back() without writing an
                     * order, and its first statement is
                     * `OrderPartialPayments::find($requests_data['partial_payment_id'])`, which is find(NULL)
                     * when the stored state holds no such key -- a fatal on the next line. Either way the
                     * shopper has been charged and no order row exists.
                     *
                     * AND THE PREDICATE READS THE STORED STATE, not the live request. `Request::merge()`
                     * only overwrites keys the state HOLDS (GuardsGatewayReturn:174-176), so an ordinary
                     * checkout's state -- which carries no `partial_payment_type` -- let a posted one survive
                     * the merge and divert the return. By then the replay claim is consumed and the state
                     * forgotten, so the shopper's payment stands with no order and no retry.
                     *
                     * AND THE ROW IS CHECKED BEFORE IT IS FLIPPED. ManagePartialPayment() is three statements
                     * of vendored code with no store_id and no customer_id predicate, on a model that is in no
                     * `scoped_models` entry -- so without this a signed-in shopper could mark ANY tenant's
                     * pending balance paid by naming its id. See
                     * App\Http\Controllers\Concerns\ResolvesPendingPartialPayment.
                     *
                     * WHAT THIS GUARD DOES NOT ANSWER, stated so the next reader is not misled: it proves the
                     * balance is THIS customer's and still owed. It does NOT prove it was PAID. The settle
                     * branch returns before any provider verification on this handler, so a customer can still
                     * mark their OWN balance settled without a charge. Pre-existing, not closed here, and
                     * recorded in docs/security/P01-ORD-02-PARTIAL-PAYMENT-TOTAL-SOURCE.md section 5.
                     */
                    if (($requests_data['partial_payment_type'] ?? null) === 'pending_payment') {
                        /* `GAP-407`: the row is KEPT, not discarded. It is the server's own statement of
                           which balance and which store this payment settles, and
                           reconcileCaptureAgainstSettledBalance() compares its store against the capture
                           claim's rather than assuming they agree. */
                        $pendingBalance = $this->pendingPartialPaymentRow(
                            $requests_data['partial_payment_id'] ?? null,
                            $store->id ?? null,
                            \Auth::guard('customers')->id()
                        );

                        if ($pendingBalance === null) {
                            \Illuminate\Support\Facades\Log::warning('Pending partial payment refused: the balance named does not belong to this customer.', [
                                'store_id' => $store->id ?? null,
                                'customer_id' => \Auth::guard('customers')->id(),
                                'partial_payment_id' => $requests_data['partial_payment_id'] ?? null,
                            ]);

                            return redirect()->back()->with('error', __('This payment could not be verified.'));
                        }

                        $return = \Workdo\PartialPayments\app\Models\PartialPayments::ManagePartialPayment($requests_data, $slug);
                        if ($return['status'] == 'success') {
                            /*
                             * `GAP-407` / `J67`. THIS BRANCH WRITES NO ORDER, so OrderObserver::created() never
                             * fires and nothing binds the capture claimed above it -- which left one permanent,
                             * unclearable row in the merchant's review queue per online part payment. The
                             * capture is reconciled HERE instead, as having settled a balance on an order that
                             * already existed: order_id stays NULL, so the record still says no order came of
                             * it. ON SUCCESS ONLY -- a refused settlement must stay in the queue, because then
                             * money may have arrived with nothing recorded against it, which is what the queue
                             * is for. See ResolvesPendingPartialPayment::reconcileCaptureAgainstSettledBalance().
                             */
                            $this->reconcileCaptureAgainstSettledBalance($pendingBalance);

                            return redirect()->back()->with('success', __($return['message']));
                        }
                    }
                }
            }
            if (!auth('customers')->user()) {
                if ($request->coupon_code != null) {
                    /* `GAP-410` R2: `['coupon_id']` on a `coupon_info` the caller need not post was
                       `Undefined array key`; the predicate was added by GAP-413/410 and the NULL was not. */
                    $coupon = Coupon::where('id', $request->coupon_info['coupon_id'] ?? 0)->where('store_id', $store->id)->first();
                    /* `GAP-410` R2: a foreign or absent id resolves to NULL here now that the predicate
                       exists, so the bare call was a fatal -- the same mistake class the writer half of
                       this fix exists to avoid. No coupon means no prior uses. */
                    $coupon_email  = $coupon?->PerUsesCouponCount() ?? [];
                    $i = 0;
                    foreach ($coupon_email as $email) {
                        if ($email == $request->billing_info['email']) {
                            $i++;
                        }
                    }

                    if (!empty($coupon->coupon_limit_user)) {
                        if ($i  >= $coupon->coupon_limit_user) {
                            return $this->error(['message' => __('This coupon has expired.')]);
                        }
                    }
                }
            }
            /*
             * `P04-P2-02`, SECOND SLICE. THE COMPARISON ABOVE IS GUEST-ONLY AND PER-USER-ONLY, AND BY
             * THE TIME IT RUNS THE SHOPPER HAS ALREADY PAID -- so the correct addition here is a
             * reading, not a refusal. {@see \App\Services\CouponRedemptionGuard::observe()} carries
             * the whole reason, the three things this reports that the comparison above does not,
             * and why refusing post-capture is the worst available outcome rather than the safe one.
             *
             * IT IS OUTSIDE THE `auth('customers')` WRAPPER ON PURPOSE: a signed-in shopper's cap is
             * compared nowhere on this path today.
             */
            if (!empty($store) && $request->coupon_code != null) {
                app(\App\Services\CouponRedemptionGuard::class)->observe(
                    $store,
                    is_scalar($request->coupon_code) ? trim((string) $request->coupon_code) : null,
                    auth('customers')->id(),
                    is_array($request->billing_info) ? ($request->billing_info['email'] ?? null) : null,
                    null,
                    'NMIPayController::getNMIProductStatus'
                );
            }
            if (!auth('customers')->user()) {
                $rules = [
                    'billing_info' => 'required',
                    'payment_type' => 'required',
                // 'delivery_id' => 'required',
                ];
            } else {
                $rules = [
                    'customer_id' => 'required',
                    'billing_info' => 'required',
                    'payment_type' => 'required',
                    //'delivery_id' => 'required',
                ];
            }


            $validator = \Validator::make($requests_data, $rules);
            if ($validator->fails()) {
                $messages = $validator->getMessageBag();
                Utility::error([
                    'message' => $messages->first()
                ]);
            }

            $cartlist_final_price = 0;
            $final_price = 0;
            $tax_price = 0;
            /*
             * THE BASKET AND ITS TOTALS ARE THE SERVER'S, NOT THE HIDDEN FIELD'S.
             *
             * This was `json_decode($request->input('response_data'), true)` -- the cart the
             * server printed into the payment form and took back from the browser. Every figure
             * below came from it: the line quantities that drive the stock decrements, the
             * `product_id`s they are applied to, and `total_final_price` / `total_sub_price`,
             * which become `orders.product_price` and the order's own total.
             *
             * `$storedCartList` is the SAME array at initiation -- PaymentService's NMI arm hands
             * one `$cartList` to both the session and the view (PaymentService.php:4228-4236) --
             * so a genuine checkout is priced identically and nothing in the contract changes.
             * What changes is that a caller editing the hidden field now edits nothing.
             *
             * The guards above have already refused an empty basket and an unusable line
             * quantity, before the card was charged.
             */
            $response = $storedCartList;
            $products = $storedProducts;
            $cartlist_final_price = !empty($response['final_price']) ? $response['final_price'] : 0;
            $product_price = !empty($response['total_final_price']) ? $response['total_final_price'] : 0;
            $final_price = $response['total_final_price'] ?? 0;
            $total_sub_price = $response['total_sub_price'] ?? 0;
            $tax_price = !empty($requests_data['tax_price']) ? $requests_data['tax_price'] : ($response['tax_price'] ?? 0);
            $billing = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

            /*
             * THE PAYABLE THE CARD WAS ACTUALLY CHARGED, kept for the order row.
             *
             * `$order->final_price` read `$final_sub_total_price` on the shipping-enabled branch
             * -- A VARIABLE THIS METHOD NEVER ASSIGNS. PHP 8 raises a warning and evaluates it as
             * null, so every such order recorded `final_price` 0.00 while the card was charged
             * the real amount. It is the state's `cartlist_final_price`: products + server
             * shipping + server tax, which prepareFinalRequestData() composes
             * (PaymentController.php:1721) and which serverPayableAmount() has already validated
             * as the figure handed to the gateway.
             */
            $final_sub_total_price = $serverPayableAmount;

            $coupon_price = 0;
            // coupon api call
            if (!empty($requests_data['coupon_code'])) {
                if (isset($requests_data['coupon_info']) && $requests_data['coupon_info']) {
                    $coupon_price = $requests_data['coupon_info']['coupon_discount_amount'] ?? 0;
                    /* `GAP-1401` / `P01-C2`: AND THE FIGURE THE SERVER'S OWN CART APPLIED, which is NOT the
                       line above. `$coupon_price` here is `coupon_info.coupon_discount_amount` -- request-
                       writable (`GAP-413`) and, on a percentage coupon, the configured RATE: 10.00 beside
                       22.00 really taken off. This column lowers a refund-withholding cap, so it reads
                       `total_coupon_price` off the payload THIS handler was handed, which the server built
                       and which is the figure the charge reflects -- AppliedCouponDiscount::fromServerCart().
                       This branch is the live web route: processOrder() merges a `coupon_info` in before we
                       are called, so the `else` below -- which has its own apply_coupon() answer -- is not
                       reached there, and these two columns were NULL and 0.00 on every cod order. */
                    $ssAppliedCouponDiscount = \App\Support\Commerce\AppliedCouponDiscount::fromServerCart($response);
                    /* And the total the coupon LEFT TO PAY, by the SAME definition the `else` branch gets from
                       `apply_coupon()`: that method's `final_price` is
                       `SetNumber($cart->final_price - $cart->total_coupon_price)`, written identically in both of
                       its arms (Api\ApiController::apply_coupon()), over the same cart payload this handler holds.
                       Derived here rather than copied as a figure: the first draft of this line recorded the
                       cart's raw `final_price` on the belief the two were "measured identical", and
                       CodAppliedCouponDiscountCoverageTest refused it -- 220.00 against a real 198.00, i.e. the
                       coupon's own 22.00, which is the one quantity the column is about. */
                    $ssCouponFinalAmount = $ssAppliedCouponDiscount !== null
                        && isset($response['final_price']) && is_numeric($response['final_price'])
                            ? max(0.0, (float) $response['final_price'] - $ssAppliedCouponDiscount)
                            : null;
                } else {
                    $coupon_data = $requests_data['coupon_code'];
                    $apply_coupon = [
                        'coupon_code' => $coupon_data,
                        'sub_total' => $product_price,
                        'slug' => $requests_data['slug']

                    ];
                    $request->merge($apply_coupon);

                    $couponss = new ApiController();
                    $apply_coupon_response = $couponss->apply_coupon($request, $slug);
                    $apply_coupon = (array)$apply_coupon_response->getData()->data;
                    $order_array['coupon']['message'] = $apply_coupon['message'];
                    $order_array['coupon']['status'] = false;
                    if (!empty($apply_coupon['final_price'])) {
                        $cartlist_final_price = $apply_coupon['final_price'];
                        $coupon_price = $apply_coupon['amount'];
                        /* `GAP-1401` / `P01-C2`: the SERVER's own figure for what the coupon took off, from this
                           handler's own `apply_coupon()` call, carried to the `order_coupon_details` writer below.
                           A SEPARATE VARIABLE rather than `$coupon_price`, because that one is also assigned
                           from `$requests_data['coupon_info']` on two of these handlers and a refund ceiling must
                           not read a figure a caller can post. */
                        $ssAppliedCouponDiscount = (float) $apply_coupon['amount'];
                        /* `P01-C2`: and the total the coupon LEFT TO PAY, from the same answer, for the writer
                           below -- `coupon_final_amount` was written from a cart key this path does not set, so
                           it was 0.00 on every web order and the order screen's "price" row read zero. Guarded
                           identically to the figure above, for the same reason. */
                        $ssCouponFinalAmount = (float) $apply_coupon['final_price'];
                        $order_array['coupon']['status'] = true;
                    }
                }
            } elseif (!empty($requests_data['cartlist']['coupon_code'])) {
                $coupon_info = is_object($requests_data['cartlist']['coupon_info']) ? (array) $requests_data['cartlist']['coupon_info'] : $requests_data['cartlist']['coupon_info'];
                if (isset($coupon_info) && $coupon_info) {
                    $coupon_price =  ($coupon_info['coupon_final_amount'] ?? 0);
                } else {
                    $coupon_data = $requests_data['cartlist']['coupon_code'];
                    $apply_coupon = [
                        'coupon_code' => $coupon_data,
                        'sub_total' => $product_price,
                        'slug' => $requests_data['slug']

                    ];
                    $request->merge($apply_coupon);

                    $couponss = new ApiController();
                    $apply_coupon_response = $couponss->apply_coupon($request, $slug);
                    $apply_coupon = (array)$apply_coupon_response->getData()->data;
                    $order_array['coupon']['message'] = $apply_coupon['message'];
                    $order_array['coupon']['status'] = false;
                    if (!empty($apply_coupon['final_price'])) {
                        $cartlist_final_price = $apply_coupon['final_price'];
                        $coupon_price = $apply_coupon['amount'];
                        /* `GAP-1401` / `P01-C2`: the SERVER's own figure for what the coupon took off, from this
                           handler's own `apply_coupon()` call, carried to the `order_coupon_details` writer below.
                           A SEPARATE VARIABLE rather than `$coupon_price`, because that one is also assigned
                           from `$requests_data['coupon_info']` on two of these handlers and a refund ceiling must
                           not read a figure a caller can post. */
                        $ssAppliedCouponDiscount = (float) $apply_coupon['amount'];
                        /* `P01-C2`: and the total the coupon LEFT TO PAY, from the same answer, for the writer
                           below -- `coupon_final_amount` was written from a cart key this path does not set, so
                           it was 0.00 on every web order and the order screen's "price" row read zero. Guarded
                           identically to the figure above, for the same reason. */
                        $ssCouponFinalAmount = (float) $apply_coupon['final_price'];
                        $order_array['coupon']['status'] = true;
                    }
                }
            }
            $delivery_price = 0;
            if ($planShippingMethod == 'on') {
                /*
                 * `#137` AUDIT, 2026-12-04 -- THE CLIENT SHORT-CIRCUIT IS DELETED HERE, AS IT
                 * ALREADY WAS IN THE CANONICAL PATH, AND THIS HANDLER WAS THE ONE THE SWEEP MISSED.
                 * ---------------------------------------------------------------------------------
                 *
                 * WHAT WAS HERE: `if (isset($requests_data['shipping_final_price'])) { $delivery_price
                 * = $requests_data['shipping_final_price']; } else { <server computation> }`. So
                 * whenever the stored checkout state carried a shipping figure, the server never
                 * computed one -- the posted shipping price became the charged shipping price.
                 * `PaymentService::getProductStatus()` deleted exactly this, in exactly these words
                 * ("it let the posted shipping price become the charged shipping price"), and
                 * replaced it with an unconditional server computation plus a discard warning.
                 * NMI kept it. Measured 2026-12-04: after that sweep this was the LAST reader of
                 * `$requests_data['shipping_final_price']` in `app/` -- `PaymentController`'s only
                 * occurrence is a write of 0 -- so this change finishes the sweep rather than
                 * starting a new policy.
                 *
                 * HOW IT WAS FOUND, which is worth recording because the first instrument missed
                 * it. A per-file count of the exact string `$delivery_price = $data['shipping_final_price'];`
                 * found one site in each of the seven gateway writers and reported this file as
                 * fully repaired. `ShippingComponentFidelityTest`'s SAFE-SET case -- "no file may
                 * read anything named `shipping_final_price` into `$delivery_price`" -- found the
                 * second site immediately. A list of dangerous spellings is always short by the one
                 * nobody thought of; this one differed only in the array being read.
                 *
                 * CONTROL NOW ALWAYS FALLS THROUGH to the server computation, which is the shape of
                 * the canonical path. Two consequences, both deliberate:
                 *
                 *   - the tax line below now runs whenever `method_id` is present, where before it
                 *     was skipped on the client-shipping branch. That is the same structural change
                 *     the canonical path made.
                 *   - its fallback is corrected from `$content['final_tax_price']` to
                 *     `$data['final_tax_price']`. `$content` is the raw JSON **string**; indexing a
                 *     string by a non-numeric key cannot return that field, so the fallback could
                 *     never fire -- the canonical path records the same reading. Correcting it to
                 *     the decoded array is strictly safer than leaving a dead read that this change
                 *     makes reachable in one more case. THE CLIENT-PREFERRED TAX VALUE ITSELF IS NOT
                 *     TOUCHED HERE: `$requests_data['tax_price']` still wins where it is present.
                 *     That is a separate finding with its own disposition, and absorbing it into
                 *     this repair would merge two defects into one row.
                 */
                if (!empty($request->method_id)) {
                    $del_charge = new CartController();
                    $delivery_charge = $del_charge->get_shipping_method($request, $slug);
                    $content = $delivery_charge->getContent();

                    $data = json_decode($content, true);
                    $delivery_price = $data['total_final_price'] ?? 0;   // `#137` 2026-12-04: the NUMERIC carriage. `shipping_final_price` is a currency-formatted display string from `CartController::get_shipping_method()`, and `orders.delivery_price` is cast `float`, so `"$25.00"` was stored as 0.00. See that method's own note.
                    $tax_price = $requests_data['tax_price'] ?? ($data['final_tax_price'] ?? 0);
                }
                // else {
                //     return $this->error(['message' => __('Shipping Method not found')]);
                // }

                if (isset($requests_data['shipping_final_price'])
                    && ! \App\Services\OrderTotalReconciler::amountsMatch(
                        (string) $requests_data['shipping_final_price'],
                        (string) $delivery_price
                    )
                ) {
                    \Illuminate\Support\Facades\Log::warning(
                        'Checkout: client-supplied shipping_final_price discarded (server value used)',
                        [
                            'site' => __METHOD__,
                            'client_shipping_final_price' => (string) $requests_data['shipping_final_price'],
                            'server_shipping_final_price' => (string) $delivery_price,
                        ]
                    );
                }
            } else {
                if (!empty($tax_price)) {
                    $tax_price = $tax_price;
                }else{
                    $tax_price = 0;
                }
            }

            $settings = Setting::where('store_id', $store->id)->pluck('value', 'name')->toArray();
            // Order stock decrease start
            $prodduct_id_array = [];
            /*
             * Decrements applied by this loop, so they can be GIVEN BACK when a later line
             * cannot be fulfilled and no order is therefore written. Before this, the three
             * `return $this->error(...)` exits below left every line already processed
             * decremented, with the card charged and no order row -- and the store-scoped product
             * lookup added in this package makes that exit reachable for the first time, on a
             * cart line naming another merchant's product.
             */
            $appliedStockChanges = [];
            /*
             * P1-ORD-02 criterion 2 -- THE DEPOSIT IS PRICED HERE, WHILE THE CART STILL EXISTS.
             *
             * The order's write site is where the total is SET and the wrong place to ASK for it. The module's
             * `ManageDeposit()` re-reads the basket through `ApiController::cart_list()`, and the loop below
             * DELETES the cart rows before `new Order()` is reached -- so called down there it finds an empty
             * basket, falls off the end of its own `if (! empty($products))` and returns NULL.
             *
             * MEASURED on EasebuzzController, and this is the part worth keeping: the first cut called the
             * resolver at the write site, exactly as the already-repaired `PaymentService` does, and it SILENTLY
             * fell back to the subtotal -- no exception, nothing logged, the order charged 100.00 where the
             * module prices 10.00. The same call made here returns `deposite_amount = "10.00"`. `PaymentService`
             * gets away with it only because a previous package DEFERRED its cart delete to after the order
             * commits (PaymentService.php:2592-2615); these controllers still delete first.
             *
             * See App\Http\Controllers\Concerns\ResolvesPartialPaymentDeposit for what was wrong with reading
             * the total out of the posted checkout state.
             */
            $partialPaymentDeposit = null;

            /*
             * THE CONDITION IS THE WRITE SITE'S INTENT, NOT ITS LITERAL TEXT, and the difference was a money
             * regression this package introduced and a read-only review caught.
             *
             * The write site below gates on a BARE `module_is_active('PartialPayments')`. On a route that
             * carries a slug that helper means "the STORE OWNER'S PLAN BUNDLES THE MODULE"
             * (app/Helper/helper.php:1359-1381) -- NOT "this store turned partial payments on". For a store in
             * that state the module does not refuse: its per-product body is skipped
             * (PartialPaymentsController.php:562), control reaches the `else` at :660, and it returns
             * `deposite_amount = "0.00"`. MEASURED exactly that. `is_numeric("0.00")` is true, so the resolver
             * accepts it, `$partialPaymentDeposit` is non-null, the `??` below never fires and the order
             * persists a total of ZERO while the card is charged the real amount.
             *
             * So the deposit is computed only when partial payments are actually ON for this store and a
             * customer is signed in -- the two limbs the other four controllers already carry at both their
             * early block and their write site. For every other store `$partialPaymentDeposit` stays null and
             * the `??` restores the server figure, which is what the line did before this package.
             *
             * The guest limb matters for a second reason: `ManageDeposit()` re-reads the basket through
             * `ApiController::cart_list()`, which refuses an unauthenticated caller, so without it every guest
             * checkout logged "deposit recomputation failed" -- poisoning the one signal that is supposed to
             * mean a money path could not be priced.
             */
            if (module_is_active('PartialPayments') && \Auth::guard('customers')->user() && (isset($settings['enable_partial_payment']) && $settings['enable_partial_payment'] == 'on')) {
                $partialPaymentDeposit = $this->partialPaymentDeposit(
                    $request,
                    $slug,
                    [
                        'tax_price' => $tax_price,
                        'shipping_price' => $delivery_price,
                        /* `P01-C2` ITEM (d), the same correction as `PaymentService::getProductStatus()`
                           and for the same measured reason: on the branch this handler takes when a
                           `coupon_info` is already present, `$coupon_price` is
                           `coupon_info.coupon_discount_amount` -- the configured RATE on a percentage
                           coupon, and request-writable (`GAP-413`). `ManageDeposit()` subtracts it from
                           the money the card is charged. The applied figure is the one `cart_list()`
                           quoted. See PartialPaymentDepositCoupon::componentFor(). */
                        'coupon_price' => \App\Support\Commerce\PartialPaymentDepositCoupon::componentFor(
                            $ssAppliedCouponDiscount ?? null,
                            $coupon_price
                        ),
                        'total_sub_price' => $total_sub_price,
                    ],
                    $total_sub_price
                );
            }

            if (!empty($products)) {
                foreach ($products as $key => $product) {
                    $prodduct_id_array[] = $product['product_id'];

                    $product_id = $product['product_id'];
                    $variant_id = $product['variant_id'];
                    $qtyy = !empty($product['qty']) ? $product['qty'] : 0;

                    /*
                     * STORE-SCOPED, because `Product` is NOT in config/tenancy.php's
                     * `scoped_models` -- StoreScope::isActiveFor() short-circuits for it, so
                     * `Product::find($id)` reaches EVERY tenant's catalogue for every principal.
                     * That is the S19/S32 cross-tenant stock drain: a cart line naming another
                     * merchant's product id decrements THAT merchant's stock from this store's
                     * checkout.
                     *
                     * A NULL `store_id` is still accepted. The column is nullable and legacy rows
                     * may not carry one; refusing those would hide a merchant's own product and
                     * break a live catalogue. What is refused is a PROVABLE mismatch -- the same
                     * rule and the same reasoning as 0ad3f7e0 applied to ShippingMethod.
                     *
                     * SUBSUMED, AND RECORDED AS UNPROVEN RATHER THAN CLAIMED AS A GUARD.
                     * basketHasForeignProduct() now refuses the same basket BEFORE the card is
                     * charged, which is strictly better placed, and a removal check confirms
                     * this predicate now fails no test: 34 of 34 still pass with it reverted to
                     * a bare `Product::where('id', $product_id)`. It is kept as defence in depth
                     * at zero cost -- the only protection left if the pre-flight is ever bypassed
                     * or a new caller reaches this loop directly. Same honesty S32 applied to the
                     * `method_id` pin once 0ad3f7e0 subsumed it: a later fix can stop an earlier
                     * guard from biting, and nothing re-checks it unless someone looks.
                     */
                    $Product = Product::where('id', $product_id)
                        ->where(function ($q) use ($store) {
                            $q->where('store_id', $store->id)->orWhereNull('store_id');
                        })
                        ->first();
                    $datas = $Product;
                    if(isset($settings['stock_management']) && $settings['stock_management'] == 'on')
                    {
                        if (!empty($product_id) && !empty($variant_id) && $product_id != 0 && $variant_id != 0) {
                            /*
                             * DEFENCE IN DEPTH BEHIND basketHasForeignProduct(). The pre-flight
                             * refuses a foreign product before the card is charged, so `$Product`
                             * should never be null here. If it ever is, this branch must not
                             * proceed: `ProductVariant`'s only predicate is the caller's own
                             * `variant_id` and `product_id` -- the model carries no StoreScope and
                             * is not in config/tenancy.php's `scoped_models` -- so it would
                             * decrement whatever that pair resolves to, and `$datas` (= `$Product`)
                             * is dereferenced below on the no-manage-stock leg. The sibling
                             * `elseif` branch has always had this guard; this one never did.
                             *
                             * SUBSUMED LIKE THE PREDICATE ABOVE, and recorded the same way: with
                             * basketHasForeignProduct() running before the charge, a removal
                             * check shows this `empty($Product)` test fails nothing (34 of 34
                             * pass without it). The `empty($ProductStock)` test below is a
                             * DIFFERENT guard and does bite -- see the 'missing variant row'
                             * case of test_a_charged_card_does_not_end_in_a_crash.
                             */
                            if (empty($Product)) {
                                $this->restoreStockDecrements($appliedStockChanges);

                                return $this->error(['message' => __('Product not found .')]);
                            }

                            $ProductStock = ProductVariant::where('id', $variant_id)->where('product_id', $product_id)->first();

                            /*
                             * And `$ProductStock` is tested BEFORE it is dereferenced. `explode()`
                             * on `$ProductStock->variation_option` ran first and
                             * `if (!empty($ProductStock))` came after it, so a line naming a
                             * variant id that does not exist for its product raised a null
                             * property read instead of reaching the handler's own "Product not
                             * found" path. Pre-existing and shared with the five sibling gateway
                             * handlers; fixed here because this one has already taken the money by
                             * the time it throws.
                             */
                            if (empty($ProductStock)) {
                                $this->restoreStockDecrements($appliedStockChanges);

                                return $this->error(['message' => __('Product not found .')]);
                            }

                            $variationOptions = explode(',', $ProductStock->variation_option);
                            $option = in_array('manage_stock', $variationOptions);
                            if (!empty($ProductStock)) {
                                if($option == true)
                                {
                                    /*
                                     * ATOMIC, and recorded so it can be given back. This was a
                                     * read-modify-write -- two concurrent checkouts both wrote
                                     * `stock - qty` and the second overwrote the first -- and
                                     * nothing anywhere in this handler could undo a decrement
                                     * once a later line failed, which on a CARD CHARGE means the
                                     * money is already taken. $rejectOnShortfall is false for the
                                     * same reason it is false in PaymentController's return
                                     * paths: past the capture, overselling and reporting it beats
                                     * discarding a paid basket.
                                     */
                                    $this->decrementStockOrFail($appliedStockChanges, 'variant', $ProductStock, $qtyy, false);

                                    if($ProductStock->stock <= $ProductStock->low_stock_threshold)
                                    {
                                        if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_low_stock",json_decode($settings['notification'] ?? '[]')))
                                        {
                                            /*
                                             * F99. `(object)` AT FOUR CALL SITES, and it is the
                                             * same array-vs-object migration miss as F89 -- found
                                             * by the independent review of that fix, not by this
                                             * handler's own tests.
                                             *
                                             * Both helpers' FIRST statement, outside their own
                                             * try/catch, is
                                             * `Product::find($product->product_id)`
                                             * (Utility.php:3548 and :3360). `$product` here is a
                                             * cart line from `storedCheckoutCartList()`, i.e. an
                                             * ARRAY, so that read warns and Laravel promotes it to
                                             * an ErrorException.
                                             *
                                             * THESE FOUR ARE WORSE PLACED THAN F89. They sit in
                                             * the stock loop -- after `chargeSale()` captured
                                             * (:327) and after the decrement -- but BEFORE
                                             * `new Order()`. So the card is debited, the stock is
                                             * gone, and there is no order row at all; and the
                                             * checkout claim is already consumed, so the retry is
                                             * refused too.
                                             *
                                             * REACHABLE ONLY WITH THE MERCHANT'S NOTIFICATION
                                             * SETTINGS ON, which is why no test here had reached
                                             * it: `stock_management` on, `enable_low_stock` or
                                             * `enable_out_of_stock` in `notification`, and
                                             * `twilio_setting_enabled` on. Reproduced as HTTP 500
                                             * with the capture recorded, as a fifth case on
                                             * test_a_charged_card_does_not_end_in_a_crash.
                                             *
                                             * ONLY THE FIRST OF THE FOUR IS COVERED BY A TEST,
                                             * and that is measured rather than assumed: reverting
                                             * this cast alone fails the new case, while the other
                                             * three (`:792` out-of-stock variant, and both
                                             * non-manage-stock legs) are not reached by it. Driving
                                             * each would need a different stock figure and a
                                             * different notification flag per case. They are fixed
                                             * because they are the SAME expression in the same
                                             * loop reading the same array -- but the test proves
                                             * one, and saying so is the point.
                                             *
                                             * `(object)` RATHER THAN A DIFFERENT ARGUMENT, because
                                             * it is behaviour-identical to what these call sites
                                             * passed before the array migration. The helpers read
                                             * exactly `->product_id` and `->name`, and the cart
                                             * line carries both keys (Cart.php builds
                                             * `product_id` and `name` on every line), so the cast
                                             * restores the pre-migration object with the same two
                                             * values and changes nothing downstream. Passing a
                                             * loaded `Product` model instead would have made
                                             * `->product_id` null and relied on the helpers'
                                             * `!empty()` fallback -- a different value reaching a
                                             * notification message, for no benefit.
                                             */
                                            if(isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] =="on")
                                            {
                                                Utility::variant_low_stock_threshold((object) $product,$ProductStock,$settings);
                                            }

                                        }
                                    }
                                    if($ProductStock->stock <= ($settings['out_of_stock_threshold'] ?? '0'))
                                    {
                                        if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_out_of_stock",json_decode($settings['notification'] ?? '[]')))
                                        {
                                            if(isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] =="on")
                                            {
                                                Utility::variant_out_of_stock((object) $product,$ProductStock,$settings);
                                            }
                                        }
                                    }
                                }
                                else
                                {
                                    /*
                                     * ATOMIC, and recorded so it can be given back. This was a
                                     * read-modify-write -- two concurrent checkouts both wrote
                                     * `stock - qty` and the second overwrote the first -- and
                                     * nothing anywhere in this handler could undo a decrement
                                     * once a later line failed, which on a CARD CHARGE means the
                                     * money is already taken. $rejectOnShortfall is false for the
                                     * same reason it is false in PaymentController's return
                                     * paths: past the capture, overselling and reporting it beats
                                     * discarding a paid basket.
                                     */
                                    $this->decrementStockOrFail($appliedStockChanges, 'product', $datas, $qtyy, false);
                                    if($datas->product_stock <= $datas->low_stock_threshold)
                                    {
                                        if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_low_stock",json_decode($settings['notification'] ?? '[]')))
                                        {
                                            if(isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] =="on")
                                            {
                                                Utility::variant_low_stock_threshold((object) $product,$datas,$settings);
                                            }

                                        }
                                    }
                                    if($datas->product_stock <= ($settings['out_of_stock_threshold'] ?? '0'))
                                    {
                                        if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_out_of_stock",json_decode($settings['notification'] ?? '[]')))
                                        {
                                            if(isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] =="on")
                                            {
                                                Utility::variant_out_of_stock((object) $product,$datas,$settings);
                                            }
                                        }
                                    }
                                    if($datas->product_stock <= ($settings['out_of_stock_threshold'] ?? '0') && $datas->stock_order_status == 'notify_customer')
                                    {
                                        //Stock Mail
                                        $order_email = $billing['email'];
                                        $owner=User::find($store->created_by);
                                        $ProductId    = '';

                                        try
                                        {
                                            $dArr = [
                                                'item_variable' => $Product->id,
                                                'product_name' => $Product->name,
                                                'customer_name' => $billing['firstname'],
                                            ];

                                            // Send Email
                                            $resp = Utility::sendEmailTemplate('Stock Status', $order_email, $dArr, $owner,$store, $ProductId);
                                        }
                                        catch(\Exception $e)
                                        {
                                            $smtp_error = __('E-Mail has been not sent due to SMTP configuration');
                                        }
                                        try
                                        {
                                            $mobile_no =$request['billing_info']['billing_user_telephone'];
                                            $customer_name =$request['billing_info']['firstname'];
                                            $msg =   __("Dear,$customer_name .Hi,We are excited to inform you that the product you have been waiting for is now back in stock.Product Name: :$Product->name. ");
                                            $resp  = Utility::SendMsgs('Stock Status', $mobile_no, $msg);
                                        }
                                        catch(\Exception $e)
                                        {
                                            $smtp_error = __('Invalid OAuth access token - Cannot parse access token');
                                        }
                                    }
                                }
                            } else {
                                $this->restoreStockDecrements($appliedStockChanges);

                                return $this->error(['message' => __('Product not found .')]);
                            }
                        } elseif (!empty($product_id) && $product_id != 0) {

                            if (!empty($Product)) {
                                /* ATOMIC and recorded -- see the note on the variant branch above. */
                                $this->decrementStockOrFail($appliedStockChanges, 'product', $Product, $qtyy, false);
                                if($Product['product_stock'] <= $Product['low_stock_threshold'])
                                {
                                    if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_low_stock",json_decode($settings['notification'] ?? '[]')))
                                    {
                                        if(isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] =="on")
                                        {
                                            Utility::low_stock_threshold($Product,$settings);
                                        }
                                    }
                                }

                                if($Product['product_stock'] <= ($settings['out_of_stock_threshold'] ?? '0'))
                                {
                                    if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_out_of_stock",json_decode($settings['notification'] ?? '[]')))
                                    {
                                        if(isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] =="on")
                                        {
                                            Utility::out_of_stock($Product,$settings);
                                        }
                                    }
                                }

                                if($Product['product_stock'] <= ($settings['out_of_stock_threshold'] ?? '0') && $Product['stock_order_status'] == 'notify_customer')
                                {
                                    //Stock Mail
                                    $order_email = $billing['email'];
                                    $owner=User::find($store->created_by);
                                    $ProductId    = '';

                                    try
                                    {
                                    $dArr = [
                                    'item_variable' => $Product->id,
                                    'product_name' => $Product->name,
                                    'customer_name' => $billing['firstname'],
                                    ];

                                    // Send Email
                                    $resp = Utility::sendEmailTemplate('Stock Status', $order_email, $dArr, $owner,$store, $ProductId);
                                    }
                                    catch(\Exception $e)
                                    {
                                    $smtp_error = __('E-Mail has been not sent due to SMTP configuration');
                                    }
                                    try
                                    {
                                        $mobile_no =$request['billing_info']['billing_user_telephone'];
                                        $customer_name =$request['billing_info']['firstname'];
                                        $msg =   __("Dear,$customer_name .Hi,We are excited to inform you that the product you have been waiting for is now back in stock.Product Name: :$Product->name. ");
                                        $resp  = Utility::SendMsgs('Stock Status', $mobile_no, $msg);
                                    }
                                    catch(\Exception $e)
                                    {
                                        $smtp_error = __('Invalid OAuth access token - Cannot parse access token');
                                    }
                                }

                            } else {
                                $this->restoreStockDecrements($appliedStockChanges);

                                return $this->error(['message' => __('Product not found .')]);
                            }
                        } else {
                            $this->restoreStockDecrements($appliedStockChanges);

                            return $this->error(['message' => __('Please fill proper product json field .')]);
                        }
                    }
                    // remove from cart
                    // P1-SEC-24: the buyer's basket is the AUTHENTICATED customer's. `$request->customer_id` here is the stored checkout
                    // state -- '' for a guest (MySQL reads '' = 0) or the id of whoever's e-mail was typed -- and is not an owner.
                    Cart::forCustomer(auth('customers')->id())->where('product_id', $product_id)->where('variant_id', $variant_id)->where('store_id',$store->id)->delete();
                }
            }
            if (isset($request->customer_id) && !empty($request->customer_id)) {
                /*
                 * `store_id`, which the per-line delete four lines above already carries and this
                 * one did not. `customer_id` is pinned from the stored state by
                 * adoptStoredCheckoutState(), so it is no longer the caller's -- but a bare
                 * `customer_id` predicate still empties that customer's basket in EVERY store,
                 * and `Cart`'s own StoreScope cannot be relied on to supply the missing half:
                 * config/tenancy.php sets `null_tenant => 'open'`, so a principal that resolves
                 * no tenant gets no predicate from the scope either.
                 */
                Cart::forCustomer(auth('customers')->id())->where('store_id', $store->id)->delete();
            }
            // Order stock decrease end
            if (!empty($prodduct_id_array)) {
                $prodduct_id_array = $prodduct_id_array = array_unique($prodduct_id_array);
                $prodduct_id_array = implode(',', $prodduct_id_array);
            } else {
                $prodduct_id_array = '';
            }

            $product_reward_point = 1;

            $product_order_id  = '0' . date('YmdHis');
            $is_guest = 1;
            // F46. The AUTHENTICATED customer's id, never $request->customer_id. This is one of NINE byte-for-
            // byte copies of the same checkout block; see app/Services/PaymentService.php for the full
            // reasoning. The guest branch is untouched, and PosController is deliberately NOT changed -- it
            // uses the MERCHANT guard and the merchant legitimately picks the customer.
            $orderCustomerId = ! empty($request->customer_id) ? $request->customer_id : 0;
            if (auth('customers')->check()) {
                $orderCustomerId = auth('customers')->id();
                $product_order_id  = $orderCustomerId . date('YmdHis');
                $is_guest = 0;
            }
            // add in  Order table  start
            $order = new Order();
            $order->order_source = Order::SOURCE_STOREFRONT;
            $order->product_order_id = $product_order_id;
            $order->order_date = date('Y-m-d H:i:s');
            $order->customer_id = $orderCustomerId;   // F46
            $order->is_guest = $is_guest;
            $order->product_id = $prodduct_id_array;
            $order->product_json = json_encode($products);
            /*
             * GAP-143 (a): `orders.product_price` WAS ASSIGNED HERE FROM `$product_price`, the cart's
             * tax-inclusive merchandise figure. Under the ruled `net_base` representation it is derived
             * from the other three components once `final_price` is decided -- see the assignment below
             * the `final_price` branches.
             */
            $order->coupon_price = $coupon_price;
            $order->delivery_price = $delivery_price;
            $order->tax_price = $tax_price;
            /* GAP-1394 / GAP-1395: the total owed for the BASKET, which is `final_price` on every arm
               where that IS the amount owed, and the arm's own pre-reduction figure on the reward and
               partial-payment arms, where it is not. Null means "final_price is the basket total".
               Declared before the branches so a new arm has to choose. */
            $basketTotalOwed = null;
            if (!auth('customers')->user()) {
                if ($planShippingMethod == "on") {
                    $order->final_price = $final_sub_total_price;
                } else {
                    $order->final_price = $final_price - $coupon_price;
                }

            }elseif (module_is_active('PartialPayments')) {
                /*
                 * P1-ORD-02 criterion 2. THIS WAS
                 *
                 *     $order->final_price = $requests_data['cartlist_final_price'] ?? $total_sub_price;
                 *
                 * and `$requests_data` is the stored checkout state, which `PaymentService` stores as
                 * `$request->except('attachment','payment_receipt')` -- the whole POST BODY of the
                 * checkout request. SERVER-STORED IS NOT SERVER-DERIVED: a key the shopper posts at
                 * initiation is in the array this return reads back.
                 *
                 * WHICH INITIATION PATHS LET A CALLER CHOOSE IT -- measured on the REAL route, because the
                 * first write-up of this package overclaimed it and a read-only review called that. `POST
                 * {slug}/process-order`, signed in as a customer, posting `cartlist_final_price = 1.00`,
                 * stores:
                 *     partial payments off, plain              100.00  (the SERVER's figure)
                 *     partial payments on,  plain               10.00  (the MODULE's deposit)
                 *     partial payments on,  pending_payment      1.00  (THE CALLER'S OWN FIGURE)
                 * The first two are prepareFinalRequestData() overwriting the key before the session store
                 * (PaymentController:1802, :1826), so on those paths this repair is DEFENCE IN DEPTH rather
                 * than a live fix. The third IS live: that method's own `else` limb (:1831) writes
                 * `$request->payment_amount` with nothing checking it against the amount outstanding.
                 * Pinned by tests/Feature/Commerce/PartialPaymentDepositSourceTest.php.
                 *
                 * UNLIKE ITS FIVE SIBLINGS this file DOES assign `$total_sub_price` (:459), so the old
                 * `??` limb here was not an undefined variable. The defect was the posted total alone.
                 *
                 * Recomputed through the module's own server-side ManageDeposit(), with the
                 * server-derived components merged in first so neither the deposit nor its inputs can
                 * come from the caller. The same repair 569494d2 made at PaymentService and
                 * PaymentController, which this file was missed out of. See
                 * App\Http\Controllers\Concerns\ResolvesPartialPaymentDeposit.
                 */
                // `$final_sub_total_price` (:474) and NOT `$total_sub_price` (:459): the former is
                // `$serverPayableAmount`, documented there as the payable the card was actually charged,
                // and therefore the figure the pre-change `$requests_data['cartlist_final_price']` carried
                // on this path. Using the bare cart subtotal here would quietly change the amount for every
                // store that takes the fallback.
                /* GAP-1395: `final_price` on this arm is the module's DEPOSIT, not the amount owed for
                   the basket -- the remainder lives in the PartialPayments module's own tables. The
                   basket total is what the plain arm of this writer would have charged. */
                $basketTotalOwed = $planShippingMethod == "on" ? $final_sub_total_price : $final_price - $coupon_price;
                $order->final_price = $partialPaymentDeposit ?? $final_sub_total_price;
                \Workdo\PartialPayments\app\Models\OrderPartialPayments::OrderPartialPayments($order, $slug , $request);
            }else{
                if (module_is_active('RewardClubPoint') && isset($requests_data['club_point_is_active']) && $requests_data['club_point_is_active'] == 'on') {
                    $customerDetail = Customer::find($customer_id);
                    $rewardSetting = getAdminAllSetting($store->created_by,$store->id) ?? null;
                    $saveRewardPrice = RewardPointDiscount::for((float) ($customerDetail->total_club_point ?? 0), $rewardSetting);
                    if ($planShippingMethod == "on") {
                        /*
                         * NOT `- $saveRewardPrice`. The reward discount is ALREADY inside this
                         * figure: PaymentController::processRewardPoints() (:1520-1530)
                         * subtracts it from the cart's `final_price` at initiation, and
                         * prepareFinalRequestData() then composes `cartlist_final_price` from
                         * that -- which is what serverPayableAmount() returns and what the card
                         * was charged. Subtracting it again recorded an order total BELOW the
                         * amount captured.
                         *
                         * This was introduced by assigning `$final_sub_total_price` at all:
                         * before that the variable was unassigned, so the line evaluated to
                         * `0 - $saveRewardPrice` -- a negative total, broken differently. The
                         * order now records the amount the card was charged, as the
                         * non-reward branch below it does.
                         *
                         * The shipping-OFF branches are deliberately untouched BY THAT REPAIR:
                         * they build from `total_final_price`, which processRewardPoints() does
                         * not adjust, and their dropping of `$coupon_price` is the pre-existing
                         * item S32 records for all six gateway handlers, gated on S24.
                         *
                         * "UNTOUCHED" NAMES THAT REPAIR ONLY, AND NO LONGER THE LINE BELOW. D5
                         * (2026-11-17) wrapped the shipping-OFF branch at :1135 in
                         * `RewardPointDiscount::applyTo()` so a discount larger than the basket
                         * can no longer write a negative total there. That is a separate change
                         * with its own reason; this paragraph is about the double-subtraction.
                         * Independent review flagged the bare word "untouched" as reading false
                         * against the line directly beneath it.
                         *
                         * THIS ON-BRANCH IS NOW NON-NEGATIVE BY IMPORT, which is worth knowing
                         * because nothing here enforces it: `$final_sub_total_price` carries the
                         * reward discount already applied by processRewardPoints(), and THAT
                         * subtraction is itself capped as of D5 (PaymentController:2665). So this
                         * line's floor lives in another file.
                         */
                        $order->final_price = $final_sub_total_price;
                    } else {
                        /* GAP-1394: the reward discount is taken off `final_price` and recorded in NO order
                           component -- `orders.reward_discount` is written by nothing in `app/`. So the total
                           owed for the BASKET is this arm's pre-discount figure, and `product_price` must come
                           from that or the stored merchandise (and the vendored reward accrual that reads it)
                           shrinks by the discount. See OrderPriceComponents' docblock. */
                        $basketTotalOwed = $final_price;
                        $order->final_price = RewardPointDiscount::applyTo($final_price, $saveRewardPrice);
                    }
                } else {
                    if ($planShippingMethod == "on") {
                        $order->final_price = $final_sub_total_price;
                    } else {
                        $order->final_price = $final_price - $coupon_price;
                    }
                }
            }
            event(new AddAdditionalFields($order,$request->all(),$store));
            /*
             * GAP-143 (a) / owner ruling 2026-12-03 §1 Q2 -- `orders.product_price` IS THE NET
             * MERCHANDISE, AND IT IS DERIVED HERE SO THE ROW RECONCILES BY IDENTITY.
             *
             * `net_base` APPROVED: *"product_price = net merchandise value before separately recorded tax
             * ... final_price MUST reconcile against the correctly defined components."* This writer's
             * four components come from a different mixture of the cart payload, the shipping quote and
             * apply_coupon() than every other writer's, so a `product_price` sourced separately would
             * reconcile only when five figures agreed. `OrderPriceComponents::productPriceFor()` is
             * `final_price - tax_price - delivery_price + coupon_price` -- OrderTotalReconciler's own
             * identity rearranged -- so it cannot move a charge and cannot fail to add up. With no
             * discount recorded it IS the net merchandise exactly; with one it is the net after the
             * discount plus the recorded discount, which that class's docblock states and prices.
             *
             * AFTER the `final_price` branches and after AddAdditionalFields, deliberately: a listener
             * holds `$order` by handle and anything it changes about the total has to be reflected here.
             */
            $order->product_price = \App\Support\Commerce\OrderPriceComponents::productPriceFor(
                $basketTotalOwed ?? $order->final_price,
                $order->tax_price, $order->delivery_price, $order->coupon_price
            );
            $order->payment_comment = !empty($requests_data['payment_comment']) ? $requests_data['payment_comment'] : '';
            $order->payment_type = $requests_data['payment_type'];
            /*
             * DERIVED, not asserted. This was the literal `'Paid'`. Unlike the five pure returns
             * there IS a gateway answer behind it here -- this handler made the capture -- and
             * that answer was recorded through PaymentVerificationService immediately after the
             * sale, so this call consumes a real verification rather than inventing one. The
             * status it yields today is the same 'Paid'; what changes is that it is now
             * attributable, and that enforcing NMI later is a one-line change in that service.
             */
            $order->payment_status = $this->gatewayReturnPaymentStatus(
                $requests_data['payment_type'] ?? 'nmi',
                $order->final_price,
                __METHOD__,
                $this->checkoutNonceOf($requests_data)
            );
            $order->delivery_id = \App\Support\Shipping\OrderShippingMethod::idForStore($requests_data['method_id'] ?? 0, $store->id ?? 0, 'NMIPayController'); // P04-RET-01: the posted method_id, judged against the store this order is written for. Twelve writers stored it unvalidated, so an order could record another tenant's shipping method -- CarrierPerformance's header measured it and F263 closed only the quote paths. OrderShippingMethodOwnershipTest.
            $order->delivery_comment = !empty($requests_data['delivery_comment']) ? $requests_data['delivery_comment'] : '';
            if (module_is_active('PreOrder') && \Auth::guard('customers')->user() && isset($requests_data['order_type']) && $requests_data['order_type'] == 'pre_order') {
                $order->delivered_status = 8;
            }else{
                $order->delivered_status = 0;
            }
            $order->reward_points = SetNumber($product_reward_point);
            $order->additional_note = $request->additional_note;
            $order->store_id = $store->id;
            $order->save();
            /* F237: phase two of the two-phase attribution -- point this request's
               movements at the order that now exists.
               NO TRANSACTION ON THIS PATH, stated because the first version of this comment
               claimed one and independent review found it false: this handler opens none, so
               the order is already committed when this runs. A crash in between therefore
               leaves the row unattributed, which reads UNKNOWN and makes the cancellation
               restore -- the safe direction, and the behaviour that held before F237. Adding
               a transaction here is a separate change, not part of F237. */
            $this->attributeStockEvidenceTo($order);
            // add in  Order table end
            if (module_is_active('CheckoutAttachment')) {
                \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachment($order, $slug , $request);
            }
            // Utility::paymentWebhook($order);

            // P1-ORD-15: the posted values are IDS and this looked the city up by NAME. One resolver,
            // which also keeps a posted NAME out of cities.state_id / country_id (foreign keys).
            $billing_city_id = \App\Services\BillingGeography::resolveCityId(
                $billing['billing_city'] ?? null,
                $billing['billing_state'] ?? null,
                $billing['billing_country'] ?? null
            );

            // P1-ORD-15: the posted values are IDS and this looked the city up by NAME. One resolver,
            // which also keeps a posted NAME out of cities.state_id / country_id (foreign keys).
            $delivery_city_id = \App\Services\BillingGeography::resolveCityId(
                $billing['delivery_city'] ?? null,
                $billing['delivery_state'] ?? null,
                $billing['delivery_country'] ?? null
            );

            $OrderBillingDetail = new OrderBillingDetail();
            $OrderBillingDetail->order_id = $order->id;
            $OrderBillingDetail->product_order_id = $order->product_order_id;
            $OrderBillingDetail->first_name = !empty($billing['firstname']) ? $billing['firstname'] : '';
            $OrderBillingDetail->last_name = !empty($billing['lastname']) ? $billing['lastname'] : '';
            $OrderBillingDetail->email = !empty($billing['email']) ? $billing['email'] : '';
            $OrderBillingDetail->telephone = !empty($billing['billing_user_telephone']) ? $billing['billing_user_telephone'] : '';
            $OrderBillingDetail->address = !empty($billing['billing_address']) ? $billing['billing_address'] : '';
            $OrderBillingDetail->postcode = !empty($billing['billing_postecode']) ? $billing['billing_postecode'] : '';
            $OrderBillingDetail->country = !empty($billing['billing_country']) ? $billing['billing_country'] : '';
            $OrderBillingDetail->state = !empty($billing['billing_state']) ? $billing['billing_state'] : '';
            $OrderBillingDetail->city = $billing_city_id;
            
            $OrderBillingDetail->delivery_address = !empty($billing['delivery_address']) ? $billing['delivery_address'] : '';
            $OrderBillingDetail->delivery_city = $delivery_city_id;
            $OrderBillingDetail->delivery_postcode = !empty($billing['delivery_postcode']) ? $billing['delivery_postcode'] : '';
            $OrderBillingDetail->delivery_country = !empty($billing['delivery_country']) ? $billing['delivery_country'] : '';
            $OrderBillingDetail->delivery_state = !empty($billing['delivery_state']) ? $billing['delivery_state'] : '';
            $OrderBillingDetail->save();

            // add in Order Coupon Detail table start
            if (!empty($requests_data['coupon_info'])) {
                $coupon_data = $requests_data['coupon_info'];
                $Coupon = !empty($coupon_data['coupon_id'])
                    ? Coupon::where('id', $coupon_data['coupon_id'])->where('store_id', $store->id)->first()
                    : null; // GAP-410: store-scoped; see PaymentService::getProductStatus()'s GAP-413 note.
                if($Coupon) {
                    // coupon stock decrease end

                    // Order Coupon history
                    $OrderCouponDetail = new OrderCouponDetail();
                    $OrderCouponDetail->order_id = $order->id;
                    $OrderCouponDetail->product_order_id = $order->product_order_id;
                    $OrderCouponDetail->coupon_id = $Coupon?->id;
                    $OrderCouponDetail->coupon_name = $Coupon->coupon_name ?? '-';
                    $OrderCouponDetail->coupon_code = $Coupon->coupon_code ?? '-';
                    $OrderCouponDetail->coupon_discount_type = $Coupon->coupon_type ?? 'percentage';
                    $OrderCouponDetail->coupon_discount_number = SetNumber($Coupon->discount_amount ?? 0);
                    $OrderCouponDetail->coupon_discount_amount = \App\Support\Commerce\RecordedRedemptionAmount::forLegacyDiscountColumn($coupon_data['coupon_discount_amount'] ?? 0); // GAP-410: reachable with a partial `coupon_info` now that a foreign id resolves to null.
                    /* `PRICE-007` residual, owner ruling 2026-12-13: the server's figure wherever this
                       handler established one, and 0.00 -- the value the honest paths already store -- where
                       it did not. The fallback this replaced read `coupon_info.coupon_final_amount`, which
                       `apply_coupon()` publishes as a HARD-WIRED 0.00 (measured) and the caller supplies on
                       the no-stored-state branches. {@see \App\Support\Commerce\RecordedCouponTotal} */
                    $OrderCouponDetail->coupon_final_amount = \App\Support\Commerce\RecordedCouponTotal::fromServerFigure(
                        $ssCouponFinalAmount ?? null
                    );
                    /* `GAP-1401` / `P01-C2`: the money this handler really took off, when it derived it
                       itself. `isset` and not `?? 0`: NULL means "not established" and leaves every
                       existing figure alone, and the two writers whose `$coupon_price` can come from
                       request input never set this variable at all -- see
                       {@see \App\Support\Commerce\AppliedCouponDiscount}. */
                    $OrderCouponDetail->applied_discount_amount = isset($ssAppliedCouponDiscount)
                        ? max(0.0, (float) $ssAppliedCouponDiscount)
                        : null;
                    
                    /* GAP-410: no resolved coupon, no record. The row used to be written with the
                       REQUEST's `coupon_id` even when nothing resolved in this store. */
                    if ($Coupon) {
                        $OrderCouponDetail->save();
                    }

                    // Coupon history
                    $UserCoupon = new UserCoupon();
                    $UserCoupon->user_id = !empty($request->customer_id) ? $request->customer_id : null;
                    $UserCoupon->coupon_id = $Coupon?->id;
                    /* `P01-C2`: the money the server really gave away, when this handler derived it
                       itself -- the same figure as the `order_coupon_details` writer beside this one, for
                       the reasons in {@see \App\Support\Commerce\AppliedCouponDiscount}. The fallback is
                       what this line said before, so a path that establishes nothing keeps its own figure.
                       `max(0.0, ...)` for the reason `capFor()` floors its own answer: a negative is not a
                       discount. */
                    $UserCoupon->amount = \App\Support\Commerce\RecordedRedemptionAmount::forHistoryRow(
                        $ssAppliedCouponDiscount ?? null,
                        $coupon_data['coupon_discount_amount'] ?? 0
                    );
                    $UserCoupon->order_id = $order->id;
                    $UserCoupon->date_used = now();
                    
                    /* GAP-410: no resolved coupon, no redemption. Gated EXPLICITLY rather than relying on
                       an enclosing test -- at the relay sites there was none, and the store predicate turned a
                       latent `$Coupon->id`-on-null into a live 500 by making null reachable for the first time. */
                    if ($Coupon) {
                        $UserCoupon->save();
                    }
                }


                $CURRENCY = Utility::GetValueByName('CURRENCY');
                $CURRENCY_NAME = Utility::GetValueByName('CURRENCY_NAME');
                /* `P01-C2`: ONE DEFINITION OF WHICH FIGURE CARRIES THE `%`, and the figures come from the
                   columns that hold them. This read `'-' . $coupon_data['coupon_discount_amount']` and
                   appended `'%'` for every type but `flat` -- so `fixed product discount` printed a per-item
                   CURRENCY amount as a percentage, and on `apply_coupon()`'s free-shipping arm, which
                   overwrites that key with the cart's allocated MONEY, a 10% coupon printed "-22%".
                   {@see \App\Support\Commerce\PrintedCouponFigures} holds the decision for all twenty-one
                   copies of it; the configured value comes from the store-scoped coupon row this handler
                   already resolved, never from the request. */
                $discount_string = \App\Support\Commerce\PrintedCouponFigures::discountString(
                    $coupon_data['coupon_discount_type'] ?? null,
                    $Coupon->discount_amount ?? ($coupon_data['coupon_discount_number'] ?? 0),
                    $ssAppliedCouponDiscount ?? ($coupon_data['coupon_discount_amount'] ?? 0),
                    (string) $CURRENCY,
                );

                $discount_string .= ' ' . __('for all products');
                $order_array['coupon']['code'] = $coupon_data['coupon_code'] ?? null;
                $order_array['coupon']['discount_string'] = $discount_string ?? null;
                $order_array['coupon']['price'] = SetNumber($coupon_data['coupon_final_amount'] ?? 0.00);
            } elseif (!empty($requests_data['cartlist']['coupon_code'])) {
                /* `GAP-410` R1: the enclosing `elseif` tests `coupon_code`, the SIBLING key, so this read
                   was `Undefined array key "coupon_info"` -- on the relay a 500 AFTER `$order->save()`
                   and after the billing row, i.e. order and stock written with no response. The origin
                   site in `PaymentService` got this guard from `P4-F064`; it was never carried here. */
                $coupon_data = $requests_data['cartlist']['coupon_info'] ?? null;
                $coupon_data = is_object($coupon_data) ? (array) $coupon_data : $coupon_data;
                $Coupon = !empty($coupon_data['coupon_id'])
                    ? Coupon::where('id', $coupon_data['coupon_id'])->where('store_id', $store->id)->first()
                    : null; // GAP-410: store-scoped; see PaymentService::getProductStatus()'s GAP-413 note.
                // coupon stock decrease end
                if($Coupon) {
                    // Order Coupon history
                    $OrderCouponDetail = new OrderCouponDetail();
                    $OrderCouponDetail->order_id = $order->id;
                    $OrderCouponDetail->product_order_id = $order->product_order_id;
                    $OrderCouponDetail->coupon_id = $Coupon?->id;
                    $OrderCouponDetail->coupon_name = $Coupon->coupon_name ?? '-';
                    $OrderCouponDetail->coupon_code = $Coupon->coupon_code ?? '-';
                    $OrderCouponDetail->coupon_discount_type = $Coupon->coupon_type ?? 'percentage';
                    $OrderCouponDetail->coupon_discount_number = SetNumber($Coupon->discount_amount ?? 0);
                    $OrderCouponDetail->coupon_discount_amount = \App\Support\Commerce\RecordedRedemptionAmount::forLegacyDiscountColumn($coupon_data['coupon_discount_amount'] ?? 0); // GAP-410: reachable with a partial `coupon_info` now that a foreign id resolves to null.
                    /* `PRICE-007` residual, owner ruling 2026-12-13: the server's figure wherever this
                       handler established one, and 0.00 -- the value the honest paths already store -- where
                       it did not. The fallback this replaced read `coupon_info.coupon_final_amount`, which
                       `apply_coupon()` publishes as a HARD-WIRED 0.00 (measured) and the caller supplies on
                       the no-stored-state branches. {@see \App\Support\Commerce\RecordedCouponTotal} */
                    $OrderCouponDetail->coupon_final_amount = \App\Support\Commerce\RecordedCouponTotal::fromServerFigure(
                        $ssCouponFinalAmount ?? null
                    );
                    /* `GAP-1401` / `P01-C2`: the money this handler really took off, when it derived it
                       itself. `isset` and not `?? 0`: NULL means "not established" and leaves every
                       existing figure alone, and the two writers whose `$coupon_price` can come from
                       request input never set this variable at all -- see
                       {@see \App\Support\Commerce\AppliedCouponDiscount}. */
                    $OrderCouponDetail->applied_discount_amount = isset($ssAppliedCouponDiscount)
                        ? max(0.0, (float) $ssAppliedCouponDiscount)
                        : null;
                    
                    /* GAP-410: no resolved coupon, no record. The row used to be written with the
                       REQUEST's `coupon_id` even when nothing resolved in this store. */
                    if ($Coupon) {
                        $OrderCouponDetail->save();
                    }

                    // Coupon history
                    $UserCoupon = new UserCoupon();
                    $UserCoupon->user_id = !empty($request->customer_id) ? $request->customer_id : null;
                    $UserCoupon->coupon_id = $Coupon?->id;
                    /* `P01-C2`: the money the server really gave away, when this handler derived it
                       itself -- the same figure as the `order_coupon_details` writer beside this one, for
                       the reasons in {@see \App\Support\Commerce\AppliedCouponDiscount}. The fallback is
                       what this line said before, so a path that establishes nothing keeps its own figure.
                       `max(0.0, ...)` for the reason `capFor()` floors its own answer: a negative is not a
                       discount. */
                    $UserCoupon->amount = \App\Support\Commerce\RecordedRedemptionAmount::forHistoryRow(
                        $ssAppliedCouponDiscount ?? null,
                        $coupon_data['coupon_discount_amount'] ?? 0
                    );
                    $UserCoupon->order_id = $order->id;
                    $UserCoupon->date_used = now();
                    
                    /* GAP-410: no resolved coupon, no redemption. Gated EXPLICITLY rather than relying on
                       an enclosing test -- at the relay sites there was none, and the store predicate turned a
                       latent `$Coupon->id`-on-null into a live 500 by making null reachable for the first time. */
                    if ($Coupon) {
                        $UserCoupon->save();
                    }
                }


                $CURRENCY = Utility::GetValueByName('CURRENCY');
                $CURRENCY_NAME = Utility::GetValueByName('CURRENCY_NAME');
                /* `P01-C2`: ONE DEFINITION OF WHICH FIGURE CARRIES THE `%`, and the figures come from the
                   columns that hold them. This read `'-' . $coupon_data['coupon_discount_amount']` and
                   appended `'%'` for every type but `flat` -- so `fixed product discount` printed a per-item
                   CURRENCY amount as a percentage, and on `apply_coupon()`'s free-shipping arm, which
                   overwrites that key with the cart's allocated MONEY, a 10% coupon printed "-22%".
                   {@see \App\Support\Commerce\PrintedCouponFigures} holds the decision for all twenty-one
                   copies of it; the configured value comes from the store-scoped coupon row this handler
                   already resolved, never from the request. */
                $discount_string = \App\Support\Commerce\PrintedCouponFigures::discountString(
                    $coupon_data['coupon_discount_type'] ?? null,
                    $Coupon->discount_amount ?? ($coupon_data['coupon_discount_number'] ?? 0),
                    $ssAppliedCouponDiscount ?? ($coupon_data['coupon_discount_amount'] ?? 0),
                    (string) $CURRENCY,
                );

                $discount_string .= ' ' . __('for all products');
                $order_array['coupon']['code'] = $coupon_data['coupon_code'] ?? null;
                $order_array['coupon']['discount_string'] = $discount_string ?? null;
                $order_array['coupon']['price'] = SetNumber($coupon_data['coupon_final_amount'] ?? 0.00);
            }
            // add in Order Coupon Detail table end
            /*
             * `!empty()` rather than a bare read. Same family as the `out_of_stock_threshold` /
             * `notification` sweep: a raw array index with no default, where a state that does
             * not carry the key raises "Undefined array key" -- which Laravel promotes to an
             * ErrorException -- AFTER `$order->save()` has committed. Behaviour is identical for
             * every value the cart reader actually produces (it writes `$tax_id ?? null`).
             */
            if(!empty($response['tax_id'])){
                $taxes = TaxMethod::where('tax_id',$response['tax_id'])->where('store_id', $store->id)->orderBy('priority', 'asc')->get();
                $other_info = is_string($requests_data['billing_info']) ? (array) json_decode($requests_data['billing_info']) : $requests_data['billing_info'];
                $country = !empty($other_info->delivery_country) ? $other_info->delivery_country :$other_info['delivery_country'];
                $state_id = !empty($other_info->delivery_state) ? $other_info->delivery_state : $other_info['delivery_state'];
                $city_id = !empty($other_info->delivery_city) ? $other_info->delivery_city : $other_info['delivery_city'];
                foreach ($taxes as $tax) {
                    $countryMatch = (!$tax->country_id || $country == $tax->country_id);
                    $stateMatch = (!$tax->state_id || $state_id == $tax->state_id);
                    $cityMatch = (!$tax->city_id || $city_id == $tax->city_id);

                    if ($countryMatch && $stateMatch && $cityMatch) {
                        $OrderTaxDetail = new OrderTaxDetail();
                        $OrderTaxDetail->order_id = $order->id;
                        $OrderTaxDetail->product_order_id = $order->product_order_id;
                        $OrderTaxDetail->tax_id = $response['tax_id'];
                        $OrderTaxDetail->tax_name = $tax->name;
                        $OrderTaxDetail->tax_discount_amount = $tax->tax_rate;
                        $OrderTaxDetail->tax_final_amount = $requests_data['tax_price'];
                        
                        $OrderTaxDetail->save();
                    }
                }
            }
            //activity log
            ActivityLog::order_entry(['customer_id'=>$order->customer_id ,
            'order_id'=> $order->product_order_id ,
            'order_date' => $order->order_date ,
            'products' =>$order->product_id,
            'final_price' =>$order->final_price,
            'payment_type' =>$order->payment_type,
            'store_id'=>$order->store_id]);
            $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

            //Order Mail
            //$order_email = !empty($other_info->email) ? $other_info->email : '';
            $order_email = $OrderBillingDetail->email ?? (!empty($other_info->email) ? $other_info->email : '');
            $owner=User::find($store->created_by);
            $owner_email=$owner->email;
            $order_id    = Crypt::encrypt($order->id);

            if (module_is_active('PreOrder') && \Auth::guard('customers')->user() && isset($requests_data['order_type']) && $requests_data['order_type'] == 'pre_order') {
                \Workdo\PreOrder\app\Models\PreOrderHistory::PreOrderHistory($order, $store, $request, $order_email);
            } else {
                try
                {
                    $dArr = [
                    'order_id' => $order->product_order_id,
                    ];

                    // Send Email
                    $resp = Utility::sendEmailTemplate('Order Created', $order_email, $dArr, $owner,$store, $order_id);
                    $resp1=Utility::sendEmailTemplate('Order Created For Owner', $owner_email, $dArr,$owner, $store, $order_id);
                }
                catch(\Exception $e)
                {
                    $smtp_error = __('E-Mail has been not sent due to SMTP configuration');
                }
            }

            foreach ($products as $product) {
                $product_data = Product::find($product['product_id']);

                if ($product_data) {
                    if ($product_data->variant_product == 0) {
                        if ($product_data->track_stock == 1) {
                            OrderNote::order_note_data([
                                'customer_id' => !empty($request->customer_id) ? $request->customer_id : '0',
                                'order_id' => $order->id,
                                'product_name' => !empty($product_data->name)?$product_data->name: '',
                                'variant_product' => $product_data->variant_product,
                                'product_stock' => !empty($product_data->product_stock) ? $product_data->product_stock : '',
                                'status' => 'Stock Manage',
                                'store_id' => $order->store_id,
                            ]);
                        }
                    } else {
                        /*
                         * F89. THE FOURTH POST-CHARGE CRASH, and the same family as the three the
                         * `!empty()` sweep eighty lines up already fixed -- a different spelling,
                         * which is why that sweep missed it.
                         *
                         * `$products` here is `storedCheckoutCartList()`, i.e.
                         * `json_decode(json_encode($cartlist), true)` (GuardsGatewayReturn:600) --
                         * an ARRAY. The sibling line in this very loop reads it correctly as
                         * `$product['product_id']`; this one used `$product->variant_id`, object
                         * syntax on an array, which yields null and raises a warning that Laravel
                         * promotes to an ErrorException. `ProductVariant::find(null)` is then null
                         * and `$variant_data->variation_option` raises again.
                         *
                         * It lands AFTER `chargeSale()` has captured and AFTER `$order->save()`
                         * has committed, so the shopper is debited, the order exists, and they get
                         * a stack trace instead of the thank-you page -- no
                         * `OrderCompleteBinding::remember`, no reward-points event. Reproduced as
                         * HTTP 500 with the capture recorded.
                         *
                         * Reached only when the PRODUCT's `variant_product` is not 0, which no
                         * fixture in this file's suite had: `productIn()` hardcodes 0. Found by
                         * the E14 payment-callback review, not by the suite.
                         *
                         * A null `$variant_data` now skips the note rather than crashing, and the
                         * NULL GUARD IS LOAD-BEARING -- not merely defensive. An earlier version of
                         * this comment claimed the stock loop above "already refuses a line whose
                         * variant row is missing", so a null here could only mean the row vanished
                         * mid-request. That was WRONG, and an independent review of this very fix
                         * caught it. The refusal at `:751` sits inside TWO gates: `stock_management
                         * == 'on'` (`:712`) and `!empty($variant_id) && $variant_id != 0` (`:714`).
                         * So a null reaches here in two ordinary production states -- a store that
                         * has not turned stock management on (the whole block is skipped, nothing
                         * is ever variant-checked), and a variant product whose cart line carries
                         * `variant_id = 0` (it takes the product branch at `:872`, then
                         * `find(0)` is null). Skipping the note is still the right outcome; the
                         * reason it is needed is different and worse than first recorded.
                         *
                         * Every other read in this block is already `!empty()`.
                         *
                         * ONE HONEST LIMIT ON THE TEST, which is a different statement from the
                         * paragraph above: only the ACCESSOR is proven by it. Reverting
                         * `['variant_id']` to `->variant_id` fails the new case; reverting the
                         * `?? ''` guard alone does not, because that fixture's variant row exists.
                         * The guard covers the two states named above, and no case here drives
                         * either of them.
                         *
                         * THE SIBLING WRITERS ARE NOT AFFECTED, and the reason is worth recording
                         * because a bare grep says otherwise: CinetPay, Easebuzz, AuthorizeNet,
                         * Khalti, PaiementPro, PayU, PaymentController, PaymentService and
                         * Api\ApiController all read `$product->variant_id` in the same kind of
                         * loop -- ten sites, all checked. Their baskets are stdClass lines on both
                         * the authenticated branch (`(array) $cartlist_response->getData()->data`,
                         * a SHALLOW cast, so `product_list` stays an array of stdClass) and the
                         * guest branch (`(array) json_decode(json_encode(Cart::cart_list_cookie(...)))->data`
                         * -- a different expression, same conclusion). Object syntax is correct for
                         * every one of them. Note that `AuthorizeNetPaymnetController:391` DOES
                         * call `storedCheckoutCartList()`, but only for its pre-charge guards; its
                         * loop basket is still the object one. So this handler is the only one that
                         * took the array-returning reader for the LOOP itself, and this was a line
                         * that migration missed. A one-file regression, not a shared defect class
                         * -- but see F99 at the four `(object) $product` casts above: the same
                         * migration missed four more sites in this same file, and those land before
                         * the order row exists.
                         */
                        $variant_data = ProductVariant::find($product['variant_id'] ?? null);
                        $variationOptions = explode(',', (string) ($variant_data->variation_option ?? ''));
                        $option = in_array('manage_stock', $variationOptions);
                        if ($option == true) {
                            OrderNote::order_note_data([
                                'customer_id' => !empty($request->customer_id) ? $request->customer_id : '0',
                                'order_id' => !empty($order->id) ? $order->id : '',
                                'product_name' => !empty($product_data->name)?$product_data->name: '',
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
                'customer_id' => !empty($request->customer_id) ? $request->customer_id : '0',
                'order_id' => $order->id,
                'product_order_id' => $order->product_order_id,
                'delivery_status' => 'Pending',
                'status' => 'Order Created',
                'store_id' => $order->store_id
            ]);

            try{
                $msg = __("Hello, Welcome to $store->name .Hi,your order id is $order->product_order_id, Thank you for Shopping We received your purchase request, we'll be in touch shortly!. ") ;
                $mess = Utility::SendMsgs('Order Created',$OrderBillingDetail->telephone, $msg);
            } catch(\Exception $e)
            {
                $smtp_error = __('Invalid OAuth access token - Cannot parse access token');
            }
            if(auth('customers')->user() && module_is_active('ProductAffiliate'))
            {
                Utility::affiliateTransaction($order);
            }
            // add in Order Tax Detail table end
            if (!empty($order) && !empty($OrderBillingDetail)) {

                // $order_array['order_id'] = $order->id;
                // $cart_array = [];
                // $cart_json = json_encode($cart_array);
                // Cookie::queue('cart', $cart_json, 1440);
                $cart = Cookie::get('cart');
                $cart = Cart::forGuestCookie($cart)->delete();
                if (auth('customers')->user()) {
                    event(new AddRewardClubPoint($requests_data,$order,$slug));
                }
                // P1-ORD-13: the thank-you page resolves the PRIMARY KEY this session placed, because
                // `product_order_id` is a bare timestamp two same-second orders in one store share --
                // the number alone showed one buyer the other's order, and after P1-ORD-08 refused both.
                \App\Services\OrderCompleteBinding::remember($order->id);
                return redirect()->route('order.complete', $slug)->with('data', $order->product_order_id);
            } else {
                return $this->error(['message' => __('Somthing went wrong.')]);
            }
        } else {
            /*
             * THE CARD WAS DECLINED, OR THE REQUEST NEVER GOT AN ANSWER -- so no money moved and
             * the checkout must survive. The state was consumed before the charge to stop a
             * replay reaching the gateway twice; it goes back here, because a shopper who
             * mistyped a CVV or hit an NMI outage has to be able to try again. Without this they
             * met "We could not confirm your checkout details. ... please contact the store" on
             * their second attempt, which is a dead checkout for an entirely ordinary event.
             *
             * `chargeSale()` returns [] when the request itself failed, so that case lands here
             * too and is restored the same way.
             */
            \Session::put(self::CHECKOUT_STATE_KEY, $requests_data);
            /*
             * P1-PAY-02. The claim goes back with the state, and it HAS to: the state carries the
             * same checkout_nonce, so without this the restored checkout meets "This payment has
             * already been recorded against an order" on the retry -- for an order that was never
             * written and money that never moved. Safe on this branch and only on this branch:
             * chargeSale returned a decline or nothing at all, so there is no capture to replay.
             */
            $this->releaseGatewayReturnClaim($request, 'nmi', $requests_data);

            return redirect()->back()->with(
                'error',
                __($parsedResponse['responsetext'] ?? 'The payment could not be completed. Please try again.')
            );
        }
    }
}
