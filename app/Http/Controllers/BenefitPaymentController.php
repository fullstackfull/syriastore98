<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\PlanUserCoupon;
use GuzzleHttp\Client;
use Exception;
use App\Models\PlanCoupon;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\Concerns\RefusesDeferredGateway;

use App\Http\Controllers\Concerns\GuardsPlanActivation;

class BenefitPaymentController extends Controller
{
    use GuardsPlanActivation;
    use RefusesDeferredGateway;

    //

    /** D-33: the gateway name in one place, so a call site cannot name the wrong one. */
    private function refuseDeferredGatewayPaidCheckoutOrNull($plan, $couponCode)
    {
        return $this->refuseDeferredGatewayCheckout('Benefit', $plan, $couponCode);
    }

    public function initiatePayment(Request $request)
    {
        
        $admin_payment_setting = getSuperAdminAllSetting();
        $secret_key = $admin_payment_setting['benefit_secret_key'];
        $objUser = Auth::user();
        $planID = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);
        $plan = Plan::find($planID);

        /*
         * D-33 — NO CHARGE IS MADE AT ALL. Owner correction, 2026-10-31.
         *
         * This refusal used to live only on the return, which meant the merchant reached tap, was
         * charged, came back and was told the method was unavailable -- money taken, nothing
         * given. Refusing here, before `$plan` is even priced for the outbound call, means the
         * provider is never contacted.
         */
        $benefitDeferredCheckout = $this->refuseDeferredGatewayPaidCheckoutOrNull($plan, $request->coupon);

        if ($benefitDeferredCheckout !== null) {
            return $benefitDeferredCheckout;
        }

