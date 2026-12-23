<?php

namespace App\Http\Controllers;

use App\Events\AddRewardClubPoint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use App\Events\AddAdditionalFields;
use App\Events\CinetPayPayment;
use App\Http\Controllers\Api\ApiController;
use App\Models\ActivityLog;
use App\Models\Cart;
use App\Models\City;
use App\Models\User;
use App\Models\Order;
use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\OrderBillingDetail;
use App\Models\OrderCouponDetail;
use App\Models\OrderNote;
use App\Models\OrderTaxDetail;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\Store;
use App\Models\TaxMethod;
use App\Models\UserCoupon;
use App\Models\Utility;
use App\Facades\ModuleFacade as Module;
use Illuminate\Support\Facades\Cache;
use App\Traits\ApiResponser;
use Illuminate\Support\Facades\Cookie;

use App\Http\Controllers\Concerns\GuardsPlanActivation;
use App\Http\Controllers\Concerns\GuardsGatewayReturn;
use App\Support\Money\RewardPointDiscount;

class CinetPayController extends Controller
{
    use GuardsPlanActivation;
    use GuardsGatewayReturn;
    use \App\Http\Controllers\Concerns\ResolvesPartialPaymentDeposit;
    /* P1-ORD-02: a pending balance is flipped to paid only for the customer who owes it. */
    use \App\Http\Controllers\Concerns\ResolvesPendingPartialPayment;

    use ApiResponser;

    /*
     * D-13 / S32. The three raw read-modify-write stock decrements in `getProductStatus()` now go
     * through this trait's `decrementStockOrFail()`, which performs the same subtraction as one
     * atomic conditional UPDATE and, crucially for this slice, RECORDS it so that
     * `restoreStockDecrements()` can give it back when a later cart line makes the handler abandon
     * the checkout.
     *
     * WHAT THIS DOES NOT DO, stated because the gap matters. It does not close the unverified
     * decrement: this handler still decrements before the payment is known to have succeeded, and
     * it cannot be made to wait, because nothing in the schema records that an order consumed
     * stock, so a decrement deferred to confirmation would simply never be taken
     * (`docs/development/phase-2/E13-STOCK-EVIDENCE-ANALYSIS.md`). What it does is bound the
     * damage: every unit taken is now accounted for and reversible, so an abandoned checkout
     * gives the stock back instead of consuming it silently.
     */
    use \App\Http\Controllers\Concerns\AppliesCartStockChanges;

