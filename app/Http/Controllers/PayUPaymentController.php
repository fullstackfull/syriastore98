<?php

namespace App\Http\Controllers;

use App\Events\AddAdditionalFields;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Order;
use App\Models\PlanUserCoupon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use App\Models\PlanCoupon;
use Illuminate\Http\Request;
use App\Models\PlanOrder;
use App\Models\Utility;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Cache;
use App\Traits\ApiResponser;
use Illuminate\Support\Facades\Cookie;
use App\Http\Controllers\Concerns\GuardsPlanActivation;
use App\Http\Controllers\Concerns\GuardsGatewayReturn;
use App\Support\Money\RewardPointDiscount;

class PayUPaymentController extends Controller
{
    use GuardsPlanActivation;
    use GuardsGatewayReturn;

    /*
     * D-21 / S32. The three raw read-modify-write stock decrements in this handler now go through
     * the shared trait, which performs the same subtraction as one atomic conditional UPDATE and
     * RECORDS it so `restoreStockDecrements()` can give it back on an in-loop exit.
     *
     * WHAT IT DOES NOT DO. It does not close the unverified decrement. The inventory in
     * `docs/development/phase-2/D-21-STOCK-WRITER-INVENTORY.md` measured the ordering on this
     * path: the stock is taken hundreds of lines BEFORE the payment status is resolved, and the
     * decrement is conditioned on nothing. Closing that needs E13's durable stock evidence, which
     * is BLOCKED. This bounds the damage; it does not remove it.
     */
    use \App\Http\Controllers\Concerns\AppliesCartStockChanges;
    use \App\Http\Controllers\Concerns\ResolvesPartialPaymentDeposit;
    /* P1-ORD-02: a pending balance is flipped to paid only for the customer who owes it. */
    use \App\Http\Controllers\Concerns\ResolvesPendingPartialPayment;
    use ApiResponser;

    public function planPayWithPayU(Request $request)
    {
        $this->assertPlanActivationEnabled('payu');

        $user = Auth::user();
        $payment_setting = getSuperAdminAllSetting();
        $currency = isset($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'USD';
        $planID = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);
        $plan = Plan::find($planID);

        // Always generate a new unique order ID
        $orderID = strtoupper(str_replace('.', '', uniqid('', true)));

        if ($plan) {
            try {
                $price = $plan->price;
                if (!empty($request->coupon)) {
                    $coupons = PlanCoupon::where('code', $request->coupon)->where('is_active', '1')->first();
                    if ($coupons) {
                        $coupon_code = $coupons->code;
                        $usedCoupun = $coupons->used_coupon();
                        if ($coupons->limit <= $usedCoupun) {
                            return redirect()->back()->with('error', __('This coupon code has expired.'));
                        } else {
                            $discount_value = ($plan->price / 100) * $coupons->discount;
                            $price = $price - $discount_value;
                            if ($price < -0.005) {
                                $price = $plan->price;
                            }
                            $coupon_id = $coupons->id;
                        }
                    } else {
                        return redirect()->back()->with('error', __('This coupon code is invalid or has expired.'));
                    }
                }

                $merchant_key = isset($payment_setting['payu_merchant_key']) ? $payment_setting['payu_merchant_key'] : '';
                $salt_key = isset($payment_setting['payu_salt_key']) ? $payment_setting['payu_salt_key'] : '';
                $payu_mode = isset($payment_setting['payu_mode']) ? $payment_setting['payu_mode'] : '';
                $plan_id = $plan->id;
                $pay_id = $orderID . '777';


                $pay = [
                    'key' => $merchant_key,
                    'mode' => $payu_mode,
                    'salt' => $salt_key,
                    'txnid' => $orderID,
                    'amount' => $price,
                    'firstname' => $user->name,
                    'email' => $user->email,
                    'surl' => route('plan.payu.status', ['plan_id' => $plan_id, 'data' => Crypt::encrypt(['status' => 'true', 'order_id' => $pay_id])]),
                    'furl' => route('plan.payu.status', ['plan_id' => $plan_id, 'data' => Crypt::encrypt(['status' => 'false', 'order_id' => $pay_id])]),
                    'productinfo' => 'WorkDo',
                    'service_provider' => 'payu_paisa',
                    'coupon_code' => isset($request->coupon)? $request->coupon :  '',
                ];

                // Session::put('order_id', $orderID);
                Session::put('\'' . $pay_id . '\'', $pay);
                return redirect()->to(route('payu.pay', ['pay' => Crypt::encrypt($pay_id)]));
            } catch (\Exception $e) {
                return redirect()->route('plan.index')->with('error', __($e->getMessage()));
            }
        } else {
            return redirect()->route('plan.index')->with('error', __('Plan is deleted.'));
        }
    }