        if ($plan) {
            $get_amount = $plan->price;
          
            try {
                if (!empty($request->coupon)) {
                    $coupons = PlanCoupon::whereRaw('BINARY `code` = ?', [$request->coupon])->where('is_active', '1')->first();
                    if (!empty($coupons)) {
                        $usedCoupun = $coupons->used_coupon();
                        $discount_value = ($plan->price / 100) * $coupons->discount;
                        $get_amount = $plan->price - $discount_value;

                        if ($coupons->limit == $usedCoupun) {
                            return redirect()->back()->with('error', __('This coupon code has expired.'));
                        }
                        if ($get_amount <= 0) {
                            $authuser = \Auth::user();
                            $authuser->plan = $plan->id;
                            $authuser->save();
                            $assignPlan = $authuser->assignPlan($plan->id);
                            if ($assignPlan['is_success'] == true && !empty($plan)) {
                                if (!empty($authuser->payment_subscription_id) && $authuser->payment_subscription_id != '') {
                                    try {
                                        $authuser->cancel_subscription($authuser->id);
                                    } catch (\Exception $exception) {
                                        \Log::debug($exception->getMessage());
                                    }
                                }
                                $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
                                $userCoupon = new PlanUserCoupon();
                                $userCoupon->user_id = $authuser->id;
                                $userCoupon->coupon_id = $coupons->id;
                                $userCoupon->order = $orderID;
                                $userCoupon->save();
                                PlanOrder::create(
                                    [
                                        'order_id' => $orderID,
                                        'name' => null,
                                        'email' => null,
                                        'card_number' => null,
                                        'card_exp_month' => null,
                                        'card_exp_year' => null,
                                        'plan_name' => $plan->name,
                                        'plan_id' => $plan->id,
                                        'price' => $get_amount == null ? 0 : $get_amount,
                                        'price_currency' => !empty($admin_payment_setting['CURRENCY_NAME']) ? $admin_payment_setting['CURRENCY_NAME'] : 'USD',
                                        'txn_id' => '',
                                        'payment_type' => 'Benefit',
                                        'payment_status' => 'success',
                                        'receipt' => null,
                                        'user_id' => $authuser->id,
                                    ]
                                );
                                return redirect()->route('plan.index')->with('success', __('Plan Successfully Activated'));
                            }
                        }
                    } else {
                        return redirect()->back()->with('error', __('This coupon code is invalid or has expired.'));
                    }
                }
                $coupon = (empty($request->coupon)) ? "0" : $request->coupon;
                $orderID = strtoupper(str_replace('.', '', uniqid('', true)));

                $userData =
                    [
                        "amount" => $get_amount,
                        "currency" => $admin_payment_setting['CURRENCY_NAME'],
                        "customer_initiated" => true,
                        "threeDSecure" => true,
                        "save_card" => false,
                        "description" => " Plan - " . $plan->name,
                        "metadata" => ["udf1" => "Metadata 1"],
                        "reference" => ["transaction" => "txn_01", "order" => "ord_01"],
                        "receipt" => ["email" => true, "sms" => true],
                        "customer" => ["first_name" => $objUser->name, "middle_name" => "", "last_name" => "", "email" => $objUser->email, "phone" => ["country_code" => 965, "number" => 51234567]],
                        "source" => ["id" => "src_bh.benefit"],
                        /*
                         * P4-F046 -- THE PUBLIC BIN IS GONE. Owner decision: "remove webhook.site".
                         *
                         * The same committed bin as the storefront's, on the SaaS-plan rail, and
                         * worse here in one respect: the sibling `redirect.url` below carries
                         * plan_id, amount and coupon, so the bin would have received the complete
                         * replay tuple in the SAME payload as the Tap charge id.
                         *
                         * `''` IS THE SHAPE processTap ALREADY SHIPS ON THE WIRE, and an earlier
                         * version of this comment claimed `null` was. It is not. processTap (and
                         * TapPaymnetController) pass PHP `null` into App\Package\Payment::charge(),
                         * which builds its JSON by string concatenation and so sends
                         * `"post":{"url":""}`. This method json_encode()s an array, so `null` here
                         * reached Tap as `"url":null` -- a shape no other Tap flow in this
                         * repository sends and one nobody could verify, since no credential exists
                         * in the container. `''` is byte-identical to what the card flows already
                         * send. It removes the bin WITHOUT choosing a new destination -- that
                         * remains the open owner decision P1-SEC-55, which this does not pre-empt.
                         */
                        "post" => ["url" => ''],
                        "redirect" => ["url" => route('benefit.call_back', ['plan_id' => $plan->id, 'amount' => $get_amount, 'coupon' => $coupon])],


                    ];
                    $responseData = json_encode($userData);
                    
                    $client = new Client();
                try {
                    $response = $client->request('POST', 'https://api.tap.company/v2/charges', [
                        'body' => $responseData,
                        'headers' => [
                            'Authorization' => 'Bearer ' . $secret_key,
                            'accept' => 'application/json',
                            'content-type' => 'application/json',
                        ],
                    ]);
                  

                } catch (\Throwable $th) {
                    /*
                     * THE REASON IS LOGGED NOW, and the currency sentence is shown for FEWER
                     * failures than before -- not for exactly the right ones.
                     *
                     * This catch answered EVERY failure with "Currency Not Supported" and recorded
                     * none: a wrong platform key, an unreachable provider and a malformed body all
                     * read the same, and the log could not say which. The storefront twin,
                     * PaymentService::processBenefit, was narrowed in the same commit that removed
                     * the webhook bin; this rail was not.
                     *
                     * WHAT THE CONDITION SEPARATES, AND WHAT IT DOES NOT. `ClientException` is
                     * EVERY 4xx the provider returns. That includes the 400/422 a genuine currency
                     * rejection would use and ALSO a 401 from a wrong key, a 403 and a 429 -- for
                     * those the sentence is still misleading, and this does not pretend otherwise.
                     * It was not narrowed to particular status codes because Tap's codes for a
                     * rejected currency cannot be verified from here (no credential exists in this
                     * container), and a wrong guess would silence the sentence where it IS true.
                     * What changed is the other side: a connection failure, a 5xx and a malformed
                     * body -- the cases that were certainly NOT a currency problem -- no longer say
                     * it was.
                     *
                     * WHO CAN ACT ON IT. The key is the PLATFORM's (`benefit_secret_key`, read from
                     * the super-admin settings at the top of this method) and the person paying is a
                     * merchant buying a plan, who cannot fix a wrong key. "Contact To Your Site
                     * Admin" addresses the right person, and the log now gives that person the real
                     * reason: PaymentFailure::redirectBack() records the gateway, the exception
                     * class and the first 300 characters of its message -- never the request headers.
                     */
                    /*
                     * AND THE SENTENCE GOES THROUGH THE FUNNEL RATHER THAN OVER IT — `GAP-1184`,
                     * found by independent review of the `J63` change.
                     *
                     * This was `$failure = PaymentFailure::redirectBack($th, 'benefit');` followed
                     * by `$failure->with('error', __('Currency Not Supported…'))` on the
                     * `ClientException` arm. `RedirectResponse::with()` flashes IMMEDIATELY, so
                     * that second call REPLACED the funnel's `generic sentence + ' ' + Reference:
                     * <ref>` — the merchant was shown a sentence with no reference while a
                     * reference was minted and written to the operator log. `J63`'s own cost note
                     * names that state: the diagnostic is taken away from the payer and nothing is
                     * given back, so support contact cannot be matched to the log line. This was
                     * the only one of the funnel's ten call sites that overrode it, and
                     * `PaymentRefusalCorrelationTest::test_no_call_site_replaces_the_flash_the_funnel_composed`
                     * now asserts that from the source rather than leaving it to a reader.
                     *
                     * The sentence itself is unchanged and is still `J63`-safe: generic, present in
                     * both language files, naming no provider payload. It is now composed where the
                     * reference is composed, which is the only place it can be composed WITH one.
                     */
                    /*
                     * `GAP-1189` -- `[$secret_key]` WHERE THIS PASSED `[]`.
                     *
                     * The empty list was not a measurement that this handler holds no credential:
                     * it holds the platform's `benefit_secret_key` and sends it as the Bearer
                     * token in the request just above. A `ClientException` from Tap is a 4xx whose
                     * message, composed by Guzzle, carries the request URI and 120 characters of
                     * the response body; the body half is now dropped structurally by the funnel
                     * (`PaymentFailure::allowlistedMessage()`), and this list is the other half --
                     * the key itself, if Tap ever echoes it.
                     */
                    return \App\Services\PaymentFailure::redirectBack(
                        $th,
                        'benefit',
                        [$secret_key],
                        $th instanceof \GuzzleHttp\Exception\ClientException
                            ? __('Currency Not Supported.Contact To Your Site Admin')
                            : null
                    );
                }

                $data = $response->getBody();
                $res = json_decode($data);

                return redirect($res->transaction->url);
            } catch (Exception $e) {
        
                /*
                 * `GAP-1189` -- the same credential as the arm above, for the same reason: this
                 * catch answers anything thrown outside the Tap request, and `$secret_key` is read
                 * at the top of this method and so is in scope for every one of them.
                 */
                return \App\Services\PaymentFailure::redirectBack($e, 'benefit', [$secret_key]);
            }
        } else {
            return redirect()->route('plan.index')->with('error', __('Plan is deleted.'));
        }
    }

    public function call_back(Request $request)
    {
        $admin_payment_setting = getSuperAdminAllSetting();
        $secret_key = $admin_payment_setting['benefit_secret_key'];
        $user = \Auth::user();
        $plan = Plan::find($request->plan_id);
        $couponCode = $request->coupon;
        // Server-owned: was `$request->amount`. Benefit IS verified on this path -- an outbound
        // GET to api.tap.company/v2/charges/{tap_id} gated, since owner decision `J4`, on
        // App\Support\Payments\TapChargeCapture -- so only the RECORDED price changes.
        $getAmount = $plan ? $this->serverOwnedPlanPrice($plan, $couponCode) : 0;
        $orderID = strtoupper(str_replace('.', '', uniqid('', true)));

        // Portable and case-exact; see GuardsPlanActivation::findPlanCouponExact(). Also no
        // longer dereferences ->id on a miss.
        $coupons = $this->planCouponForRecording($couponCode);
        if ($coupons !== null) {
            $request['coupon_id'] = $coupons->id;
        }

        /*
         * ONE TAP CHARGE, ONE PLAN ACTIVATION -- and it has to be decided HERE, above the try.
         *
         * `plan_id` on this route is a RAW query-string integer read by `initiatePayment()`'s own
         * return URL, and the gate below is the tap CHARGE's own capture state -- a property of
         * the CHARGE, which says nothing about which plan the charge
         * paid for. So before this guard, one real tap payment re-opened as
         * `?tap_id=<mine>&plan_id=<any>` activated any plan, any number of times, and
         * `txn_id` was recorded as '' so the replay left nothing to find afterwards.
         *
         * The charge id is the value this method is ABOUT to ask tap.company about, so it is in
         * hand before any network traffic -- which is also what makes the refusal reachable from
         * a test; see GuardsPlanActivation::refusePlanActivationReplay().
         */
        $benefitReference = $request->tap_id;
        /*
         * D-33 — DEFERRED GATEWAY. A paid plan activation refuses here, BEFORE the outbound call,
         * because tap's charge says nothing about which plan the money was for and the contract
         * that would let the intent bind to it cannot be established from this environment.
         * Zero-price plans are unaffected. Compatibility and business impact are set out in the
         * trait's header, as D-33 requires.
         */
        $benefitDeferred = $this->refuseDeferredGatewayPaidActivation('Benefit', $plan, $request->coupon, $benefitReference);

        if ($benefitDeferred !== null) {
            return $benefitDeferred;
        }

        $benefitReplay = $this->refusePlanActivationReplay('Benefit', $benefitReference, $plan, $user);

        if ($benefitReplay !== null) {
            return $benefitReplay;
        }

        try {
            $post = $request->all();
            $client = new Client();
            $response = $client->request('GET', 'https://api.tap.company/v2/charges/' . $post['tap_id'], [
                'headers' => [
                    'Authorization' => 'Bearer ' . $secret_key,
                    'accept' => 'application/json',
                ],
            ]);

            $json = $response->getBody();
            $data = json_decode($json);
            /*
             * THE SHARED CAPTURE PREDICATE — owner decision `J4`.
             *
             * This read the ACQUIRER's approval code — the `code` field nested under `gateway` then
             * `response` on the charge body — and gated on it being `'00'`. Two things were wrong
             * with it and the owner has now ruled on both.
             *
             * THAT FIELD PATH IS DELIBERATELY NOT SPELLED OUT AS ONE EXPRESSION ANYWHERE IN THIS
             * COMMENT, and the reason is a measured one rather than style.
             * `PlanPaymentVerificationInventoryTest` declares each verified rail's proof as a
             * SOURCE MARKER and reads the controller **without stripping comments**. The first form
             * of this docblock wrote the old path verbatim, and that inventory went on passing —
             * satisfied by prose describing a predicate the file no longer has. CLAUDE.md records
             * this class ("a census that reads comments can be satisfied by prose about the thing
             * it measures") and it arrived here in the paragraph announcing the replacement. The
             * inventory's Benefit marker now names `TapChargeCapture`, and this sentence must not
             * re-create the old one.
             *
             *   1. **An approval is not a capture.** An authorised-but-uncaptured charge carries
             *      `'00'`, so this rail activated subscriptions on charges from which no money had
             *      moved. `J4`: *"adopt the provider's documented captured-payment state as the
             *      shared capture predicate."* `App\Package\Reference::$CHARGE_STATUS` is this
             *      repository's own list of the states tap reports, and exactly one of them --
             *      `CAPTURED` -- says the money is taken.
             *   2. **It was the SECOND predicate for one provider object.** The storefront twin
             *      (`PaymentController::getProductStatus()`) and the sibling Tap plan rail both
             *      read `status` off the same `GET /v2/charges/{id}` body. `PaymentController`'s
             *      docblock recorded the divergence and left it for the owner, which is what `J4`
             *      answers.
             *
             * AND IT NO LONGER RAISES ON A BODY IT DOES NOT RECOGNISE. `$data->gateway->response
             * ->code` is a three-deep property chain on whatever `json_decode()` produced: on a
             * body with no `gateway` key -- which is what tap answers when it reports `errors[]`,
             * and what `json_decode()` yields for a non-JSON body -- it raises, lands in this
             * method's own `catch (Exception)`, and reaches the merchant as the exception's
             * message rather than as a refusal. `TapChargeCapture` is default-deny for every
             * shape: a non-object, a missing `status`, a non-string `status` and `false` all
             * refuse.
             *
             * `statusOf()` is read into a local FIRST so the refusal below can name which state
             * refused in the operator log without asking the body twice.
             */
            $benefitChargeStatus = \App\Support\Payments\TapChargeCapture::statusOf($data);

            if (\App\Support\Payments\TapChargeCapture::isCapturedStatus($benefitChargeStatus)) {
                $order = new PlanOrder();
                $order->order_id = $orderID;
                $order->name = $user->name;
                $order->card_number = '';
                $order->card_exp_month = '';
                $order->card_exp_year = '';
                $order->plan_name = $plan->name;
                $order->plan_id = $plan->id;
                $order->price = $getAmount;
                $order->price_currency = $admin_payment_setting['CURRENCY_NAME'];
                $order->payment_type = __('Benefit');
                $order->payment_status = 'success';
                // THE SAME VARIABLE THE GUARD WAS GIVEN. Upstream recorded '' here, with the tap
                // charge id in hand and discarded, so a replay left nothing in plan_orders to
                // find. Hoisting it into one local is deliberate: see the structural assertion in
                // PlanActivationReplayGuardTest -- a guard keyed on one expression and a txn_id
                // written from another is how the Cashfree arm of this change protected nothing.
                $order->txn_id = (string) $benefitReference;
                $order->receipt = '';
                $order->user_id = $user->id;
                $order->save();
                $assignPlan = $user->assignPlan($plan->id);
                $coupons = PlanCoupon::find($request->coupon_id);
                if (!empty($request->coupon_id)) {
                    if (!empty($coupons)) {
                        $userCoupon = new PlanUserCoupon();
                        $userCoupon->user_id = $user->id;
                        $userCoupon->coupon_id = $coupons->id;
                        $userCoupon->order = $orderID;
                        $userCoupon->save();
                        $usedCoupun = $coupons->used_coupon();
                        if ($coupons->limit <= $usedCoupun) {
                            $coupons->is_active = 0;
                            $coupons->save();
                        }
                    }
                }

                if ($assignPlan['is_success']) {
                    return redirect()->route('plan.index')->with('success', __('Plan activated Successfully.'));
                } else {
                    return redirect()->route('plan.index')->with('error', __($assignPlan['error']));
                }
            } else {
                /*
                 * THE REFUSAL IS RECORDED, naming the state that refused — the same shape
                 * `PaymentController`'s storefront benefit branch already uses, and the one `J63`
                 * asks for: *"keep necessary sanitized diagnostic information in authorized
                 * operator logs."*
                 *
                 * Before this, an approval code that was not `'00'` and a body this rail could not
                 * read were both a bare redirect, so an operator reconciling a merchant's
                 * "I paid and got nothing" had nothing at all to read. `statusOf()` returns a
                 * value from tap's own fixed state vocabulary — never a credential, never a
                 * payment instrument, never a free-text gateway message — which is exactly why it
                 * is the useful thing to log.
                 *
                 * The MERCHANT-facing sentence is unchanged and still generic.
                 */
                \Illuminate\Support\Facades\Log::warning('Benefit plan activation refused: the charge did not capture.', [
                    'charge_status' => $benefitChargeStatus,
                    'plan_id' => $plan->id ?? null,
                    'user_id' => $user->id ?? null,
                    /* The reference says which charge to reconcile; it is an identifier, not a
                       secret, and the storefront twin logs the same field. */
                    'provider_reference' => is_scalar($benefitReference) ? (string) $benefitReference : null,
                ]);

                return redirect()->route('plan.index')->with('error', __('Your Transaction is fail please try again'));
            }
        } catch (Exception $e) {
            return redirect()->route('plan.index')->with('error', __($e->getMessage()));
        }
    }

}