    public function planPayWithCinetpay(Request $request)
    {
        $payment_setting = getSuperAdminAllSetting();

        $currency = isset($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'XOF';

        if ($currency != "XOF") {
            return redirect()->back()->with('error', __('Currency are not supported .'));

        } else {


            $planID = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);

            $plan = Plan::find($planID);
            $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
            $user = \Auth::user();

            if ($plan) {
                /* Declared with the try so the catch can always read it: the compensation is gated
           on whether the ORDER was written, not on whether anything threw. */
        $ssOrderWritten = false;

        try {

                    $price = $plan->price;
                    if (!empty($request->coupon)) {
                        $coupons = $this->planCouponForRecording($request->coupon);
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
                    $merchant_id = isset($payment_setting['cinet_pay_site_id']) ? $payment_setting['cinet_pay_site_id'] : '';
                    $cinet_pay_api_key = isset($payment_setting['cinet_pay_api_key']) ? $payment_setting['cinet_pay_api_key'] : '';
                    $call_back = route('plan.get.cinetpay.notify', ['plan_id' => $plan->id, 'coupon_code' => $request->coupon_code, 'amount' => $price]) . '?_token=' . csrf_token();
                    $returnURL = route('plan.cinetpay.return') . '?_token=' . csrf_token();

                    $transaction_id = strtoupper(str_replace('.', '', uniqid('', true)));
                    $cinetpay_data = [
                        "amount" => $price,
                        "currency" => !empty($currency) ? $currency : '',
                        "apikey" => $cinet_pay_api_key,
                        "site_id" => $merchant_id,
                        "transaction_id" => $transaction_id,
                        "description" => "Api PHP",
                        "return_url" => $returnURL,
                        "notify_url" => $call_back,
                        "metadata" => "REF-" . time(),
                        'customer_surname' => $user->name,
                        'customer_name' => $user->name,
                        'customer_email' => $user->email,
                    ];

                    if (! $this->planPurchaseIsWrittenDown('CinetPay', $transaction_id, $user, $plan, $coupons ?? null, $price, $currency)) {
                        return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
                    }

                    $curl = curl_init();

                    curl_setopt_array($curl, array(
                        CURLOPT_URL => 'https://api-checkout.cinetpay.com/v2/payment',
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_ENCODING => "",
                        CURLOPT_MAXREDIRS => 10,
                        CURLOPT_TIMEOUT => 45,
                        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                        CURLOPT_CUSTOMREQUEST => 'POST',
                        CURLOPT_POSTFIELDS => json_encode($cinetpay_data),
                        /*
                         * TLS VERIFICATION IS ON, AND BOTH HALVES ARE PASSED EXPLICITLY. `#137` audit; owner
                         * ruling 2026-12-04: *"Require valid certificate verification for payment and settlement
                         * channels. Do not disable certificate validation as a compatibility workaround. Use
                         * provider-supported trust configuration."* This site set `CURLOPT_SSL_VERIFYPEER => 0`, so any interceptor
                         * could present their own certificate and both read the merchant's credential and REWRITE
                         * the answer. libcurl's defaults are already these two values, but a default is not
                         * evidence: `Tests\Unit\Security\OutboundTlsVerificationCensusTest` reads this source, and
                         * `VERIFYHOST` is the half that would otherwise be silently absent. No `CURLOPT_CAINFO` is
                         * set, so the trust anchor is the operating system's own store -- the provider-supported
                         * configuration, and the one thing a deployment can manage without a code change.
                         */
                        CURLOPT_SSL_VERIFYPEER => true,
                        CURLOPT_SSL_VERIFYHOST => 2,
                        CURLOPT_HTTPHEADER => array(
                                "content-type:application/json"
                            ),
                    ));

                    $response = curl_exec($curl);
                    $err = curl_error($curl);
                    curl_close($curl);

                    $response = json_decode($response);

                    if (isset($response->code) && $response->code == '201') {
                        $payment_link = $response->data->payment_url; // Retrieving the payment URL
                        //Then redirect to the payment page
                        return redirect($payment_link);
                    } else {
                        return redirect()
                            ->route('plan.index', \Illuminate\Support\Facades\Crypt::encrypt($plan->id))
                            ->with('error', $response->message ?? 'Something went wrong.');
                    }
                } catch (\Exception $e) {
                    return redirect()->route('plan.index')->with('error', __($e->getMessage()));
                }
            } else {
                return redirect()->back()->with('error', __('Something went wrong.'));
            }
        }
    }

    public function Payment(Request $request)
    {

        $transaction_id = strtoupper(str_replace('.', '', uniqid('', true)));
        $cinetpay_data = [
            "amount" => $request['amount'],
            "currency" => $request['currency'],
            "apikey" => env("APIKEY"),
            "site_id" => env("SITE_ID"),
            "transaction_id" => $transaction_id,
            "description" => "TEST-Laravel",
            "return_url" => route('return_url'),
            "notify_url" => route('notify_url'),
            "metadata" => "user001",
            'customer_surname' => "test",
            'customer_name' => "test test",
            'customer_email' => "user@gmail.com",
            'customer_phone_number' => '9658745214',
            'customer_address' => 'abu dhabi',
            'customer_city' => 'texas',
            'customer_country' => 'BF',
            'customer_state' => 'USA',
            'customer_zip_code' => '123456',
        ];

        $curl = curl_init();

        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://api-checkout.cinetpay.com/v2/payment',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => "",
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($cinetpay_data),
            /*
             * TLS VERIFICATION IS ON, AND BOTH HALVES ARE PASSED EXPLICITLY. `#137` audit; owner
             * ruling 2026-12-04: *"Require valid certificate verification for payment and settlement
             * channels. Do not disable certificate validation as a compatibility workaround. Use
             * provider-supported trust configuration."* This site set `CURLOPT_SSL_VERIFYPEER => 0`, so any interceptor
             * could present their own certificate and both read the merchant's credential and REWRITE
             * the answer. libcurl's defaults are already these two values, but a default is not
             * evidence: `Tests\Unit\Security\OutboundTlsVerificationCensusTest` reads this source, and
             * `VERIFYHOST` is the half that would otherwise be silently absent. No `CURLOPT_CAINFO` is
             * set, so the trust anchor is the operating system's own store -- the provider-supported
             * configuration, and the one thing a deployment can manage without a code change.
             */
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => array(
                    "content-type:application/json"
                ),
        ));
        $response = curl_exec($curl);
        $err = curl_error($curl);
        curl_close($curl);

