<?php

namespace App\Http\Controllers;

use App\Khalti\Khalti;
use App\Models\User;
use App\Models\Order;
use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\PlanCoupon;
use App\Models\Coupon;
use App\Events\AddAdditionalFields;
use App\Models\PlanUserCoupon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;
use App\Services\PaymentService;
use App\Models\Store;
use App\Models\Utility;
use App\Models\Setting;
use App\Models\Product;
use App\Models\Cart;
use App\Models\City;
use App\Models\ActivityLog;
use App\Models\OrderTaxDetail;
use App\Models\OrderBillingDetail;
use App\Models\AppSetting;
use Stripe;
use App\Http\Controllers\CartController;
use Illuminate\Http\RedirectResponse;
use Session;
use App\Models\OrderNote;
use App\Models\Customer;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Hash;
use App\Traits\ApiResponser;
use App\Http\Controllers\Api\ApiController;
use App\Models\OrderCouponDetail;
use App\Models\ProductVariant;
use App\Models\TaxMethod;
use App\Models\UserCoupon;
use App\Facades\ModuleFacade as Module;
use Illuminate\Support\Facades\Cache;
use App\Http\Controllers\Concerns\GuardsGatewayReturn;
use App\Support\Money\RewardPointDiscount;

class KhaltiPaymnetController extends Controller
{
    use ApiResponser;

    /*
     * D-13 / S32. The three raw read-modify-write stock decrements in `getProductStatus()` now go
     * through this trait's `decrementStockOrFail()`, which RECORDS each decrement so
     * `restoreStockDecrements()` can give it back when a later cart line makes the handler return
     * early. It does NOT close the unverified decrement -- see
     * `docs/development/phase-2/E13-STOCK-EVIDENCE-ANALYSIS.md` for why a decrement deferred to
     * payment confirmation would simply never be taken.
     */
    use \App\Http\Controllers\Concerns\AppliesCartStockChanges;
    use GuardsGatewayReturn;

    /*
     * ADDED FOR THE PLAN RAIL'S REPLAY GUARD ONLY — `GAP-440`, closed because of `J28`.
     *
     * `planGetKhaltiStatus()` calls `refusePlanActivationReplay()`; nothing else in this class
     * uses the trait, and in particular the STOREFRONT handlers below are unaffected -- their
     * replay control is `GuardsGatewayReturn::claimGatewayReturn()`, which is a different
     * mechanism on a different table and stays the control there.
     *
     * The two traits share no method name (checked), and this class defines none of the eleven.
     */
    use \App\Http\Controllers\Concerns\GuardsPlanActivation;
    //
    public function planPayWithKhalti(Request $request)
    {
        $payment_setting = getSuperAdminAllSetting();
        $api_key = isset($payment_setting['nepalste_public_key']) ? $payment_setting['nepalste_public_key'] : '';
        $currency = isset($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'USD';
        $planID = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);

        $plan = Plan::find($planID);
        $orderID = strtoupper(str_replace('.', '', uniqid('', true)));

        config(
            [
                'khalti.public_key' => isset($payment_setting['khalti_public_key']) ? $payment_setting['khalti_public_key'] : '',
                'khalti.sck' => isset($payment_setting['khalti_secret_key']) ? $payment_setting['khalti_secret_key'] : '',
            ]
        );

        if ($plan) {
            $price     = $plan->price;
            /* Declared with the try so the catch can always read it: the compensation is gated
           on whether the ORDER was written, not on whether anything threw. */
        $ssOrderWritten = false;

        try {
                if (!empty($request->coupon_code))
                {

                    $coupons = PlanCoupon::whereRaw('BINARY `code` = ?', [$request->coupon_code])->where('is_active', '1')->first();
                    if ($coupons) {
                        $coupon_code = $coupons->code;
                        $usedCoupun     = $coupons->used_coupon();
                        if ($coupons->limit == $usedCoupun) {
                            $res_data['error'] = __('This coupon code has expired.');
                        } else {
                            $discount_value = ($plan->price / 100) * $coupons->discount;
                            $price  = $price - $discount_value;
                            if ($price < 0) {
                                $price = $plan->price;
                            }
                            $coupon_id = $coupons->id;
                        }
                    }else {
                        return redirect()->back()->with('error', __('This coupon code is invalid or has expired.'));
                    }
                }
                $authuser       = \Auth::user();
                if($price <= 0){
                    $assignPlan = $authuser->assignPlan($plan->id);
                    if($assignPlan['is_success']){
                        $amount = $price;
                        return $amount;
                    }else{
                        return response()->json([
                            'success' => true,
                            'inputs' => __('Something into warning.'),
                        ]);
                    }
                }
                $secret = !empty($payment_setting['khalti_secret_key'])?$payment_setting['khalti_secret_key']:'';


                $amount = $price;
                return $amount;

            } catch (\Exception $e) {
                return redirect()->route('plan.index')->with('error', __($e->getMessage()));
            }
        } else {
            return redirect()->route('plan.index')->with('error', __('Plan is deleted.'));
        }
    }