    public function planGetPayUStatus(Request $request, $plan_id)
    {
        // FAIL CLOSED FIRST. The gate below is `$data['status'] == 'true'`, read from a blob
        // this server sealed at checkout start -- and plans/payu_request.blade.php:14 renders
        // that surl into a hidden input in the caller's own browser, so they hold it before
        // paying. PayU's reverse hash is never recomputed here (generateHash is outbound-only).
        // See config/payments.php.
        $this->assertPlanActivationEnabled('payu', $plan_id);

        $data = Crypt::decrypt($request->data);
        $orderID = $data['order_id'];
        Session::forget($data['order_id']);
        $session = (object) Session::get('\'' . $orderID . '\'');
        $user = Auth::user();
        $plan = Plan::find($plan_id);
        $payment_setting = getSuperAdminAllSetting();
        $currency = isset($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'INR';

        if ($plan) {
            try {
                if (isset($data['status']) && $data['status'] == 'true') {
                    $order = new PlanOrder();
                    $order->order_id = $orderID;
                    $order->name = $user->name;
                    $order->card_number = '';
                    $order->card_exp_month = '';
                    $order->card_exp_year = '';
                    $order->plan_name = $plan->name;
                    $order->plan_id = $plan->id;
                    $order->price = !empty($session->amount) ? $session->amount : 0;
                    $order->price_currency = $currency;
                    $order->txn_id = time();
                    $order->payment_type = 'PayU';
                    $order->payment_status = 'Succeeded';
                    $order->txn_id = '';
                    $order->receipt = '';
                    $order->user_id = $user->id;
                    $order->save();


                    if ($session->coupon_code) {
                        $coupons = PlanCoupon::where('code', $session->coupon_code)->where('is_active', '1')->first();
                        if (!empty($coupons)) {
                            $userCoupon = new PlanUserCoupon();
                            $userCoupon->user_id = $user->id;
                            $userCoupon->coupon_id = $coupons->id;
                            $userCoupon->order = $order->order_id;
                            $userCoupon->save();
                            $usedCoupun = $coupons->used_coupon();
                            if ($coupons->limit <= $usedCoupun) {
                                $coupons->is_active = 0;
                                $coupons->save();
                            }
                        }
                    }

                    $assignPlan = $user->assignPlan($plan->id);

                    if ($assignPlan['is_success']) {
                        return redirect()->route('plan.index')->with('success', __('Plan activated Successfully.'));
                    } else {
                        return redirect()->route('plan.index')->with('error', __($assignPlan['error']));
                    }
                } else {
                    return redirect()->route('plan.index')->with('error', __('Transaction has been failed.'));
                }
            } catch (\Exception $exception) {
                return redirect()->route('plan.index')->with('error', $exception->getMessage());
            }
        } else {
            return redirect()->route('plan.index')->with('error', __('Oops something went wrong.'));
        }
    }


    function generateHash($key, $txnid, $amount, $productinfo, $firstname, $email, $salt, $udf1 = '', $udf2 = '', $udf3 = '', $udf4 = '', $udf5 = '')
    {
        $data = $key . '|' . $txnid . '|' . $amount . '|' . $productinfo . '|' . $firstname . '|' . $email . '|' . $udf1 . '|' . $udf2 . '|' . $udf3 . '|' . $udf4 . '|' . $udf5 . '||||||' . $salt;
        return hash('sha512', $data);
    }

    public function pay($pay)
    {
        $pay = (object) Session::get('\'' . Crypt::decrypt($pay) . '\'');
        $pay->action =  ($pay->mode == 'production') ? "https://secure.payu.in/_payment" : "https://test.payu.in/_payment";
        $pay->hash   = $this->generateHash($pay->key, $pay->txnid, $pay->amount, $pay->productinfo, $pay->firstname, $pay->email, $pay->salt);
        return view('plans.payu_request', compact('pay'));
    }

    public function storeGetPayUStatus(Request $request)
    {
        $data = Crypt::decrypt($request->data);
        $orderID = $data['order_id'];
        Session::forget($data['order_id']);
        $session = (object) Session::get('\'' . $orderID . '\'');
        $slug = $session->slug;
        if ($slug) {
            try {
                if (isset($data['status']) && $data['status'] == 'true') {
                    return redirect()->route('store.payment.status',$slug);
                } else {
                    return redirect()->route('checkout', $slug)->with('error', __('Transaction has been failed.'));
                }
            } catch (\Exception $exception) {
                return redirect()->back()->with('error', $exception->getMessage());
            }
        } else {
            return redirect()->back()->with('error', __('Oops something went wrong.'));
        }
    }

    public function getProductStatus(Request $request, $slug)
    {
        $ssOrderWritten = false;

        try {
        $requests_data = (Session::get('request_data'));
        if($requests_data == null)
        {
            $requests_data = $request->all();
        }

        /*
         * P01-D2 -- THE EIGHTH GATEWAY-RETURN WRITER TAKES ITS REPLAY CLAIM.
         *
         * `OrderWriteCensus` measures 16 order write sites in this directory, of which 8 are
         * gateway returns. The other seven call this; THIS FILE IMPORTED THE TRAIT AT :23 AND
         * USED IT AT :29 AND NEVER CALLED IT, so the import protected nothing -- and the
         * previous census credited it as guarded for exactly that reason
         * (`str_contains($source, 'GuardsGatewayReturn')` reads an import, not a call).
         *
         * WHY IT IS ADDED WHILE THE HANDLER IS UNREACHABLE. No route on the current table
         * resolves to this method; the PayU return redirects to `store.payment.status`, i.e.
         * into `PaymentController::getProductStatus`, which already claims (F94). An
         * unreachable unguarded writer becomes a reachable one the moment a route is added, and
         * nothing would announce that -- so the claim goes in now, and
         * `PayuReturnTakesItsReplayClaimTest` pins BOTH facts separately: the claim is taken,
         * and no route resolves here. If a route appears, the second case fails and names it.
         *
         * REMOVAL WAS CONSIDERED AND IS THE OWNER'S, not engineering's: deleting a payment
         * handler is not a conservative act, because an unrouted handler may be one somebody
         * intends to route. The recorded decision is guard it, do not remove it.
         *
         * TAKEN HERE, ABOVE EVERY WRITE AND ABOVE THE `Session::forget()` -- the same position
         * as the seven siblings', so a refusal costs nothing and the state stays available for
         * a genuine retry. PayU supplies no transaction reference
         * (`gatewayTransactionReference()` names only khalti, cinetpay and the multi-rail
         * return), so the claim rests on the stored checkout nonce alone, as it does for
         * authorizenet, easebuzz, nmi and paiementpro. A state carrying no nonce takes the
         * documented fallback and is admitted, which is unchanged behaviour.
         */
        if (! $this->claimGatewayReturn($request, 'payu', $requests_data)) {
            return $this->gatewayReturnReplayRefusal();
        }

        $slug = !empty($requests_data['slug']) ? $requests_data['slug'] : '';
        $store = getStore($slug);

        Session::forget('request_data');
        $customer_id = $requests_data['customer_id'] ?? '';
        /*
         * `GAP-214` / `GAP-203` RESIDUAL, AND IT IS INERT HERE -- WHICH IS WHY IT IS STILL WRITTEN.
         *
         * The reward block below prices from `Customer::find($customer_id)`, the STORED customer,
         * while the order is written for `auth('customers')->id()` when somebody is signed in, and
         * the vendored listener debits the order's customer. That is the defect
         * GuardsGatewayReturn::withdrawRedemptionFromASwitchedPrincipal() closes at the other seven
         * writers.
         *
         * TWO MEASURED REASONS IT CANNOT FIRE AT THIS ONE, stated rather than left to be rediscovered:
         * no route on the booted table resolves to this method (the PayU return redirects to
         * `store.payment.status`, i.e. PaymentController::getProductStatus, which IS guarded), and
         * `$requests_data` above falls back to `$request->all()` when the session holds nothing, so
         * on that branch the "stored" customer and the bag's customer are the same value by
         * construction and nothing can disagree. This handler also never calls
         * `adoptStoredCheckoutState()`, so there is no pinned id for the guard to compare against.
         *
         * IT GOES IN ANYWAY, for the reason this file's own replay-claim docblock already gives:
         * "An unreachable unguarded writer becomes a reachable one the moment a route is added, and
         * nothing would announce that." If it is ever routed it must be given the stored-state guard
         * first, and this call is then already in place.
         */
        $requests_data = $this->withdrawRedemptionFromASwitchedPrincipal($request, 'payu', $requests_data);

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
         * The predicate's TEXT is unchanged but its MEANING is not. The query this replaced filtered
         * `type = 'admin'`, so the `if` below could not fail and `$plan` was always assigned; `ownerOf()` applies
         * no type filter, so for a store owned by the platform operator, a self-demoted merchant or a deleted
         * user `$plan` is UNDEFINED further down and the shipping read throws. See App\Support\Commerce\StorePlan.
         *
         * THE `$plan` GUARD IS DELIBERATELY NOT LANDED IN THIS HANDLER. Owner ruling D-13 / D-18
         * (docs/development/phase-2/PHASE-02-DECISION-REGISTER.md): the `$plan` fix stays suspended wherever
         * stock is decremented before the payment is proven, because landing it would turn a pre-decrement crash
         * into a working unverified decrement. That reasoning was written when the crash was true only of "a
         * broken install"; P4-F014 made it true of every store whose owner is not a plan-holding admin, which is
         * new information for the owner, recorded as GAP-210 with the condition for lifting the suspension.
         * Pinned by Tests\Feature\Commerce\ReturnHandlerPlanInitialiserTest (HELD_BACK).
         *
         * THIS METHOD HAS NO ROUTE AND NO CALLER (the PayU return redirects into PaymentController::getProductStatus), so the question is moot until it is routed.
         */
        $user = \App\Support\Commerce\StorePlan::ownerOf($store);
        if ($user && $user->type == 'admin') {
            $plan = Plan::find($user->plan_id);
        }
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
                 * checkout's state -- which carries no `partial_payment_type` -- let a posted one
                 * survive the merge and divert the return. By then the replay claim is consumed and
                 * the state forgotten, so the shopper's payment stands with no order and no retry.
                 *
                 * AND THE ROW IS CHECKED BEFORE IT IS FLIPPED. ManagePartialPayment() is three statements
                 * of vendored code with no store_id and no customer_id predicate, on a model that is in no
                 * `scoped_models` entry -- so without this a signed-in shopper could mark ANY tenant's
                 * pending balance paid by naming its id. See
                 * App\Http\Controllers\Concerns\ResolvesPendingPartialPayment.
                 *
                 * WHAT THIS GUARD DOES NOT ANSWER, stated so the next reader is not misled: it proves the
                 * balance is THIS customer's and still owed. It does NOT prove it was PAID. On this
                 * handler the settle branch returns before any provider verification, so a customer can
                 * still mark their OWN balance settled without a charge. That is pre-existing and is
                 * recorded as its own item -- see docs/security/P01-ORD-02-PARTIAL-PAYMENT-TOTAL-SOURCE.md
                 * section 5.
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
                        return $this->error(['message' => 'This coupon has expired.']);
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
                'PayUPaymentController::getProductStatus'
            );
        }
        if (!auth('customers')->user()) {
            $rules = [
                'billing_info' => 'required',
                'payment_type' => 'required',
                //'delivery_id' => 'required',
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
        // cart list api
        if (!auth('customers')->user()) {
            $response = Cart::cart_list_cookie($requests_data,$store->id ?? '');

            $response = json_decode(json_encode($response));
            $cartlist = (array)$response->data;
            if (empty($cartlist['product_list'])) {
                /*
                 * GAP-280 (A). AN EMPTY BASKET IS NOT ALWAYS AN EMPTY CART, AND "Cart is empty." IS THEN A
                 * FALSE SENTENCE ABOUT A BASKET THE SHOPPER CAN SEE A LINE IN. The readers now EXCLUDE a line
                 * whose product provably belongs to another store, so a basket every line of which is foreign
                 * arrives here empty. GuardsGatewayReturn::emptyBasketForeignRefusal() carries the argument;
                 * the rows are asked directly because the priced basket no longer holds the evidence.
                 *
                 * BOUNDED BY THE `empty()` ABOVE, which is the ruling itself: a MIXED basket keeps its own
                 * lines, is priced for them and must COMPLETE, so it never reaches this branch.
                 */
                if ($this->foreignCartRowsOf($store) !== []) {
                    return $this->gatewayReturnForeignProductRefusal($request, 'payu');
                }

                return $this->error(['message' => 'Cart is empty.']);
            }
            $cartlist_final_price = !empty($cartlist['final_price']) ? $cartlist['final_price'] : 0;
            $final_sub_total_price = !empty($cartlist['total_sub_price']) ? $cartlist['total_sub_price'] : 0;
            $final_price = $response->data->total_final_price;
            $tax_price = !empty($requests_data['tax_price']) ? $requests_data['tax_price'] : '';
            $billing = $requests_data['billing_info'];

            $products = $cartlist['product_list'];
        } elseif (!empty($customer_id)) {
            $cart_list['customer_id']   = $customer_id;
            $request->merge($requests_data);
            $cartt = new ApiController();
            $cartlist_response = $cartt->cart_list($request, $slug);
            $cartlist = (array)$cartlist_response->getData()->data;
            if (empty($cartlist['product_list'])) {
                /*
                 * GAP-280 (A). AN EMPTY BASKET IS NOT ALWAYS AN EMPTY CART, AND "Cart is empty." IS THEN A
                 * FALSE SENTENCE ABOUT A BASKET THE SHOPPER CAN SEE A LINE IN. The readers now EXCLUDE a line
                 * whose product provably belongs to another store, so a basket every line of which is foreign
                 * arrives here empty. GuardsGatewayReturn::emptyBasketForeignRefusal() carries the argument;
                 * the rows are asked directly because the priced basket no longer holds the evidence.
                 *
                 * BOUNDED BY THE `empty()` ABOVE, which is the ruling itself: a MIXED basket keeps its own
                 * lines, is priced for them and must COMPLETE, so it never reaches this branch.
                 */
                if ($this->foreignCartRowsOf($store) !== []) {
                    return $this->gatewayReturnForeignProductRefusal($request, 'payu');
                }

                return $this->error(['message' => 'Cart is empty.']);
            }

            $cartlist_final_price = !empty($cartlist['final_price']) ? $cartlist['final_price'] : 0;
            $final_sub_total_price = !empty($cartlist['total_sub_price']) ? $cartlist['total_sub_price'] : 0;
            $final_price = $cartlist['total_final_price'];
            $tax_price = !empty($requests_data['tax_price']) ? $requests_data['tax_price'] : '';
            $billing = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
            $products = $cartlist['product_list'];
        } else {
            return Utility::error(['message' => 'User not found.']);
        }

        $coupon_price = 0;
        // coupon api call
        if (!empty($requests_data['coupon_info'])) {
            $coupon_data = $requests_data['coupon_info'];
            $apply_coupon = [
                'coupon_code' => $coupon_data['coupon_code'] ?? null, // GAP-410: a partial `coupon_info` is a caller's, not a crash.
                'sub_total' => $cartlist_final_price,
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
        } elseif (!empty($requests_data['cartlist']['coupon_info'])) {
            /* `GAP-410` R1: the enclosing `elseif` tests `coupon_code`, the SIBLING key, so this read
               was `Undefined array key "coupon_info"` -- on the relay a 500 AFTER `$order->save()`
               and after the billing row, i.e. order and stock written with no response. The origin
               site in `PaymentService` got this guard from `P4-F064`; it was never carried here. */
            $coupon_data = $requests_data['cartlist']['coupon_info'] ?? null;
            $coupon_data = is_object($coupon_data) ? (array) $coupon_data : $coupon_data;

            $apply_coupon = [
                'coupon_code' => $coupon_data['coupon_code'] ?? null, // GAP-410: a partial `coupon_info` is a caller's, not a crash.
                'sub_total' => $cartlist_final_price,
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

        $delivery_price = 0;
        if ($plan->shipping_method == 'on') {
            if (!empty($request->method_id)) {
                $del_charge = new CartController();
                $delivery_charge = $del_charge->get_shipping_method($request, $slug);
                $content = $delivery_charge->getContent();
                $data = json_decode($content, true);
                $delivery_price = $data['total_final_price'] ?? 0;   // `#137` 2026-12-04: the NUMERIC carriage. `shipping_final_price` is a currency-formatted display string from `CartController::get_shipping_method()`, and `orders.delivery_price` is cast `float`, so `"$25.00"` was stored as 0.00. See that method's own note.
                $tax_price = $requests_data['tax_price'] ?? 0;
            } 
            // else {
            //     return $this->error(['message' => 'Shipping Method not found']);
            // }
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

        if (module_is_active('PartialPayments') && \Auth::guard('customers')->user() && (isset($settings['enable_partial_payment']) && $settings['enable_partial_payment'] == 'on')) {
            $partialPaymentDeposit = $this->partialPaymentDeposit(
                $request,
                $slug,
                [
                    'tax_price' => $tax_price,
                    'shipping_price' => $delivery_price,
                    'coupon_price' => $coupon_price,
                    'total_sub_price' => $final_sub_total_price,
                ],
                $final_sub_total_price
            );
        }

        if (!empty($products)) {
            /*
             * D-21. Decrements applied by the loop below, so they can be GIVEN BACK when a later
             * line makes this handler return early. Before this, each in-loop
             * `return $this->error(...)` left every line already processed decremented, with
             * PayU's money captured and no order row to show for it.
             */
            $appliedStockChanges = [];
            foreach ($products as $key => $product) {
                $prodduct_id_array[] = $product->product_id;

                $product_id = $product->product_id;
                $variant_id = $product->variant_id;
                $qtyy = !empty($product->qty) ? $product->qty : 0;

                $Product = Product::where('id', $product_id)->first();
                $datas = Product::find($product_id);
                if (($settings['stock_management'] ?? null) === 'on')
                {
                    if (!empty($product_id) && !empty($variant_id) && $product_id != 0 && $variant_id != 0) {
                        $ProductStock = ProductVariant::where('id', $variant_id)->where('product_id', $product_id)->first();
                        $variationOptions = explode(',', $ProductStock->variation_option);
                        $option = in_array('manage_stock', $variationOptions);
                        if (!empty($ProductStock)) {
                            if($option == true)
                            {
                                /*
                                 * `false` is $rejectOnShortfall, and it is what keeps this bit-identical: on a
                                 * shortfall the trait re-runs the decrement with overselling allowed, exactly as the
                                 * raw `stock - qty` did. Refusing is not available here -- PayU has already
                                 * captured the money by the time this runs, so abandoning the basket would lose a
                                 * paid order.
                                 */
                                $this->decrementStockOrFail($appliedStockChanges, 'variant', $ProductStock, $qtyy, false);

                                if($ProductStock->stock <= $ProductStock->low_stock_threshold)
                                {
                                    if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_low_stock",json_decode($settings['notification'] ?? '[]')))
                                    {
                                        if(isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] =="on")
                                        {
                                            Utility::variant_low_stock_threshold($product,$ProductStock,$settings);
                                        }

                                    }
                                }
                                /*
                                 * `#137` AUDIT, 2026-12-04 -- the `??` precedence defect, FIVE
                                 * sites in this method. `$a <= $b ?? '0' && $c` is parsed
                                 * `($a <= $b) ?? ('0' && $c)`, so the `&&` clause is dead; see
                                 * `Api\ApiController::cart_list()` for the full account and the
                                 * measurement. Here the dead clause is
                                 * `stock_order_status == 'notify_customer'`, so the back-in-stock
                                 * mail went to the ordering customer for EVERY product at or below
                                 * the threshold rather than only those the merchant flagged for it.
                                 * Notification only -- no money path -- which is why this is the
                                 * low-severity half of the same repair.
                                 * Pinned by `Tests\Unit\Commerce\CoalescePrecedenceCensusTest`.
                                 */
                                if($ProductStock->stock <= ($settings['out_of_stock_threshold'] ?? '0'))
                                {
                                    if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_out_of_stock",json_decode($settings['notification'] ?? '[]')))
                                    {
                                        if(isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] =="on")
                                        {
                                            Utility::variant_out_of_stock($product,$ProductStock,$settings);
                                        }
                                    }
                                }
                            }
                            else
                            {
                                // The variant row exists but is not stock-managed, so the PARENT product is
                                // decremented through `$datas`.
                                $this->decrementStockOrFail($appliedStockChanges, 'product', $datas, $qtyy, false);
                                if($datas->product_stock <= $datas->low_stock_threshold)
                                {
                                    if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_low_stock",json_decode($settings['notification'] ?? '[]')))
                                    {
                                        if(isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] =="on")
                                        {
                                            Utility::variant_low_stock_threshold($product,$datas,$settings);
                                        }

                                    }
                                }
                                if($datas->product_stock <= ($settings['out_of_stock_threshold'] ?? '0'))
                                {
                                    if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_out_of_stock",json_decode($settings['notification'] ?? '[]')))
                                    {
                                        if(isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] =="on")
                                        {
                                            Utility::variant_out_of_stock($product,$datas,$settings);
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

                            return $this->error(['message' => 'Product not found .']);
                        }
                    } elseif (!empty($product_id) && $product_id != 0) {

                        if (!empty($Product)) {
                            // The no-variant leg.
                            $this->decrementStockOrFail($appliedStockChanges, 'product', $Product, $qtyy, false);
                            if($Product->product_stock <= $Product->low_stock_threshold)
                            {
                                if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_low_stock",json_decode($settings['notification'] ?? '[]')))
                                {
                                    if(isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] =="on")
                                    {
                                        Utility::low_stock_threshold($Product,$settings);
                                    }
                                }
                            }

                            if($Product->product_stock <= ($settings['out_of_stock_threshold'] ?? '0'))
                            {
                                if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_out_of_stock",json_decode($settings['notification'] ?? '[]')))
                                {
                                    if(isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] =="on")
                                    {
                                        Utility::out_of_stock($Product,$settings);
                                    }
                                }
                            }

                            if($Product->product_stock <= ($settings['out_of_stock_threshold'] ?? '0') && $Product->stock_order_status == 'notify_customer')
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

                            return $this->error(['message' => 'Product not found .']);
                        }
                    } else {
                        $this->restoreStockDecrements($appliedStockChanges);

                        return $this->error(['message' => 'Please fill proper product json field .']);
                    }
                }
                // remove from cart
                // P1-SEC-24: the buyer's basket is the AUTHENTICATED customer's. `$request->customer_id` here is the stored checkout
                // state -- '' for a guest (MySQL reads '' = 0) or the id of whoever's e-mail was typed -- and is not an owner.
                Cart::forCustomer(auth('customers')->id())->where('product_id', $product_id)->where('variant_id', $variant_id)->where('store_id',$store->id)->delete();
            }
        }
        if (isset($request->customer_id) && !empty($request->customer_id)) {
            Cart::forCustomer(auth('customers')->id())->delete();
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
         * GAP-143 (a): `orders.product_price` WAS ASSIGNED HERE FROM `$final_price`, the cart's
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
            if ($plan->shipping_method == "on") {
                $order->final_price = $final_sub_total_price;
            } else {
                $order->final_price = $final_price - $coupon_price;
            }
        }elseif (module_is_active('PartialPayments') && \Auth::guard('customers')->user() && (isset($settings['enable_partial_payment']) && $settings['enable_partial_payment'] == 'on')) {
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
             * `$total_sub_price` was ALSO never assigned in this file, so the `??` limb was an
             * undefined variable -- an ErrorException, not a safe fallback.
             *
             * Recomputed through the module's own server-side ManageDeposit(), with the
             * server-derived components merged in first so neither the deposit nor its inputs can
             * come from the caller. The same repair 569494d2 made at PaymentService and
             * PaymentController, which this file was missed out of. See
             * App\Http\Controllers\Concerns\ResolvesPartialPaymentDeposit.
             */
            /* GAP-1395: `final_price` on this arm is the module's DEPOSIT, not the amount owed for
               the basket -- the remainder lives in the PartialPayments module's own tables. The
               basket total is what the plain arm of this writer would have charged. */
            $basketTotalOwed = $plan->shipping_method == "on" ? $final_sub_total_price : $final_price - $coupon_price;
            $order->final_price = $partialPaymentDeposit ?? $final_sub_total_price;
            \Workdo\PartialPayments\app\Models\OrderPartialPayments::OrderPartialPayments($order, $slug , $request);
        }else{
            if (module_is_active('RewardClubPoint') && isset($requests_data['club_point_is_active']) && $requests_data['club_point_is_active'] == 'on') {
                $customerDetail = Customer::find($customer_id);
                $rewardSetting = getAdminAllSetting($store->created_by,$store->id) ?? null;
                $saveRewardPrice = RewardPointDiscount::for((float) ($customerDetail->total_club_point ?? 0), $rewardSetting);
                if ($plan->shipping_method == "on") {
                    /* GAP-1394: the reward discount is taken off `final_price` and recorded in NO order
                       component -- `orders.reward_discount` is written by nothing in `app/`. So the total
                       owed for the BASKET is this arm's pre-discount figure, and `product_price` must come
                       from that or the stored merchandise (and the vendored reward accrual that reads it)
                       shrinks by the discount. See OrderPriceComponents' docblock. */
                    $basketTotalOwed = $final_sub_total_price;
                    $order->final_price = RewardPointDiscount::applyTo($final_sub_total_price, $saveRewardPrice);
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
                if ($plan->shipping_method == "on") {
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
         * P01-COMMERCE-SEC-01. DERIVED, NOT ASSERTED -- the same wiring PaymentController (:2436)
         * and PaymentService (:2594) already use. This was the literal `'Paid'`, with nothing
         * between the shopper's browser and this line having asked a gateway whether money moved.
         *
         * THIS PARAGRAPH USED TO SAY THE OPPOSITE OF WHAT THE CODE DOES, and the correction matters
         * because it is the paragraph a reviewer reads to decide whether this path is safe. It said:
         * "NO BEHAVIOUR CHANGES TODAY: this payment type is not in ENFORCED_PAYMENT_TYPES, so the call
         * returns exactly the 'Paid' the literal did", and that flipping the posture was still the
         * owner's to choose.
         *
         * Both were true when written and are now false. The owner CHOSE it -- the Phase 01 final
         * execution directive, "any unverified gateway payment must remain Pending, never Paid" -- and
         * resolveOrderPaymentStatus() now returns STATUS_PENDING on its no-record branch. That service's
         * own docblock quotes the superseded sentence and says so.
         *
         * WHAT ACTUALLY HAPPENS HERE: nothing, because this handler is UNROUTED dead code (F94) -- no
         * route declares PayUPaymentController::getProductStatus, and it would fatal on six unimported
         * classes if it were wired. Were it live it would record no verification, so its orders would be
         * PENDING. The recorded disposition for this method is deletion, not maintenance; the paragraph
         * is corrected rather than left asserting the opposite of the truth in case anyone reads it
         * before that happens.
         * Pinned by tests/Feature/Commerce/PaymentStatusDerivationTest.php and
         * tests/Feature/Commerce/UnverifiedGatewayStaysPendingTest.php, so the claim above is checkable
         * rather than another comment to trust.
         */
        $order->payment_status = $this->gatewayReturnPaymentStatus(
            $requests_data['payment_type'] ?? null,
            $order->final_price,
            __METHOD__
        );
        $order->delivery_id = \App\Support\Shipping\OrderShippingMethod::idForStore($requests_data['method_id'] ?? 0, $store->id ?? 0, 'PayUPaymentController'); // P04-RET-01: the posted method_id, judged against the store this order is written for. Twelve writers stored it unvalidated, so an order could record another tenant's shipping method -- CarrierPerformance's header measured it and F263 closed only the quote paths. OrderShippingMethodOwnershipTest.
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
        /* THE ORDER NOW EXISTS. From here a failure must NOT give the stock back: an order
           that exists claims its goods, and returning them puts the shopper's items on the
           shelf for someone else while their order stands. */
        $ssOrderWritten = true;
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
            $UserCoupon->user_id = !empty($requests_data['customer_id']) ? $requests_data['customer_id'] : null;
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

            $CURRENCY = Utility::GetValueByName('CURRENCY', $store->id);
            $CURRENCY_NAME = Utility::GetValueByName('CURRENCY_NAME', $store->id);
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
            $order_array['coupon']['discount_string'] = $discount_string;
            $order_array['coupon']['price'] = SetNumber($coupon_data['coupon_final_amount'] ?? 0);
        }
        // add in Order Coupon Detail table end
        if(isset($requests_data['tax_id_value'])){
            $taxes = TaxMethod::where('tax_id',$request['tax_id_value'])->where('store_id', $store->id)->orderBy('priority', 'asc')->get();
            $other_info = !is_array($requests_data['billing_info']) ? json_decode($requests_data['billing_info']) : $requests_data['billing_info'];
            $country = !empty($other_info->delivery_country) ? $other_info->delivery_country :'';
            $state_id = !empty($other_info->delivery_state) ? $other_info->delivery_state : '';
            $city_id = !empty($other_info->delivery_city) ? $other_info->delivery_city : '';
            foreach ($taxes as $tax) {
                $countryMatch = (!$tax->country_id || $country == $tax->country_id);
                $stateMatch = (!$tax->state_id || $state_id == $tax->state_id);
                $cityMatch = (!$tax->city_id || $city_id == $tax->city_id);

                if ($countryMatch && $stateMatch && $cityMatch) {
                    $OrderTaxDetail = new OrderTaxDetail();
                    $OrderTaxDetail->order_id = $order->id;
                    $OrderTaxDetail->product_order_id = $order->product_order_id;
                    $OrderTaxDetail->tax_id = $tax->id;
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
        $other_info = $request->billing_info;

        //Order Mail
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
                $resp  = Utility::sendEmailTemplate('Order Created', $order_email, $dArr, $owner,$store, $order_id);
                $resp1 = Utility::sendEmailTemplate('Order Created For Owner', $owner_email, $dArr,$owner, $store, $order_id);
            }
            catch(\Exception $e)
            {
                $smtp_error = __('E-Mail has been not sent due to SMTP configuration');
            }
        }

        foreach ($products as $product) {
            $product_data = Product::find($product->product_id);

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
                    $variant_data = ProductVariant::find($product->variant_id);
                    $variationOptions = explode(',', $variant_data->variation_option);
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
        // add in Order Tax Detail table end
        event(new GetProductStatus($OrderBillingDetail,$order,$owner));
        if(auth('customers')->user() &&  module_is_active('ProductAffiliate'))
        {
            Utility::affiliateTransaction($order);
        }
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
            return $this->error(['message' => 'Somthing went wrong.']);
        }
            } catch (\Throwable $ssStockGuardError) {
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
             * P4-F026 REPLACED `$order->exists` WITH A QUERY. `exists` closed the original
             * window -- `Model::performInsert()` sets it before firing `created` -- but it is set
             * once and never unset, so it answers "yes" for a row a rollback has removed. That is
             * harmless in THIS writer, which opens no transaction, and was a live undersell in the
             * two storefront API writers the moment they gained one. One spelling across all seven
             * guards, asking the table, rather than two that disagree under a boundary;
             * `orderRowSurvived()`'s docblock in AppliesCartStockChanges carries the argument and
             * says why it fails closed toward NOT restoring. Measured in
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
}