        //On recupère la réponse de CinetPay
        $response_body = json_decode($response, true);
        if ($response_body['code'] == '201') {
            $payment_link = $response_body["data"]["payment_url"]; // Retrieving the payment URL
            //Recording information in the database
            //Then redirect to the payment page
            return redirect($payment_link);
        } else {
            return back()->with('info', 'Une erreur est survenue.  Description : ' . $response_body["description"]);
        }

    }

    //api configuration notification
    public function notify_url(Request $request)
    {
        /* 1- Recovery of parameters posted on the URL by CinetPay
         * https://docs.cinetpay.com/api/1.0-fr/checkout/notification#les-etapes-pour-configurer-lurl-de-notification
         * */
        if (isset($request->cpm_trans_id)) {
            // Using your transaction identifier, check that the order has not yet been processed
            $VerifyStatusCmd = "1"; // status value to retrieve from your database
            if ($VerifyStatusCmd == '00') {
                //The order has already been processed
                // Scarred you script
                die();
            }

            /* 2- Otherwise, we check the status of the transaction in the event of a payment attempt on CinetPay
             * https://docs.cinetpay.com/api/1.0-fr/checkout/notification#2-verifier-letat-de-la-transaction */
            $cinetpay_check = [
                "apikey" => env("APIKEY"),
                "site_id" => $request->cpm_site_id,
                "transaction_id" => $request->cpm_trans_id
            ];

            $response = $this->getPayStatus($cinetpay_check); // call query function to retrieve status

            //We get the response from CinetPay
            $response_body = json_decode($response, true);
            if ($response_body['code'] == '00') {
                /* correct, on délivre le service
                 * https://docs.cinetpay.com/api/1.0-fr/checkout/notification#3-delivrer-un-service*/
                echo 'Congratulations, your payment has been successfully completed';

            } else {
                // transaction a échoué
                echo 'Failure, code:' . $response_body['code'] . ' Description' . $response_body['description'] . ' Message: ' . $response_body['message'];
            }
            // Update the transaction in your database
            /*  $order->update(); */
        } else {
            print ("cpm_trans_id non found");
        }
    }

    public function return_url(Request $request)
    {
        $payment_setting = getSuperAdminAllSetting();
        $currency = isset($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'XOF';
        /* 1- recuperation des données postées par CinetPay
         * https://docs.cinetpay.com/api/1.0-fr/checkout/retour#les-etapes-pour-configurer-lurl-de-retour */
        if (isset($request->transaction_id) || isset($request->token)) {
            $payment_setting = getSuperAdminAllSetting();
            /* 2- on vérifie l'état de la transaction sur CinetPay ou dans notre base de donnée
             * https://docs.cinetpay.com/api/1.0-fr/checkout/notification#2-verifier-letat-de-la-transaction */
            $merchant_id = isset($payment_setting['cinet_pay_site_id']) ? $payment_setting['cinet_pay_site_id'] : '';
            $cinet_pay_api_key = isset($payment_setting['cinet_pay_api_key']) ? $payment_setting['cinet_pay_api_key'] : '';
            $cinetpay_check = [
                "apikey" => $cinet_pay_api_key,
                "site_id" => $merchant_id,
                "transaction_id" => $request->transaction_id
            ];

            /*
             * ═══════════════════════════════════════════════════════════════════════════════════
             * ONE CINETPAY TRANSACTION, ONE PLAN ACTIVATION — `GAP-440`, closed because of `J28`.
             * ═══════════════════════════════════════════════════════════════════════════════════
             *
             * `$user` and `$plan` are resolved HERE rather than after the outbound call, which is
             * the only change to this handler's own logic: the guard needs both, and it must run
             * BEFORE the call. Neither read has a side effect.
             *
             * WHY NOW. Replaying this return used to RESET the merchant's expiry to
             * `now() + 1 month`, so a merchant with time left LOST it — self-harming, which is why
             * `GAP-440` could sit open as a structural finding. Owner ruling `J28` (2026-12-02)
             * made `App\Support\Saas\RenewalAnchor` measure a same-plan assignment from the stored
             * expiry while it is still in the future, so the identical replay now ADDS a month.
             * The surface became profitable and repeatable on the same day.
             *
             * WHY ABOVE `getPaymentStatus()`. Three reasons, all in the trait's own docblock: a
             * known-spent reference should not cost an outbound call; the refusal is then
             * REACHABLE FROM A TEST, which a guard behind a raw `curl_exec` to
             * api-checkout.cinetpay.com is not; and nothing about the reference's meaning depends
             * on the verification — it is the value this handler is about to ask CinetPay about.
             *
             * WHY THE SHARED METHOD AND NOT A LOCAL CHECK. A private copy is what produced this
             * family's sharpest member (Paystack's own arm was the one without the period bound),
             * and `OzowController`/`SenangPayController` each carry a bare
             * "already recorded -> report success" copy that strands a buyer whose entitlement
             * never landed. The shared method brings the period gate, the different-plan refusal,
             * the cross-account refusal, the `J28` anchor on the repair and the locale sweep over
             * `payment_type` with it.
             *
             * Driven by `tests/Feature/Security/PlanActivationRailguardTest`.
             */
            $user = \Auth::user();
            $cinetpayReference = $request->transaction_id;
            // CinetPay brings back the transaction and nothing else, so the plan is the one written down for it.
            $purchase = $this->planPurchaseWrittenDown('CinetPay', $cinetpayReference);
            $plan = Plan::find($purchase->plan_id ?? null);
            $coupanCode = $purchase->coupon_code ?? null;

            $planActivationReplay = $this->refusePlanActivationReplay(
                'CinetPay',
                $cinetpayReference,
                $plan,
                $user
            );

            if ($planActivationReplay !== null) {
                return $planActivationReplay;
            }

            if (($refusal = $this->refuseUnknownPlanPurchase('CinetPay', $cinetpayReference, $purchase, $plan, $user)) !== null) {
                return $refusal;
            }

            // appel fonction de requête pour récupérer le statut chez CinetPay
            $response = $this->getPaymentStatus($cinetpay_check);
            //On recupère la réponse de CinetPay
            $response_body = json_decode($response, true);
            // Server-owned: was `$request->amount`.
            //
            // HAND-CLASSIFIED THIS CYCLE, and it resolves onto the SAFE side: this handler was
            // previously recorded as "not hand-verified". It calls $this->getPaymentStatus()
            // against CinetPay and gates on $response_body['code'] == '00' a few lines below, so
            // a forged return cannot activate a plan and it is NOT on the config/payments.php
            // map. Only the RECORDED price changes.
            //
            // AND THAT SENTENCE WAS TRUE ABOUT FORGERY AND SILENT ABOUT REPLAY, which is the
            // correction `GAP-440` asks every one of these ten licensing comments for. The
            // provider check above answers "did somebody pay this transaction", never "has this
            // transaction already been spent" -- so re-opening this URL activated the plan again,
            // every time. The replay half is now closed by refusePlanActivationReplay() above.
            // AND THE PLAN IS BOUND TO THE TRANSACTION since 2026-12-22: it comes from the row
            // planPayWithCinetpay() wrote before CinetPay was contacted, so paying for the
            // cheapest plan and naming the dearest on the first return no longer works.
            $getAmount = $this->serverOwnedPlanPrice($plan, $coupanCode);
            $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
            if ($response_body['code'] == '00') {
                if (($refusal = $this->refuseSpentPlanPurchase('CinetPay', $purchase, $user, $cinetpayReference)) !== null) {
                    return $refusal;
                }

                $order = new PlanOrder();
                $order->order_id = $orderID;
                $order->name = $user->name;
                $order->card_number = '';
                $order->card_exp_month = '';
                $order->card_exp_year = '';
                $order->plan_name = $plan->name;
                $order->plan_id = $plan->id;
                $order->price = $getAmount;
                $order->price_currency = $currency;
                /*
                 * THE PROVIDER'S OWN TRANSACTION ID, AND IT IS WHAT MAKES THE GUARD ABOVE REAL.
                 *
                 * This read `$order->txn_id = time();` and then OVERWROTE it with
                 * `$order->txn_id = '';` three lines later, so nothing identifying the payment was
                 * ever stored and `existingPlanOrderForProviderTxn()` would have had nothing to
                 * find. That is not a smaller defect than a missing guard -- it is the same one
                 * wearing a guard: measured on Tap, the whole replay suite stayed green with the
                 * guard in place and `txn_id` back at `''`.
                 *
                 * It is the SAME local the guard is keyed on, deliberately, so the recorded value
                 * cannot drift away from the looked-up one.
                 * `PlanActivationReplayGuardTest::test_each_guarded_handler_records_the_very_reference_it_keys_on`
                 * derives its handler set from every file calling the guard and asserts exactly
                 * that, so this line cannot be reverted quietly.
                 */
                $order->txn_id = (string) $cinetpayReference;
                $order->payment_type = 'CinetPay';
                $order->payment_status = 'success';
                $order->receipt = '';
                $order->user_id = $user->id;
                $order->save();

                $this->recordPlanCouponRedemption($this->planCouponForPricing($coupanCode), $user, $order->order_id);

                $assignPlan = $user->assignPlan($plan->id);
                if ($assignPlan['is_success']) {
                    \App\Services\PlanPurchaseIntent::attachOrder('CinetPay', $purchase->reference, $order->id);

                    return redirect()->route('plan.index')->with('success', __('Plan activated Successfully.'));
                } else {
                    return redirect()->route('plan.index')->with('error', __($assignPlan['error']));
                }
            } else {
                /* correct, on redirige le client vers la page souhaité */
                return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
            }
        } else {
            return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
        }
    }

    /**
     * ASK CINETPAY WHETHER THIS TRANSACTION WAS PAID. ONE LINE, AND THAT IS THE FIX.
     * =============================================================================================
     *
     * THIS METHOD USED TO OPEN A RAW `curl_init()` ON `api-checkout.cinetpay.com`, AND THAT MADE
     * THE REQUIRED FEATURE GATE CALL A LIVE PAYMENT PROVIDER ON EVERY RUN. `Http::fake()` cannot
     * see a raw handle and there was nothing in the container to replace, so
     * `PlanActivationRailguardTest::test_a_first_arrival_is_not_refused_by_the_guard` -- whose
     * whole subject is that a FIRST arrival is *not* refused by the replay guard, so it must reach
     * this line -- POSTed `apikey`, `site_id` and `transaction_id` from test fixtures to CinetPay
     * on every run. Measured 2026-12-05 with a zero-egress probe: once per run, and the five
     * plan-rail classes' 147 tests all passed with the answer replaced by a canned string.
     *
     * CLAUDE.md §3's recorded remedy -- *choose an input refused BEFORE the outbound call* -- is
     * right in general and WRONG for that test, because making it refused deletes the thing it
     * measures. So the rail became doubleable instead, which is what
     * {@see \App\Services\CinetPayTransactionVerifier} is, and what
     * `KhaltiPaymnetController`'s `app(Khalti::class)` already was.
     *
     * RESOLVED FROM THE CONTAINER, NOT `new`. `new` would pass every source-level assertion and be
     * exactly as undoubleable as the raw handle was; `CinetPayVerificationSeamTest` therefore
     * drives a bound double through this method, and separately asserts that the REAL class is
     * what resolves when nobody binds one.
     *
     * THE TRANSPORT IS UNCHANGED and the `#137` TLS reasoning moved with it, into that class's own
     * docblock, where `Tests\Unit\Security\OutboundTlsVerificationCensusTest` reads the source it
     * is about. The two initiation arms above still carry their own copy, because they are their
     * own sites.
     *
     * THE SIGNATURE IS UNTYPED, as it was. The seam types its parameter `array`, which is what the
     * one caller ({@see self::return_url()}) passes; widening is not available here without
     * weakening the seam's contract, and narrowing this one would be a new refusal on a payment
     * return.
     */
    public function getPaymentStatus($data)
    {
        return app(\App\Services\CinetPayTransactionVerifier::class)->check($data);
    }

    public function returnBackToStore(Request $request, $slug)
    {

        return redirect()->route('landing_page', $slug);
    }

    public function getProductStatus(Request $request, $slug)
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
        if ($request->responsecode == 0) {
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
            $requests_data = $this->storedCheckoutState($request, 'cinetpay');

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
            if (! $this->claimGatewayReturn($request, 'cinetpay', $requests_data)) {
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
            $requests_data = $this->withdrawRedemptionFromASwitchedPrincipal($request, 'cinetpay', $requests_data);

            if (!empty($requests_data['method_id'])) {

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
             */
            $user = \App\Support\Commerce\StorePlan::ownerOf($store);
            if ($user && $user->type == 'admin') {
                $plan = Plan::find($user->plan_id);
            }
            if (module_is_active('PartialPayments')) {
                if ($plan && strpos($plan->modules, 'PartialPayments') !== false && \Auth::guard('customers')->user()) {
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
                    $coupon_email = $coupon?->PerUsesCouponCount() ?? [];
                    $i = 0;
                    foreach ($coupon_email as $email) {
                        if ($email == $request->billing_info['email']) {
                            $i++;
                        }
                    }

                    if (!empty($coupon->coupon_limit_user)) {
                        if ($i >= $coupon->coupon_limit_user) {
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
                    'CinetPayController::getProductStatus'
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
             * D-22 / F121. A BASKET LINE WHOSE PRODUCT OR VARIANT ROW IS GONE.
             *
             * MEASURED on this route's guest arm before this guard existed: a deleted product made
             * the return answer `ErrorException: Attempt to read property "id" on null`, and a
             * dangling variant reference `... property "variant" on null` -- the two unguarded
             * dereferences in `Cart::cart_list_cookie()` that the register names. Zero orders, and
             * no decrement, because the cart read precedes the loop
             * (tests/Feature/Security/GatewaySiblingMissingProductTest.php).
             *
             * THIS GATEWAY VERIFIES NOTHING, so `null` is passed where Khalti passes its
             * verification outcome, and that is the honest value rather than a placeholder:
             * `PaymentVerificationService` holds three provider verifiers and none of them is this
             * one, so every return here is "before proof of collection" by construction. The log
             * therefore records that the capture state is UNKNOWN rather than claiming it was not
             * collected -- this gateway may well have taken the money before redirecting.
             *
             * WHAT THIS FIXES IS THE 500, NOT THE LOST ORDER. Before: an unhandled exception, no
             * order, no decrement. After: a structured refusal, no order, no decrement. A customer
             * who has paid still has no order -- that half of D-22 is the owner's open decision --
             * but the failure is now a message and a `critical` log instead of a stack trace.
             */
            if ($this->basketHasMissingProductRow($store)) {
                return $this->gatewayReturnMissingProductRefusal($request, 'cinetpay', null, $this->serverPayableAmount($requests_data), $store);
            }

            $cartlist_final_price = 0;
            $final_price = 0;
            $tax_price = 0;
            // cart list api
            if (!auth('customers')->user()) {

                $response = Cart::cart_list_cookie($requests_data, $store->id);

                $response = json_decode(json_encode($response));
                $cartlist = (array) $response->data;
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
                        return $this->gatewayReturnForeignProductRefusal($request, 'cinetpay');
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
                $cart_list['customer_id'] = $customer_id;
                $request->merge($requests_data);
                $cartt = new ApiController();
                $cartlist_response = $cartt->cart_list($request, $slug);
                $cartlist = (array) $cartlist_response->getData()->data;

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
                        return $this->gatewayReturnForeignProductRefusal($request, 'cinetpay');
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
                $apply_coupon = (array) $apply_coupon_response->getData()->data;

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
                } else {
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
                return $this->gatewayReturnQuantityRefusal($request, 'cinetpay');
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
                return $this->gatewayReturnForeignProductRefusal($request, 'cinetpay');
            }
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

            /*
             * D-13. Decrements applied by the loop below, so they can be GIVEN BACK when a later
             * line makes this handler return early. Before this, each of the three in-loop
             * `return $this->error(...)` exits left every line already processed decremented, with
             * CinetPay's money captured and no order row to show for any of it.
             */
            $appliedStockChanges = [];

            if (!empty($products)) {
                foreach ($products as $key => $product) {
                    $prodduct_id_array[] = $product->product_id;

                    $product_id = $product->product_id;
                    $variant_id = $product->variant_id;
                    $qtyy = !empty($product->qty) ? $product->qty : 0;

                    $Product = Product::where('id', $product_id)->first();
                    $datas = Product::find($product_id);
                    if (($settings['stock_management'] ?? null) === 'on') {
                        if (!empty($product_id) && !empty($variant_id) && $product_id != 0 && $variant_id != 0) {
                            $ProductStock = ProductVariant::where('id', $variant_id)->where('product_id', $product_id)->first();
                            $variationOptions = explode(',', (string) ($ProductStock->variation_option ?? ''));   // P1-PAY-01: null-safe; a bare deref here throws ErrorException
                            $option = in_array('manage_stock', $variationOptions);
                            if (!empty($ProductStock)) {
                                if ($option == true) {
                                    /*
                                     * `false` is $rejectOnShortfall, and it is what makes this
                                     * bit-identical to the subtraction it replaces: on a shortfall
                                     * the trait re-runs the decrement with overselling allowed,
                                     * exactly as the raw `stock - qty` did, and logs it at
                                     * critical. Refusing here is not available -- CinetPay has
                                     * already captured the money by the time this runs, so
                                     * abandoning the basket would lose a paid order.
                                     */
                                    $this->decrementStockOrFail($appliedStockChanges, 'variant', $ProductStock, $qtyy, false);

                                    if ($ProductStock->stock <= $ProductStock->low_stock_threshold) {
                                        if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_low_stock", json_decode($settings['notification'] ?? '[]'))) {
                                            if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                                Utility::variant_low_stock_threshold($product, $ProductStock, $settings);
                                            }

                                        }
                                    }
                                    if ($ProductStock->stock <= ($settings['out_of_stock_threshold'] ?? '0')) {
                                        if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_out_of_stock", json_decode($settings['notification'] ?? '[]'))) {
                                            if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                                Utility::variant_out_of_stock($product, $ProductStock, $settings);
                                            }
                                        }
                                    }
                                } else {
                                    // The variant row exists but is not stock-managed, so the
                                    // PARENT product is decremented through `$datas`.
                                    $this->decrementStockOrFail($appliedStockChanges, 'product', $datas, $qtyy, false);
                                    if ($datas->product_stock <= $datas->low_stock_threshold) {
                                        if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_low_stock", json_decode($settings['notification'] ?? '[]'))) {
                                            if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                                Utility::variant_low_stock_threshold($product, $datas, $settings);
                                            }

                                        }
                                    }
                                    if ($datas->product_stock <= ($settings['out_of_stock_threshold'] ?? '0')) {
                                        if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_out_of_stock", json_decode($settings['notification'] ?? '[]'))) {
                                            if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                                Utility::variant_out_of_stock($product, $datas, $settings);
                                            }
                                        }
                                    }
                                    if ($datas->product_stock <= ($settings['out_of_stock_threshold'] ?? '0') && $datas->stock_order_status == 'notify_customer') {
                                        //Stock Mail
                                        $order_email = $billing['email'];
                                        $owner = User::find($store->created_by);
                                        $ProductId = '';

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
                                            $msg = __("Dear,$customer_name .Hi,We are excited to inform you that the product you have been waiting for is now back in stock.Product Name: :$Product->name. ");
                                            $resp = Utility::SendMsgs('Stock Status', $mobile_no, $msg);
                                        } catch (\Exception $e) {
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
                                if ($Product->product_stock <= $Product->low_stock_threshold) {
                                    if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_low_stock", json_decode($settings['notification'] ?? '[]'))) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::low_stock_threshold($Product, $settings);
                                        }
                                    }
                                }

                                if ($Product->product_stock <= ($settings['out_of_stock_threshold'] ?? '0')) {
                                    if (!empty(json_decode($settings['notification'] ?? '[]')) && in_array("enable_out_of_stock", json_decode($settings['notification'] ?? '[]'))) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::out_of_stock($Product, $settings);
                                        }
                                    }
                                }

                                if ($Product->product_stock <= ($settings['out_of_stock_threshold'] ?? '0') && $Product->stock_order_status == 'notify_customer') {
                                    //Stock Mail
                                    $order_email = $billing['email'];
                                    $owner = User::find($store->created_by);
                                    $ProductId = '';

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
                                        $msg = __("Dear,$customer_name .Hi,We are excited to inform you that the product you have been waiting for is now back in stock.Product Name: :$Product->name. ");
                                        $resp = Utility::SendMsgs('Stock Status', $mobile_no, $msg);
                                    } catch (\Exception $e) {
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
                    Cart::forCustomer(auth('customers')->id())->where('product_id', $product_id)->where('variant_id', $variant_id)->where('store_id', $store->id)->delete();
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

            $product_order_id = '0' . date('YmdHis');
            $is_guest = 1;
            // F46. The AUTHENTICATED customer's id, never $request->customer_id. This is one of NINE byte-for-
            // byte copies of the same checkout block; see app/Services/PaymentService.php for the full
            // reasoning. The guest branch is untouched, and PosController is deliberately NOT changed -- it
            // uses the MERCHANT guard and the merchant legitimately picks the customer.
            $orderCustomerId = ! empty($request->customer_id) ? $request->customer_id : 0;
            if (auth('customers')->check()) {
                $orderCustomerId = auth('customers')->id();
                $product_order_id = $orderCustomerId . date('YmdHis');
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
                if ($plan->shipping_method == "on") {
                    $order->final_price = $final_sub_total_price;
                } else {
                    $order->final_price = $final_price;
                }
            } elseif (module_is_active('PartialPayments') && \Auth::guard('customers')->user() && (isset($settings['enable_partial_payment']) && $settings['enable_partial_payment'] == 'on')) {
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
                $basketTotalOwed = $plan->shipping_method == "on" ? $final_sub_total_price : $final_price;
                $order->final_price = $partialPaymentDeposit ?? $final_sub_total_price;
                \Workdo\PartialPayments\app\Models\OrderPartialPayments::OrderPartialPayments($order, $slug, $request);
            } else {
                if (module_is_active('RewardClubPoint') && isset($requests_data['club_point_is_active']) && $requests_data['club_point_is_active'] == 'on') {
                    $customerDetail = Customer::find($customer_id);
                    $rewardSetting = getAdminAllSetting($store->created_by, $store->id) ?? null;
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
                        $order->final_price = $final_price;
                    }
                }
            }
            event(new AddAdditionalFields($order, $request->all(), $store));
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
             * THIS PARAGRAPH USED TO SAY THE OPPOSITE OF WHAT THE CODE DOES, and the correction
             * matters because it is the paragraph a reviewer reads to decide whether this path is
             * safe. It said: "NO BEHAVIOUR CHANGES TODAY: this payment type is not in
             * ENFORCED_PAYMENT_TYPES, so the call returns exactly the 'Paid' the literal did."
             *
             * That was true when it was written and is now false. The owner's Phase 01 final
             * execution directive -- "any unverified gateway payment must remain Pending, never
             * Paid" -- INVERTED the default: PaymentVerificationService::resolveOrderPaymentStatus()
             * returns STATUS_PENDING when no verification record exists
             * (PaymentVerificationService.php, the `$verification === null` branch), and that
             * service's own docblock records that it superseded the very sentence quoted above.
             *
             * SO WHAT ACTUALLY HAPPENS HERE: nothing records a verification for this gateway, so
             * every order this handler writes is PENDING. `OrderObserver::created()` credits a
             * merchant wallet only for an order already Paid at creation, so no wallet is credited
             * -- which is the bound that keeps this handler's unverified-stock exposure (F90) from
             * being free paid goods. A merchant who confirms the capture with the provider marks it
             * Paid through the existing status workflow, and `OrderObserver::updated()` syncs the
             * wallet then.
             *
             * The behaviour is pinned by tests/Feature/Commerce/PaymentStatusDerivationTest.php and
             * tests/Feature/Commerce/UnverifiedGatewayStaysPendingTest.php, so the claim above is
             * checkable rather than another comment to trust.
             */
            $order->payment_status = $this->gatewayReturnPaymentStatus(
                $requests_data['payment_type'] ?? null,
                $order->final_price,
                __METHOD__
            );
            $order->delivery_id = \App\Support\Shipping\OrderShippingMethod::idForStore($requests_data['method_id'] ?? 0, $store->id ?? 0, 'CinetPayController'); // P04-RET-01: the posted method_id, judged against the store this order is written for. Twelve writers stored it unvalidated, so an order could record another tenant's shipping method -- CarrierPerformance's header measured it and F263 closed only the quote paths. OrderShippingMethodOwnershipTest.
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
                \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentOrderStore($order, $slug, $request);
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
            if ($requests_data['tax_id_value'] ?? '') {
                $taxes = TaxMethod::where('tax_id', $request['tax_id_value'])->where('store_id', $store->id)->orderBy('priority', 'asc')->get();
                $other_info = is_string($requests_data['billing_info']) ? json_decode($requests_data['billing_info']) : $requests_data['billing_info'];
                $country = !empty($other_info->delivery_country) ? $other_info->delivery_country : '';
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
            ActivityLog::order_entry([
                'customer_id' => $order->customer_id,
                'order_id' => $order->product_order_id,
                'order_date' => $order->order_date,
                'products' => $order->product_id,
                'final_price' => $order->final_price,
                'payment_type' => $order->payment_type,
                'store_id' => $order->store_id
            ]);
            $other_info = $request->billing_info;

            //Order Mail
            $order_email = $OrderBillingDetail->email ?? (!empty($other_info->email) ? $other_info->email : '');
            $owner = User::find($store->created_by);
            $owner_email = $owner->email;
            $order_id = \Crypt::encrypt($order->id);

            if (module_is_active('PreOrder') && \Auth::guard('customers')->user() && isset($requests_data['order_type']) && $requests_data['order_type'] == 'pre_order') {
                \Workdo\PreOrder\app\Models\PreOrderHistory::PreOrderHistory($order, $store, $request, $order_email);
            } else {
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
            }

            foreach ($products as $product) {
                $product_data = Product::find($product->product_id);

                if ($product_data) {
                    if ($product_data->variant_product == 0) {
                        if ($product_data->track_stock == 1) {
                            OrderNote::order_note_data([
                                'customer_id' => !empty($request->customer_id) ? $request->customer_id : '0',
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
                        $variationOptions = explode(',', (string) ($variant_data->variation_option ?? ''));   // P1-PAY-01: null-safe; a bare deref here throws ErrorException
                        $option = in_array('manage_stock', $variationOptions);
                        if ($option == true) {
                            OrderNote::order_note_data([
                                'customer_id' => !empty($request->customer_id) ? $request->customer_id : '0',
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
                'customer_id' => !empty($request->customer_id) ? $request->customer_id : '0',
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
            event(new CinetPayPayment($OrderBillingDetail, $order, $owner));

            if (!empty($order) && !empty($OrderBillingDetail)) {

                // $order_array['order_id'] = $order->id;
                // $cart_array = [];
                // $cart_json = json_encode($cart_array);
                // \Cookie::queue('cart', $cart_json, 1440);
                $cart = Cookie::get('cart');
                $cart = Cart::forGuestCookie($cart)->delete();

                if (auth('customers')->user()) {
                    event(new AddRewardClubPoint($requests_data, $order, $slug));
                }
                // P1-ORD-13: the thank-you page resolves the PRIMARY KEY this session placed, because
                // `product_order_id` is a bare timestamp two same-second orders in one store share --
                // the number alone showed one buyer the other's order, and after P1-ORD-08 refused both.
                \App\Services\OrderCompleteBinding::remember($order->id);
                return redirect()->route('order.complete', $slug)->with('data', $order->product_order_id);
            } else {
                return $this->error(['message' => 'Somthing went wrong.']);
            }
        } else {
            return redirect()->back()->with('error', __('Transaction Unsuccesfull'));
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