    public function planGetKhaltiStatus(Request $request)
    {
        $payment_setting = getSuperAdminAllSetting();
        $currency = isset($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'USD';
        $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
        $planID = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);

        $plan = Plan::find($planID);

        $payload = $request->payload;
        $price = $plan->price;
        $token = is_array($payload) ? ($payload['token'] ?? null) : null;
        $secret = !empty($payment_setting['khalti_secret_key'])?$payment_setting['khalti_secret_key']:'';
        /*
         * P1-PAY-03, THE SAME DEFECT ON THE PLATFORM'S OWN REVENUE PATH. This read
         * `$amount = $payload['amount']` and verified the caller's figure, exactly as the
         * storefront handler did -- so a buyer could activate a plan of any price by presenting
         * the token for a small Khalti payment. It also verified HERE, ABOVE the coupon block,
         * where `$price` is still the list price and not the price this request will actually
         * charge. Both are fixed by moving the call below that block and asking about the
         * server's own figure; nothing between here and there reads `$response`.
         */

        if (!empty($request->coupon_code))
        {

            $coupons = PlanCoupon::whereRaw('BINARY `code` = ?', [$request->coupon_code])->where('is_active', '1')->first();
            if ($coupons) {
                $coupon_code = $coupons->code;
                $usedCoupun     = $coupons->used_coupon();
                if ($coupons->limit == $usedCoupun) {
                    $res_data['error'] = __('This coupon code has expired.');
                } else {
                    $discount_value = ($plan->price / 100) * $coupons->discount;
                    $price  = $price - $discount_value;
                    if ($price < 0) {
                        $price = $plan->price;
                    }
                    $coupon_id = $coupons->id;
                }
            }else {
                // return redirect()->back()->with('error', __('This coupon code is invalid or has expired.'));
            }
        }
        $coupanCode = $request->coupon_code;
        $user = \Auth::user();

        /*
         * ═══════════════════════════════════════════════════════════════════════════════════════
         * ONE KHALTI TOKEN, ONE PLAN ACTIVATION — `GAP-440`, closed because of `J28`.
         * ═══════════════════════════════════════════════════════════════════════════════════════
         *
         * WHY NOW. Replaying this return used to RESET the merchant's expiry to
         * `now() + 1 month`, so a merchant with time left LOST it -- self-harming, which is why
         * `GAP-440` could sit open as a structural finding. Owner ruling `J28` (2026-12-02) made
         * `App\Support\Saas\RenewalAnchor` measure a same-plan assignment from the stored expiry
         * while it is still in the future, so the identical replay now ADDS a month. The surface
         * became profitable and repeatable on the same day.
         *
         * WHY ABOVE `verifyPayment()`. A known-spent token should not cost an outbound call, and a
         * refusal placed after a curl to khalti.com could not be driven from this container at
         * all -- `GatewayReturnTrustBoundaryTest` records that "khalti stops at verifyPayment()".
         *
         * WHAT THIS IS AND IS NOT EVIDENCE OF, because `CAVEAT-440-KHALTI` says the replay was
         * never established on this rail. Khalti's gate is its CONFIRM endpoint
         * (`payment/verify/`), not a status read, and a confirm endpoint refusing an
         * already-consumed token is exactly what refuted Powertranz and Paynow. Nothing in this
         * container can read Khalti's contract to settle it. So the guard is applied on this
         * rail's STRUCTURE -- a reference in hand, an unrecorded reference, `assignPlan()` on the
         * far side -- and it is defence in depth rather than the closing of a confirmed live
         * defect. That distinction belongs here rather than in a report nobody re-reads.
         *
         * Driven by `tests/Feature/Security/PlanActivationRailguardTest`, whose Khalti case binds
         * a doubled provider and so measures a REAL purchase followed by a replay.
         */
        $planActivationReplay = $this->refusePlanActivationReplay('Khalti', $token, $plan, $user);

        if ($planActivationReplay !== null) {
            return $planActivationReplay;
        }

        // P1-PAY-03. `$price` is final from here: list price, less a coupon this server re-read
        // and re-applied from its own rows. That is the only figure Khalti may be asked about.
        $expectedPaisa = (int) round(((float) $price) * 100);

        /*
         * RESOLVED FROM THE CONTAINER, NOT `new Khalti()`, and that is the only reason this path
         * is testable at all. App\Khalti\Khalti::verifyPayment() opens a curl handle to
         * khalti.com; with the class constructed directly, no test could reach a single line past
         * it without making a real outbound request, which is why GatewayReturnTrustBoundaryTest
         * records that "khalti stops at verifyPayment()". `app()` lets a test bind a double and
         * drive the amount binding, the rejection and the unreachable branch for real. It
         * constructs the same object in production -- Khalti has no constructor arguments.
         */
        $khalti = app(Khalti::class);
        $response = $khalti->verifyPayment($secret, $token, $expectedPaisa);
        $response = is_array($response) ? $response : [];

        $planVerification = (new \App\Services\PaymentVerificationService())
            ->verifyKhaltiCapture($response, $expectedPaisa);

        /*
         * NO PLAN IS ACTIVATED WITHOUT A CONFIRMED CAPTURE, and UNVERIFIABLE is not confirmed.
         * This differs from the storefront handler above, which writes a Pending order on an
         * unreachable gateway: there the reconciliation record protects a charged customer whose
         * goods are owed. Here the "goods" are a subscription the operator can grant at any time,
         * so the safe failure is to grant nothing and let the operator settle it by hand. A free
         * plan never reaches this path -- planPayWithKhalti() assigns it directly when the price
         * is not positive -- so a non-positive price here is refused rather than verified.
         */
        if($planVerification->isVerified())
        {
            $order = new PlanOrder();
            $order->order_id = $orderID;
            $order->name = $user->name;
            $order->card_number = '';
            $order->card_exp_month = '';
            $order->card_exp_year = '';
            $order->plan_name = $plan->name;
            $order->plan_id = $plan->id;
            $order->price = $price;
            $order->price_currency = $currency;
            /*
             * THE KHALTI TOKEN, AND IT IS WHAT MAKES THE GUARD ABOVE REAL.
             *
             * This read `$order->txn_id = time();` and then OVERWROTE it with
             * `$order->txn_id = '';` three lines later, so nothing identifying the payment was
             * ever stored and `existingPlanOrderForProviderTxn()` would have had nothing to find.
             * That is not a smaller defect than a missing guard -- it is the same one wearing a
             * guard: measured on Tap, the whole replay suite stayed green with the guard in place
             * and `txn_id` back at `''`.
             *
             * It is the SAME local the guard is keyed on, so the recorded value cannot drift away
             * from the looked-up one, and
             * `PlanActivationReplayGuardTest::test_each_guarded_handler_records_the_very_reference_it_keys_on`
             * asserts exactly that for every file calling the guard.
             */
            $order->txn_id = (string) $token;
            $order->payment_type = __('Khalti');
            $order->payment_status = 'success';
            $order->receipt = '';
            $order->user_id = $user->id;
            $order->save();
            $type = 'Subscription';

            $coupons = PlanCoupon::whereRaw('BINARY `code` = ?', [$coupanCode])->where('is_active', '1')->first();
            if (!empty($coupons)) {
                $userCoupon         = new PlanUserCoupon();
                $userCoupon->user_id   = $user->id;
                $userCoupon->coupon_id = $coupons->id;
                $userCoupon->order  = $order->order_id;
                $userCoupon->save();
                $usedCoupun = $coupons->used_coupon();
                if ($coupons->limit <= $usedCoupun) {
                    $coupons->is_active = 0;
                    $coupons->save();
                }
            }
            $assignPlan = $user->assignPlan($plan->id);
            if ($assignPlan['is_success'])
            {
                return $response;
                return redirect()->route('plan.index')->with('success', __('Plan activated Successfully.'));
            } else
            {
                return redirect()->route('plan.index')->with('error', __($assignPlan['error']));
            }
        }
        else {
            \Illuminate\Support\Facades\Log::warning('Khalti plan purchase NOT activated: the capture was not confirmed for the server price', [
                'site' => __METHOD__,
                'user_id' => $user->id ?? null,
                'plan_id' => $plan->id ?? null,
                'expected_total' => (string) $price,
                'outcome' => $planVerification->outcome,
                'reason' => $planVerification->reason,
            ]);

            return redirect()->route('plan.index')->with('error', __('Transaction has been failed.'));
        }
    }

    public function getOrderPaymentStatus(Request $request,$slug)
    {
        /*
         * D-13. THE STOCK LOOP RUNS INSIDE THIS METHOD, and until this wrapper nothing gave the
         * inventory back if the ORDER WRITE threw. Between the last decrement and the end of the order write
         * the handler creates the order, its billing detail, its tax rows, its notes and its coupon usage,
         * with NO transaction and NO catch -- measured across all seven first-party gateway writers; the only
         * `catch` blocks in that region are the narrow SMTP ones around mail. MEASURED by injecting a failure
         * at `Order::creating`: `product_stock` stayed down and no order was written.
         *
         * `OrderWriteTransactionTest` pins exactly this property -- "a rolled-back order write must give back
         * the stock it consumed" -- for PaymentController::getProductStatus, PaymentService::getProductStatus
         * and PaymentController::whatsapp. The four gateway RETURN handlers were not in its data provider.
         *
         * THE EXCEPTION IS RETHROWN, so the response the caller sees is unchanged. This adds compensation and
         * changes nothing about whether a payment is accepted, which is what keeps it inside D-13's condition
         * of not altering unapproved collection rules.
         *
         * `?? []` because `$appliedStockChanges` is initialised deep inside the body: a failure before the
         * loop has nothing to give back, and an undefined variable must not become a second error inside the
         * handler for the first one.
         *
         * THE WHOLE BODY IS WRAPPED rather than the order-write region, and the reason is NOT that a
         * narrower wrap is impossible -- the independent review corrected that claim. Wrapping from
         * `$order = new Order()` to the method's closing brace is brace-balanced but not
         * STATEMENT-balanced (the order write sits inside an `if` whose `else` comes later, so the
         * inserted `}` closed the `if` and all four files stopped parsing), but a narrower
         * statement-balanced run of statements DOES exist. It would not have helped: the order is
         * COMMITTED inside any such region, so narrowing moves the problem rather than solving it.
         * The gate on `$ssOrderWritten` is what solves it, and with the gate in place the width of
         * the try no longer matters. A method body is balanced by definition, so that is what it
         * wraps.
         */
        try {
        /*
         * P01-COMMERCE-SEC-01. THE CHECKOUT STATE IS THE SERVER'S, OR THERE IS NO ORDER.
         *
         * This block used to fall back to `$request->all()` when the session held nothing, which
         * handed the caller the prices, the shipping, the coupon, the cart, the STORE the order is
         * written to and the CUSTOMER it is written for -- by simply not sending a session cookie.
         * See App\Http\Controllers\Concerns\GuardsGatewayReturn for why reading only the stored
         * state is sufficient rather than merely narrower: that state is the request as it stood
         * AFTER PaymentController::processOrder priced the cart, computed the shipping server-side
         * and refused a non-positive quantity, so this handler inherits all of it.
         */
        $requests_data = $this->storedCheckoutState($request, 'khalti');

        if ($requests_data === null) {
            return $this->gatewayReturnRefusal();
        }

        /*
         * P1-PAY-02. ONE CHECKOUT, AND ONE PAYMENT, PRODUCE AT MOST ONE ORDER -- and the control is
         * NOT the session. `Session::forget()` below makes the stored state single-use, which stops a
         * SEQUENTIAL replay; it cannot stop two returns that OVERLAP, because Laravel holds no session
         * lock for the life of these requests and both read the state before either writes the forget.
         * That is the same read-check-use straddle already fixed on the Paymera path, where it was
         * measured to produce a second order, a second stock decrement and a second wallet credit.
         *
         * Taken HERE, above every write and above the forget, so a refusal costs nothing. See
         * GuardsGatewayReturn::claimGatewayReturn() for the two keys and for which gateways supply a
         * transaction reference and which do not.
         */
        if (! $this->claimGatewayReturn($request, 'khalti', $requests_data)) {
            return $this->gatewayReturnReplayRefusal();
        }
        $slug = !empty($requests_data['slug']) ? $requests_data['slug'] : '';
        $store = getStore($slug);
        \Session::forget('request_data');
        $customer_id = $requests_data['customer_id'] ?? '';
        // P01-COMMERCE-SEC-01. The stored state is now the request for the REST of this handler,
        // not only on the authenticated arm below. See
        // GuardsGatewayReturn::adoptStoredCheckoutState(): on the GUEST arm the pre-existing
        // `$request->merge($requests_data)` never ran, so every later `$request->customer_id` was
        // the posted value -- the order's owner, and the subject of the cart delete.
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
        $requests_data = $this->withdrawRedemptionFromASwitchedPrincipal($request, 'khalti', $requests_data);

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
                'KhaltiPaymnetController::getOrderPaymentStatus'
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

        /*
         * D-13 AND D-22. THE PAYMENT IS VERIFIED BEFORE THE BASKET IS READ, AND SO BEFORE ANY
         * STOCK MOVES. It used to be verified ~400 lines BELOW both.
         *
         * This whole block used to sit ~250 lines BELOW, after the loop had already decremented
         * every line of the basket. Two of its exits take stock and never give it back:
         *
         *   - a capture Khalti was asked about and REJECTED. That outcome is broader than "the
         *     payment does not cover this basket": verifyKhaltiCapture() classifies ANY non-200,
         *     non-zero HTTP status as REJECTED, a 502 included, so it means "Khalti was reached and
         *     did not confirm". No order is written, and the stock was gone.
         *   - a stored state with no server-computed payable, which is refused without Khalti
         *     being asked at all. Same outcome.
         *
         * MEASURED, not inferred: with the loop first, a rejected capture took `product_stock`
         * from 50 to 49 and `product_variants.stock` from 50 to 49, with zero order rows written.
         * The route is anonymous and a checkout can be re-initiated, so it is repeatable --
         * denial of inventory for any catalogue line that can be put in a cart
         * (tests/Feature/Security/GatewayStockBeforeVerificationTest.php).
         *
         * WHY THIS IS A HOIST AND NOT A DEFERRAL. D-18 recorded that the decrement "cannot be
         * made to wait" because no column records that an order has consumed its stock. That is
         * true of deferring a decrement to a LATER request -- a webhook or a confirmation
         * callback would need durable evidence not to double-take. It does not apply here: the
         * decrement and the verification are in the SAME request, so closing the gap is an
         * ORDERING of two statements and needs no schema and no marker. Nothing below reads
         * anything the loop produces -- `$request->payload`, `$store` and the stored checkout
         * state are all resolved long before it -- which is what makes the move safe.
         *
         * D-22 PUT IT ABOVE THE CART READ RATHER THAN MERELY ABOVE THE LOOP. The read is where
         * F121's crash is, and a refusal fired there needs to know whether money was collected
         * before it decides how loudly to log. The block needs nothing from the cart -- only
         * `$request->payload`, `$store` and the stored checkout state -- so this is the earliest
         * position it can occupy, which is also the right one.
         *
         * ONE MESSAGE MOVES WITH IT, stated rather than discovered later: "Cart is empty." is now
         * reached only after the capture has been classified, so a REJECTED return with an empty
         * basket says "Transaction has been failed" where it used to say "Cart is empty." For a
         * verified capture the order is unchanged, and the new sentence is the more accurate of
         * the two for a payment the gateway refused.
         *
         * WHAT DOES NOT CHANGE. A verified capture decrements and writes its order exactly as
         * before. UNVERIFIABLE -- the verify call itself could not be completed -- still proceeds
         * to the loop and still writes its Pending order for reconciliation: this server cannot
         * say whether money moved, and refusing here would strand a charged customer, which is
         * the one outcome worse than the drain. Only REJECTED and the unpriceable state change,
         * and they change from "stock taken, no order" to "nothing taken, no order".
         */
        $payload = $request->payload;
        $secret = Utility::GetValueByName('khalti_secret_key', $store->id);
        $token = is_array($payload) ? ($payload['token'] ?? null) : null;

        $serverPayable = $this->serverPayableAmount($requests_data);

        if ($serverPayable === null) {
            \Illuminate\Support\Facades\Log::warning('Khalti verification refused: no server-computed payable in the stored state.', [
                'store_id' => $store->id ?? null,
                'customer_id' => $customer_id ?: null,
            ]);

            return $this->gatewayReturnRefusal();
        }

        $expectedPaisa = (int) round($serverPayable * 100);

        // Container-resolved for the reason recorded on planGetKhaltiStatus(): it is what makes
        // this path drivable in a test without an outbound request.
        $khalti = app(Khalti::class);

        /*
         * `$khaltiResponse`, NOT `$response`, AND THAT NAME IS THE WHOLE POINT OF THIS COMMENT.
         *
         * The verify result lived in `$response` for as long as the verification sat below the
         * cart read. Moving it ABOVE that read put it in front of
         *
         *     $response = Cart::cart_list_cookie($requests_data, $store->id);
         *     $response = json_decode(json_encode($response));      // a stdClass
         *
         * on the GUEST arm, which overwrote it -- and the thank-you payload 800 lines later reads
         * `$response['status_code']`. MEASURED on PHP 8.3.6: `$stdClass['k'] ?? 0` does not fall
         * back to 0, it throws `Error: Cannot use object of type stdClass as array`. So a guest
         * whose Khalti capture was CONFIRMED would have got an unhandled error AFTER the order row
         * committed Paid and the stock was decremented -- the same shape as F89, a charged card
         * ending in a 500. Found by the project's own reviewer, not by a test: every Khalti test in
         * this repository drives `actingAs($customer, 'customers')`, and the guest arm is the one
         * that reads `$response`. A guest case now exists for exactly that reason.
         */
        $khaltiResponse = $khalti->verifyPayment($secret, $token, $expectedPaisa);
        $khaltiResponse = is_array($khaltiResponse) ? $khaltiResponse : [];

        $khaltiVerification = $this->gatewayReturnVerifier()->verifyKhaltiCapture($khaltiResponse, $expectedPaisa);

        $khaltiUnverifiable = $khaltiVerification->outcome === \App\Services\PaymentVerificationResult::UNVERIFIABLE;

        /*
         * REJECTED, so refuse before the first stock row moves. The shopper-visible result is
         * byte-for-byte the response the old post-loop `else` returned -- the same redirect with
         * the same message -- because the only thing being changed here is WHEN it is returned.
         */
        if (! $khaltiVerification->isVerified() && ! $khaltiUnverifiable) {
            \Illuminate\Support\Facades\Log::warning('Khalti order refused before any stock moved: the gateway rejected the capture', [
                'site' => __METHOD__,
                'store_id' => $store->id ?? null,
                'expected_total' => (string) $serverPayable,
                'outcome' => $khaltiVerification->outcome,
                'reason' => $khaltiVerification->reason,
            ]);

            return redirect()->back()->with('error', __('Transaction has been failed'));
        }


        /*
         * D-22 / F121. A BASKET LINE WHOSE PRODUCT OR VARIANT ROW IS GONE.
         *
         * Asked HERE -- after the capture has been classified, before the cart is read -- because
         * the cart read is what crashes on such a line, and because the refusal's log is only
         * useful if it can say whether the money was collected.
         *
         * MEASURED before this guard existed: a deleted product made this return answer with
         * `ErrorException: Attempt to read property "id" on null`, and a deleted variant with the
         * same on "discount_price" -- zero orders, and no decrement, since the read precedes the
         * loop (tests/Feature/Security/GatewayReturnMissingProductTest.php).
         *
         * THIS IS THE HALF THE OWNER AUTHORISED: "before proof of collection -> structured refusal
         * without HTTP 500 and no illegitimate deduction". The other half -- "after proof, do not
         * lose the paid order" -- is NOT closed here and is not claimed to be. A paid customer
         * still gets no order; they now get a structured refusal and a `critical` log naming the
         * confirmed capture and its amount instead of an unhandled exception and silence. Writing
         * the order would mean deciding what an order line for a deleted product contains, which
         * the merchant UI, the invoices and the Flutter app all read, and the owner forbade
         * inventing a substitute product or variant. That decision is in the register.
         */
        if ($this->basketHasMissingProductRow($store)) {
            return $this->gatewayReturnMissingProductRefusal($request, 'khalti', $khaltiVerification, $serverPayable, $store);
        }

        $cartlist_final_price = 0;
        $final_price = 0;
        $tax_price = 0;
        // cart list api call
        if (!auth('customers')->user()) {

            $response = Cart::cart_list_cookie($requests_data,$store->id);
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
                    return $this->gatewayReturnForeignProductRefusal($request, 'khalti');
                }

                $this->logGatewayExitAfterCapture('khalti', 'the basket was empty on the guest arm', $khaltiVerification, $serverPayable);

                return Utility::error(['message' => 'Cart is empty.']);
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
                    return $this->gatewayReturnForeignProductRefusal($request, 'khalti');
                }

                $this->logGatewayExitAfterCapture('khalti', 'the basket was empty on the authenticated arm', $khaltiVerification, $serverPayable);

                return Utility::error(['message' => 'Cart is empty.']);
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
        if ($planShippingMethod == 'on') {
            if (!empty($request->method_id)) {
                $del_charge = new CartController();
                $delivery_charge = $del_charge->get_shipping_method($request, $slug);
                $content = $delivery_charge->getContent();
                $data = json_decode($content, true);
                $delivery_price = $data['total_final_price'] ?? 0;   // `#137` 2026-12-04: the NUMERIC carriage. `shipping_final_price` is a currency-formatted display string from `CartController::get_shipping_method()`, and `orders.delivery_price` is cast `float`, so `"$25.00"` was stored as 0.00. See that method's own note.
                $tax_price = $requests_data['tax_price'] ?? 0;
            }
            //  else {
            //     return $this->error(['message' => __('Shipping Method not found')]);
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
        
        /*
         * P01-COMMERCE-SEC-01. A BASKET WITH A NON-POSITIVE LINE IS NOT PRICED AND NOT SHIPPED.
         *
         * Placed here because here it is free: the loop below is the first thing that touches stock,
         * and the order row is not written until ~200 lines further on, so a refusal leaves nothing
         * behind. It is the same position assertCartAvailable() occupies in
         * PaymentController::processOrder, and the same reasoning.
         *
         * The decrement below subtracts $qtyy. D-13 routed it through
         * `decrementStockOrFail()`; it was `$remain_stock = $Product->product_stock - $qtyy`,
         * and THAT is the form a negative quantity could ADD stock through. It no longer can:
         * `ProductStockService::normaliseQuantity()` returns null for a non-positive quantity,
         * so the decrement is SKIPPED rather than inverted. The guard is still needed, because
         * the pricing half is untouched -- a negative line still reduces every total it is
         * summed into. See
         * App\Http\Controllers\Concerns\GuardsGatewayReturn::basketHasUnusableQuantity() for why
         * the initiation-time guard is not enough on its own: the cart stays mutable across the
         * gateway round trip, and two vendored module routes can still write such a row.
         */
        if ($this->basketHasUnusableQuantity($products)) {
            return $this->gatewayReturnQuantityRefusal($request, 'khalti');
        }

        /*
         * AND THE BASKET MUST BE THIS STORE'S -- product AND variant. P01-COMMERCE-SEC-03.
         *
         * Wired here, immediately after the quantity guard, because both questions belong in
         * the same place: before any stock row moves and before any order is priced from the
         * basket. See GuardsGatewayReturn::basketHasForeignProduct(); the variant half exists
         * because this handler's own stock loop resolves its variant as
         * `ProductVariant::where('id', $variant_id)->where('product_id', $product_id)` -- the
         * caller's own two values, with `ProductVariant` scoped by nothing -- so scoping the
         * product would not have scoped the variant.
         *
         * MEASURED on the sibling API route before this guard existed: a store-A cart row
         * naming store B's variant product took store B's `product_variants.stock` from 50 to
         * 43 on an ordinary checkout. The row reaches `carts` from any writer that is not
         * `add-cart` -- two vendored module routes write `product_id` straight from the
         * request (S30/S32) -- so closing the cart entry does not retire this guard.
         */
        if ($this->basketHasForeignProduct($products, $store)) {
            return $this->gatewayReturnForeignProductRefusal($request, 'khalti');
        }
        $prodduct_id_array = [];
        if (!empty($products)) {
            /*
             * D-13. Decrements applied by the loop below, so they can be GIVEN BACK when a
             * later line makes this handler return early. Before this, each of the three
             * in-loop `return $this->error(...)` exits left every line already processed
             * decremented, with Khalti's money captured and no order row to show for it.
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
                        $variationOptions = explode(',', (string) ($ProductStock->variation_option ?? ''));   // P1-PAY-01: null-safe; a bare deref here throws ErrorException
                        $option = in_array('manage_stock', $variationOptions);
                        if (!empty($ProductStock)) {
                            if($option == true)
                            {
                                /*
                                 * `false` is $rejectOnShortfall: on a shortfall the trait re-runs the decrement
                                 * with overselling allowed, which is what the raw `stock - qty` did, and logs it at
                                 * critical. Refusing is not available -- Khalti has already captured the money by the
                                 * time this runs.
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

                            return $this->error(['message' => __('Product not found .')]);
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
            // P1-SEC-24. The id is the AUTHENTICATED buyer's (it was the stored checkout state's), and a Customer belongs to one
            // store (customers.store_id), so this reaches that buyer's own basket. The earlier note here said StoreScope adds a
            // store predicate for every principal that reaches this line; that was measured with actingAs($customer, 'customers'),
            // which also makes `customers` the DEFAULT guard and so resolves a tenant. In production the default guard is `web`, a
            // storefront request resolves none, and with null_tenant 'open' the scope adds nothing -- do not rely on it.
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

        $theme_name = !empty(APP_THEME()) ? APP_THEME() : env('DATA_INSERT_APP_THEME');

        /*
         * D-13. THE VERIFICATION USED TO BE PERFORMED HERE and is now performed ABOVE the stock
         * loop; see the block that starts "THE PAYMENT IS VERIFIED BEFORE THE STOCK MOVES" for
         * why, and P1-PAY-03 there for why the amount Khalti is asked about is the SERVER's
         * (`cartlist_final_price` from the stored state) rather than `$payload['amount']`.
         *
         * `$khaltiVerification`, `$khaltiUnverifiable`, `$response`, `$token`, `$serverPayable`
         * and `$expectedPaisa` all come from that one call. Khalti is asked EXACTLY ONCE per
         * return -- asserted, because a hoist that left the old call in place would double every
         * verify request and is the obvious way to get this wrong.
         *
         * THE CONDITION BELOW IS NOW ALWAYS TRUE at this point: REJECTED returned above, so only
         * VERIFIED and UNVERIFIABLE reach here. It is deliberately left standing rather than
         * unwrapped -- unwrapping it would re-indent ~350 lines of order, billing, coupon, tax and
         * notification writing and make the diff unreviewable, for no behavioural gain. Its
         * trailing `else` is unreachable and kept for the same reason.
         */
        if($khaltiVerification->isVerified() || $khaltiUnverifiable)
        {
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
         * GAP-143 (a): `orders.product_price` WAS ASSIGNED HERE FROM `$final_sub_total_price`, the cart's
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
        }else{
            if (module_is_active('RewardClubPoint') && isset($requests_data['club_point_is_active']) && $requests_data['club_point_is_active'] == 'on') {
                $customerDetail = Customer::find($customer_id);
                $rewardSetting = getAdminAllSetting($store->created_by,$store->id) ?? null;
                $saveRewardPrice = RewardPointDiscount::for((float) ($customerDetail->total_club_point ?? 0), $rewardSetting);
                if ($planShippingMethod == "on") {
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
         * WHAT ACTUALLY HAPPENS HERE, and it is the opposite of the sentence above in BOTH of its
         * clauses: khalti IS in ENFORCED_PAYMENT_TYPES, and this handler DOES record a verification (see
         * the paragraph below). So an order here is Paid only when a verification exists for this
         * checkout AND the captured amount reconciles against the order total -- the enforced-type
         * comparison in PaymentVerificationService. Without a record it is PENDING. This gateway is the
         * best-guarded of its family on amount, which is why the stale claim that nothing changes here
         * was the most misleading of the seven copies.
         * Pinned by tests/Feature/Commerce/PaymentStatusDerivationTest.php and
         * tests/Feature/Commerce/UnverifiedGatewayStaysPendingTest.php, so the claim above is checkable
         * rather than another comment to trust.
         */
        /*
         * RECORDING IS WHAT MAKES A VERIFIED KHALTI ORDER PAID AGAIN. Until this line Khalti
         * verified against the provider and recorded NOTHING, so after the no-record rule landed
         * in resolveOrderPaymentStatus() every Khalti order -- including genuinely captured ones --
         * was written Pending. That was a commercial regression introduced by the P1-PAY-03
         * default inversion, not a decision; this closes it on the only ground D2 accepts, a
         * provider-side confirmation of the server's own amount.
         *
         * RECORDED ONE LINE ABOVE ITS CONSUMER, AND THE POSITION IS THE CONTROL. The first cut
         * recorded it beside the verify call, ~70 lines up. An independent review showed two
         * things wrong with that, and the second is the one that mattered:
         *
         *   1. recordVerification() writes to the SESSION and nothing else clears it, so any
         *      THROW between there and here leaves a usable record behind for the next request.
         *      Laravel renders the 500 inside the pipeline, so the session is saved.
         *
         *      THE EXAMPLE THIS ONCE GAVE IS SPENT. It named the RewardClubPoint branch below,
         *      which divided by `$rewardSetting['reward_points'] ?? 0` on a caller-influenced
         *      path. As of the P5-9 loyalty slice (2026-11-17) that division is
         *      App\Support\Money\RewardPointDiscount and cannot throw. Reason 2 stands on its
         *      own and is why this control stays; do not re-derive it from the reward path.
         *
         *   2. THE UNVERIFIABLE BRANCH CONSUMES WHATEVER IS IN THE SESSION. gatewayReturnPaymentStatus()
         *      calls consumeVerification() unconditionally, so a stray khalti record from an
         *      earlier aborted request would have made the reconciliation order PAID -- the exact
         *      opposite of what that branch's own comment asserts. A comment is not an invariant;
         *      recording here makes it one, because on the unverifiable path nothing has been put
         *      in the session on this request at all.
         */
        if ($khaltiVerification->isVerified()) {
            $this->gatewayReturnVerifier()->recordVerification(
                'khalti',
                $khaltiVerification,
                $serverPayable,
                $this->checkoutNonceOf($requests_data)
            );
        }

        $order->payment_status = $this->gatewayReturnPaymentStatus(
            $requests_data['payment_type'] ?? null,
            $order->final_price,
            __METHOD__,
            $this->checkoutNonceOf($requests_data)
        );
        $order->delivery_id = \App\Support\Shipping\OrderShippingMethod::idForStore($requests_data['method_id'] ?? 0, $store->id ?? 0, 'KhaltiPaymnetController'); // P04-RET-01: the posted method_id, judged against the store this order is written for. Twelve writers stored it unvalidated, so an order could record another tenant's shipping method -- CarrierPerformance's header measured it and F263 closed only the quote paths. OrderShippingMethodOwnershipTest.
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
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentOrderStore($order, $slug , $request);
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
            $order_array['coupon']['discount_string'] = $discount_string;
            $order_array['coupon']['price'] = SetNumber($coupon_data['coupon_final_amount'] ?? 0);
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
        if($requests_data['tax_id_value'] ?? ''){
            $taxes = TaxMethod::where('tax_id',$request['tax_id_value'])->where('store_id', $store->id)->orderBy('priority', 'asc')->get();
            $other_info = is_string($requests_data['billing_info']) ? json_decode($requests_data['billing_info']) : $requests_data['billing_info'];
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
                $resp = Utility::sendEmailTemplate('Order Created', $order_email, $dArr, $owner,$store, $order_id);
                $resp1=Utility::sendEmailTemplate('Order Created For Owner', $owner_email, $dArr,$owner, $store, $order_id);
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
                    $variationOptions = explode(',', (string) ($variant_data->variation_option ?? ''));   // P1-PAY-01: null-safe; a bare deref here throws ErrorException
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

        if (!empty($order) && !empty($OrderBillingDetail)) {

            $order_array['order_id'] = $order->id;

            /*
             * P1-SEC-22 (f). KHALTI WAS THE ONE GATEWAY THAT LEFT THE GUEST'S CART ROWS BEHIND, and the
             * task row had the mechanism backwards: it said the other gateways "end with the cookie clear"
             * and Khalti does not. MEASURED, the opposite is true. Eight host sites run
             *
             *     $cart = Cookie::get('cart'); Cart::forGuestCookie($cart)->delete();
             *
             * (PaymentService:3053, PaymentController:2982, AuthorizeNet:1179, PayU:881, NMI:1221,
             * Easebuzz:1026, PaiementPro:991, CinetPay:1043) -- they DELETE the rows, and the cookie poke
             * those four still carry is COMMENTED OUT as the older, weaker idiom. Khalti did only the poke.
             *
             * The cookie holds a guest's `cookie_session_id` (Cart.php:218-228), so poking it to `'[]'`
             * makes the basket unreachable from the browser but leaves the rows in `carts` -- where they
             * sit as ABANDONED-CART rows for an order that was in fact paid. A merchant chasing abandoned
             * baskets would chase a customer who had already bought. The delete is added here so all nine
             * agree; the poke is kept because Khalti's client navigates from a JSON response rather than a
             * redirect and nothing establishes that it is redundant there.
             */
            $guestCartCookie = \Cookie::get('cart');
            Cart::forGuestCookie($guestCartCookie)->delete();

            $cart_array = [];
            $cart_json = json_encode($cart_array);
            \Cookie::queue('cart', $cart_json, 1440);
            /*
             * P1-PAY-03. THE ORDER EXISTS SO IT CAN BE RECONCILED; THE SHOPPER IS NOT TOLD IT
             * SUCCEEDED. Reached only when the verify call could not be completed, so this server
             * does not know whether money moved. The order was written above (Pending), the
             * basket was cleared, and the buyer gets the same failure response the old `else`
             * returned -- the difference is that there is now a row for a merchant to settle
             * against instead of a charge with no record. No thank-you page and no
             * OrderCompleteBinding: this buyer is not being sent to one.
             */
            if (! $khaltiVerification->isVerified()) {
                \Illuminate\Support\Facades\Log::critical('Khalti order written for RECONCILIATION: the gateway could not be asked whether money moved', [
                    'site' => __METHOD__,
                    'order_id' => $order->id,
                    'store_id' => $order->store_id,
                    'expected_total' => (string) $serverPayable,
                    'reason' => $khaltiVerification->reason,
                ]);

                return redirect()->back()->with('error', __('Transaction has been failed'));
            }

            $arr = [
                'data' => $order->product_order_id,
                'status_code' => $khaltiResponse['status_code'] ?? 0,
                'store_complete'=>route('order.complete',$slug),
            ];
            \Session::put('khalti_order_id', $order->product_order_id);
            /*
             * P1-ORD-13 FOLLOW-UP. Khalti was the ONE thank-you-page producer with no binding, so
             * its buyers were left on the P1-ORD-08 double refusal: `khalti_order_id` holds the
             * NUMBER, and two orders placed in one store in one second share it, so
             * soleStoreOrderByNumber() refuses and both buyers are sent back to the landing page
             * having just paid. The order is created in the buyer's own session by this handler, so
             * the primary key is recordable here exactly as it is at the other nine sites.
             */
            \App\Services\OrderCompleteBinding::remember($order->id);
            return $arr;
        } else {
            return $this->error(['message' => __('Somthing went wrong.')]);
        }
    } else {
        return redirect()->back()->with('error', __('Transaction has been failed'));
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
