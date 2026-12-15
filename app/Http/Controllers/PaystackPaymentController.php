<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsPlanActivation;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Utility;
use App\Models\PlanOrder;
use App\Models\PlanUserCoupon;
use App\Models\PlanCoupon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;


class PaystackPaymentController extends Controller
{
    /*
     * D-12 / F87. The trait is adopted for `serverOwnedPlanPrice()` and
     * `existingPlanOrderForProviderTxn()` only. `assertPlanActivationEnabled()` is deliberately
     * NOT called: Paystack has no entry in `config/payments.php`'s `plan_activation` map, and that
     * helper treats a missing key as disabled, so calling it would abort(403) on every Paystack
     * plan purchase. The owner's D-17 reserves the fail-closed route for the case where
     * verification safety cannot be proven; here it can be, so the verification is fixed instead.
     */
    use GuardsPlanActivation;

    /** The canonical, locale-independent `plan_orders.payment_type` for this provider. */
    public const PAYMENT_TYPE = 'Paystack';

    /**
     * D-12 / F87. WHETHER A PAYSTACK VERIFY RESPONSE IS A MATCHING, SUCCESSFUL TRANSACTION.
     *
     * Pulled out of the handler so it can be DRIVEN. The handler reaches Paystack with a raw
     * `curl_init()`, not the HTTP client, so there is nothing to fake and no test could otherwise
     * tell "we refused because the payment failed" from "we refused because this container has no
     * network" -- and those two are the same refusal on the old code, which is part of why F87
     * went unnoticed. Everything that decides the outcome is in here and takes its inputs as
     * arguments; the handler keeps the curl, the logging and the redirects.
     *
     * `$result` is whatever `json_decode($responce, true)` produced, which on a failed call is
     * not an array at all -- so this takes `mixed` and narrows, rather than declaring `array`
     * and fataling on the path that matters most.
     *
     * @param  mixed  $result             decoded verify response, or anything on a failed call
     * @param  mixed  $expectedReference  the reference this server asked Paystack about
     * @return array{paid: bool, envelope_ok: bool, state: string, reference_matches: bool}
     */
    /**
     * Every spelling `plan_orders.payment_type` may hold for Paystack, newest first.
     *
     * The replay guard matches on `payment_type`, and this column was written as `__('Paystack')`
     * before D-12 — so a row written while the UI was Arabic holds `كومة الدفع`. An earlier
     * version of the guard checked the canonical literal plus `__('Paystack')`, which is the
     * CURRENT REQUEST's locale — and the caller chooses that, through the ordinary language
     * switcher (`SetLocate` resolves it from the session, then the cookie, then `users.language`).
     * So a merchant holding an Arabic-written row could simply switch to English and the guard
     * would miss on both lookups. Checking the translation in EVERY shipped locale removes the
     * caller's say in it.
     *
     * It is a handful of indexed-by-nothing lookups on a small table, done once per return, and
     * the canonical spelling is first so the normal case costs one.
     *
     * @return list<string>
     */
    private function paystackPaymentTypeSpellings(): array
    {
        /*
         * DELEGATED 2026-10-31. This method's body moved verbatim into
         * `GuardsPlanActivation::planProviderTypeSpellings()` when Benefit, Cashfree and Mollie
         * needed the same locale sweep (F228/F229). Three private copies of it is how one of them
         * goes stale, so there is one implementation and this is the name Paystack's own call
         * sites already use.
         */
        return $this->planProviderTypeSpellings(self::PAYMENT_TYPE);
    }

    /**
     * WHAT A REPLAYED PAYSTACK REFERENCE IS ANSWERED WITH — `GAP-442`.
     *
     * =============================================================================================
     * THIS RAIL HELD A PRIVATE COPY OF THE SHARED ARM, AND THE COPY IS WHERE THE DEFECT LIVED.
     * =============================================================================================
     *
     * This method used to be `paystackExistingPlanOrder()`, a lookup, with the DECISION written out
     * inline in `getPaymentStatus()`: `if ($paystackSameBuyer && $paystackSamePlan)` then
     * `$user->assignPlan` **unconditionally**, then *"Plan activated Successfully."* (The call
     * parens are omitted wherever this file names that method in prose: several censuses here are
     * text searches over `app/`, and to them a docblock naming a call site is indistinguishable
     * from one.)
     * `GAP-1180` put the two missing tests into `GuardsPlanActivation::refusePlanActivationReplay()`
     * for Cashfree, Mollie, Tap and Paytm — `$alreadyHoldsIt`, then the `PaidPeriod` gate — and this
     * copy was not touched, so the rail that built the control FIRST (the locale sweep under
     * `D-12`/`F87`, which the trait later generalised) was the last one still carrying the defect.
     * A merchant who completed one genuine Paystack purchase re-opened their own return URL and was
     * granted a fresh `plan_expire_date` from the moment of the replay, repeatably, with **no second
     * `plan_orders` row** — so the unique index on `order_id` never fired, and the amount and
     * currency refusals below sit on the first-purchase branch and were never reached.
     * `docs/development/phase-2/E14-GATEWAY-MATRIX-2026-10-31.md` had measured it five weeks
     * earlier, under *"FREE UNBOUNDED RENEWAL"*.
     *
     * So there is now ONE implementation of the rule and this is a delegation to it. The not-scoped-
     * to-the-caller reasoning this method used to document, and the whose-replay-it-is response
     * reasoning the handler used to document, both live on
     * `GuardsPlanActivation::refusePlanActivationReplay()` and
     * `existingPlanOrderForProviderReference()` with the rest of the rule.
     *
     * WHY IT IS A METHOD AND NOT A CALL AT THE SITE. The same reason `paystackVerificationOutcome()`
     * is one: so it can be DRIVEN. The handler reaches Paystack with a raw `curl_init()`, so the
     * whole accept branch — this decision included — is unreachable from a test in this container,
     * and the FIRST form of `PaystackPlanReplayRenewalTest` reached for the trait method instead and
     * **passed 6 of its 7 cases against the live defect**: it was measuring `GAP-1180`'s fix, which
     * was already correct, rather than this rail's wiring to it. Driving a seam declared on THIS
     * controller is what makes the revert red.
     *
     * WHY THE CALL SITE STAYS BELOW THE OUTBOUND VERIFICATION, against the trait's own advice to
     * call it first. Two reasons specific to this rail. (a) A settled Paystack transaction that is
     * later `reversed` or refunded is still a recorded row; re-verifying on every arrival is what
     * refuses a replay of a refunded payment, and answering from the row instead would lose that.
     * (b) Answering a recorded reference with no outbound call while an unrecorded one costs a
     * round trip is a timing distinguisher on a reference that is a route parameter — the
     * enumeration oracle `E14` records as closed here. The cost is that the arm cannot be driven
     * over HTTP, which is what this seam is for.
     *
     * @return mixed a redirect to answer with, or null to carry on to the first purchase
     */
    private function paystackReplayAnswer($reference, $plan, $user)
    {
        return $this->refusePlanActivationReplay(self::PAYMENT_TYPE, $reference, $plan, $user);
    }

    public static function paystackVerificationOutcome($result, $expectedReference): array
    {
        $envelope = is_array($result) ? $result : [];
        $payload = is_array($envelope['data'] ?? null) ? $envelope['data'] : [];

        $envelopeOk = isset($envelope['status']) && $envelope['status'] == true;
        $state = strtolower(trim((string) ($payload['status'] ?? '')));
        $reference = trim((string) ($payload['reference'] ?? ''));
        $expected = trim((string) $expectedReference);

        return [
            'envelope_ok' => $envelopeOk,
            'state' => $state,
            // `success` and nothing else. Paystack also reports `failed`, `abandoned`,
            // `reversed` and `pending`; every one of them activated the plan before this.
            'paid' => $envelopeOk && $state === 'success',
            // hash_equals so the comparison is not length-short-circuited, and both sides must be
            // non-empty: two missing references must not read as "they match".
            'reference_matches' => $reference !== '' && $expected !== ''
                && hash_equals($reference, $expected),
        ];
    }

    //

    public $secret_key;
    public $public_key;
    public $is_enabled;

    public function paymentConfig()
    {
        $user = Auth::user();


        if (Auth::user()->type == 'admin') {
            $payment_setting = getSuperAdminAllSetting();
        } else {
            $payment_setting = Utility::getCompanyPaymentSetting($user);
        }

        $this->secret_key = isset($payment_setting['paystack_secret_key']) ? $payment_setting['paystack_secret_key'] : '';
        $this->public_key = isset($payment_setting['paystack_public_key']) ? $payment_setting['paystack_public_key'] : '';
        $this->is_enabled = isset($payment_setting['is_paystack_enabled']) ? $payment_setting['is_paystack_enabled'] : 'off';
        return $this;
    }

    public function planPayWithPaystack(Request $request)
    {
        $this->paymentConfig();

        $planID    = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);
        $plan      = Plan::find($planID);
        $admin_payment_setting = getSuperAdminAllSetting();
        $currency = $admin_payment_setting['CURRENCY_NAME'];
        $coupon_id = '';
        $authuser = auth()->user();
        if ($plan) {
            $price = $plan->price;
            if (!empty($request->coupon)) {
                $coupons = PlanCoupon::whereRaw('BINARY `code` = ?', [$request->coupon])->where('is_active', '1')->first();
                if (!empty($coupons)) {
                    $usedCoupun     = $coupons->used_coupon();
                    $discount_value = ($plan->price / 100) * $coupons->discount;
                    $price          = $plan->price - $discount_value;
                    if ($coupons->limit == $usedCoupun) {
                        return redirect()->back()->with('error', __('This coupon code has expired.'));
                    }
                    $coupon_id = $coupons->id;
                } else {
                    return redirect()->back()->with('error', __('This coupon code is invalid or has expired.'));
                }
            }

            if ($price <= 0) {
                $authuser->plan = $plan->id;
                $authuser->save();

                $assignPlan = $authuser->assignPlan($plan->id);

                if ($assignPlan['is_success'] == true && !empty($plan)) {


                    $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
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
                            'price' => $price,
                            'price_currency' => $currency,
                            'txn_id' => '',
                            'payment_type' => 'Paystack',
                            'payment_status' => 'succeeded',
                            'receipt' => null,
                            'user_id' => $authuser->id,
                        ]
                    );   // P1-PLT-02: a plan sale is a plan_orders row; Order::create wrote a blank host order with store_id NULL
                    $res['msg']  = __("Plan successfully upgraded.");
                    $res['flag'] = 2;

                    return $res;
                } else {
                    return redirect()->route('plan.index')->with('error', __('Plan fail to upgrade.'));
                }
            }

            $res_data['email']       = \Auth::user()->email;
            $res_data['total_price'] = $price;
            $res_data['currency']    = $currency;
            $res_data['flag']        = 1;
            $res_data['coupon']      = $coupon_id;
            // $res_data['payment_frequency'] = $request->paystack_payment_frequency;

            return $res_data;
        } else {
            return redirect()->route('plan.index')->with('error', __('Plan is deleted.'));
        }
    }

    public function getPaymentStatus(Request $request, $pay_id, $plan)
    {
        $payment = $this->paymentConfig();
        $planID  = \Illuminate\Support\Facades\Crypt::decrypt($plan);
        $plan    = Plan::find($planID);
        $user    = Auth::user();
        $result  = array();
        $admin_payment_setting = getSuperAdminAllSetting();
        $currency = $admin_payment_setting['CURRENCY_NAME'];
        if($plan)
        {
            try
            {
                $orderID = strtoupper(str_replace('.', '', uniqid('', true)));

                //The parameter after verify/ is the transaction reference to be verified
                $url = "https://api.paystack.co/transaction/verify/$pay_id";
                $ch  = curl_init();
                curl_setopt($ch, CURLOPT_URL, $url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
                curl_setopt(
                    $ch, CURLOPT_HTTPHEADER, [
                        'Authorization: Bearer ' . $payment->secret_key,
                        ]
                    );
                    $responce = curl_exec($ch);
                    curl_close($ch);
                    if($responce)
                    {
                        $result = json_decode($responce, true);
                    }

                    /*
                     * D-12 / F87 -- THE ENVELOPE IS NOT THE PAYMENT.
                     *
                     * This gate used to be `isset($result['status']) && $result['status'] == true`
                     * and nothing else. That field is whether Paystack's *verify call* succeeded,
                     * not whether the customer paid: the real transaction state is `data.status`,
                     * which the handler below demonstrably knows about, because it RECORDS it --
                     * `$order->payment_status = $result['data']['status']` -- without ever
                     * requiring it to be `success`. A failed or abandoned transaction therefore
                     * activated the plan, repeatably, and Paystack was the single outlier among the
                     * 18 providers on the `plan_activation_provider_verified` list: the other 17
                     * markers describe a check on the PAYMENT state.
                     *
                     * WHAT IS CHECKED, AND WHY ONLY THIS MUCH. D-17 asks for a match on
                     * transaction, amount, currency, plan and user "where the provider's contracts
                     * support it -- i.e. match what can actually be matched, not an invented
                     * contract".
                     *   - `data.status === 'success'` is unambiguous and is the whole of F87.
                     *   - `data.reference` is echoed by Paystack and must equal the reference this
                     *     server asked it to verify. Comparing them can only catch a provider
                     *     answering about a different transaction; it cannot refuse a real payment.
                     *   - THE AMOUNT IS NOT A REFUSAL, deliberately rather than by omission.
                     *     `GuardsPlanActivation`'s own docblock records why: "a verified provider
                     *     may legitimately post an amount back in minor units, and a blind
                     *     comparison would refuse real payments on a live integration". This repo
                     *     believes Paystack reports minor units -- it divides by 100 -- but that is
                     *     a belief read off the code, not a measurement against a live response,
                     *     and no Paystack account is reachable from here. So a disagreement with
                     *     the server-owned price is LOGGED at warning and the provider's own
                     *     captured figure is still what gets recorded, because that is what was
                     *     charged. Making it a refusal needs one real Paystack response to settle
                     *     the unit; that is recorded in the ledger, not guessed at here.
                     *   - The plan and the user are not provider-supplied at all: the plan comes
                     *     from the route and the user from the session, so there is nothing to
                     *     match them against.
                     */
                    $paystackPayload = is_array($result['data'] ?? null) ? $result['data'] : [];
                    $paystackOutcome = self::paystackVerificationOutcome($result ?? null, $pay_id);
                    $paystackAccepted = $paystackOutcome['paid'] && $paystackOutcome['reference_matches'];

                    if (! $paystackAccepted) {
                        \Illuminate\Support\Facades\Log::warning('Paystack plan activation refused: the transaction is not a matching success.', [
                            'envelope_ok' => $paystackOutcome['envelope_ok'],
                            'transaction_status' => $paystackOutcome['state'],
                            'reference_matches' => $paystackOutcome['reference_matches'],
                            'plan_id' => $plan->id ?? null,
                            'user_id' => $user->id ?? null,
                        ]);
                    }

                    if($paystackAccepted)
                    {
                        /*
                         * ONE PROVIDER REFERENCE, ONE PLAN ACTIVATION — `GAP-442`, through the
                         * SHARED guard rather than a private copy of it.
                         *
                         * The reference is a route parameter, so the same URL can be opened any
                         * number of times; it sits in browser history, in the access log and in any
                         * referer, and Paystack keeps answering `success` for a settled transaction
                         * indefinitely. What this arm must decide is therefore the whole of the
                         * replay rule, and that rule now lives in exactly one place:
                         * `GuardsPlanActivation::refusePlanActivationReplay()`. It answers with a
                         * redirect, or null to carry on to the first purchase below.
                         *
                         * WHAT THE PRIVATE COPY THAT USED TO BE HERE GOT WRONG. It compared the
                         * recorded order's buyer and plan with the caller's — correctly — and then
                         * called `$user->assignPlan` (parens omitted in prose, as above) with no
                         * further test at all. The two tests `GAP-1180` added for the four sibling
                         * rails were missing: `$alreadyHoldsIt`, and the
                         * `App\Support\Saas\PaidPeriod` gate that stops a replay re-granting a
                         * period once the one the payment bought has ended. Measured on this rail
                         * in `E14` five weeks before it was fixed: `plan_expire_date` moved to a
                         * month after the replay, from an expired state, with zero new
                         * `plan_orders` rows.
                         *
                         * AND THE LOCALE SWEEP GOES WITH IT, which is the half this rail invented.
                         * `payment_type` was written as `__('Paystack')` before `D-12`, so a row
                         * written while the UI was Arabic is invisible to a lookup made while the UI
                         * is English — and the CALLER chooses the locale, through the ordinary
                         * language switcher. The guard keys on `self::PAYMENT_TYPE` and
                         * `GuardsPlanActivation::planProviderTypeSpellings()` sweeps every shipped
                         * locale plus the historical spellings, so the switch cannot defeat it;
                         * `PaystackPlanReplayRenewalTest` drives a row carrying the historical
                         * Arabic spelling so the property cannot be lost in this conversion.
                         *
                         * THE DECISION IS IN A SEAM, NOT WRITTEN OUT HERE, so that it can be
                         * driven: everything inside `if ($paystackAccepted)` is downstream of a raw
                         * `curl_init()` and is unreachable from a test in this container.
                         * `paystackReplayAnswer()`'s own docblock has the rest, including why the
                         * call stays BELOW the verification on this rail.
                         *
                         * The arguments come from the principal and the route — `$user` is
                         * `Auth::user()` and `$plan` is the decrypted route segment resolved to a
                         * row — never from the request body.
                         */
                        $paystackReplayAnswer = $this->paystackReplayAnswer($pay_id, $plan, $user);

                        if ($paystackReplayAnswer !== null) {
                            return $paystackReplayAnswer;
                        }

                        /*
                         * THE AMOUNT IS A REFUSAL, AND AN EARLIER VERSION OF THIS CODE TALKED
                         * ITSELF OUT OF IT. That version logged a mismatch and carried on, citing
                         * `GuardsPlanActivation`'s warning that "a verified provider may
                         * legitimately post an amount back in minor units, and a blind comparison
                         * would refuse real payments on a live integration" — and concluding that
                         * this repo only BELIEVED Paystack used minor units because it divides by
                         * 100.
                         *
                         * That was wrong, and the evidence was already in the repository: THIS
                         * SERVER RENDERS THE CHECKOUT, and it sends `amount: res.total_price * 100`
                         * (resources/views/plans/stripe.blade.php:3228) with
                         * `currency: res.currency` (:3229) — the platform currency this handler
                         * then compares against. Both sides are first-party and they agree, so the
                         * unit is corroborated by the write side rather than assumed. Were it
                         * otherwise, every Paystack plan sale already in `plan_orders` would be
                         * recorded at a hundredth of its price.
                         *
                         * WITHOUT THIS REFUSAL THE GATE PROVES THE WRONG THING. `status` and
                         * `reference` together prove that SOME transaction in the platform's
                         * Paystack account succeeded. They prove nothing about WHICH PLAN it
                         * bought — and the plan is a route parameter whose encrypted id the plans
                         * page prints for every plan card (`stripe.blade.php:3246`). So a merchant
                         * could pay for the cheapest plan once and open the callback URL with the
                         * most expensive plan's id. The amount is the only field that can tell
                         * those apart.
                         *
                         * THE COUPON MUST BE A CODE, NOT AN ID, or this refusal would reject every
                         * discounted purchase. The callback URL carries `?coupon_id=` and that
                         * value is `$coupons->id` (:116, :164), while `serverOwnedPlanPrice()`
                         * resolves a coupon by `code` (GuardsPlanActivation::findPlanCouponExact).
                         * Passing the id matched nothing, so the server price was always the
                         * UNDISCOUNTED one. That was harmless while this only logged; it is the
                         * difference between working and refusing every coupon sale now.
                         *
                         * The comparison is in MINOR UNITS on both sides so no rounding is
                         * introduced, and `serverOwnedPlanPrice()` applies the same
                         * `price - (price/100)*discount` formula the initiator used at :111-112.
                         */
                        $paystackCouponCode = optional(PlanCoupon::find($request->coupon_id))->code;
                        $paystackServerPrice = $this->serverOwnedPlanPrice($plan, $paystackCouponCode);
                        $paystackServerMinor = (int) round($paystackServerPrice * 100);
                        $paystackCapturedMinor = (int) round((float) ($paystackPayload['amount'] ?? 0));

                        $paystackCapturedCurrency = trim((string) ($paystackPayload['currency'] ?? ''));
                        $paystackExpectedCurrency = trim((string) $currency);
                        /* Both non-empty and different is a real mismatch; an empty one means the
                           platform has not configured a currency, and refusing every purchase over
                           a missing setting would be the wrong failure direction. */
                        $paystackCurrencyMismatch = $paystackCapturedCurrency !== ''
                            && $paystackExpectedCurrency !== ''
                            && strcasecmp($paystackCapturedCurrency, $paystackExpectedCurrency) !== 0;

                        if ($paystackCapturedMinor !== $paystackServerMinor || $paystackCurrencyMismatch) {
                            \Illuminate\Support\Facades\Log::warning('Paystack plan activation refused: the captured payment does not match the plan being activated.', [
                                'captured_minor' => $paystackCapturedMinor,
                                'server_owned_minor' => $paystackServerMinor,
                                'captured_currency' => $paystackCapturedCurrency,
                                'expected_currency' => $paystackExpectedCurrency,
                                'coupon_code_resolved' => $paystackCouponCode !== null,
                                'plan_id' => $plan->id ?? null,
                                'user_id' => $user->id ?? null,
                            ]);

                            return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
                        }

                        if($request->has('coupon_id') && $request->coupon_id != '')
                        {
                            $coupons = PlanCoupon::find($request->coupon_id);
                            if(!empty($coupons))
                            {
                                $userCoupon         = new PlanUserCoupon();
                                $userCoupon->user_id   = $user->id;
                                $userCoupon->coupon_id = $coupons->id;
                                $userCoupon->order  = $orderID;
                                $userCoupon->save();
                                $usedCoupun = $coupons->used_coupon();
                                if($coupons->limit <= $usedCoupun)
                                {
                                    $coupons->is_active = 0;
                                    $coupons->save();
                            }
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
                    $order->price          = $result['data']['amount'] / 100;
                    $order->price_currency = $currency;
                    $order->txn_id         = $pay_id;
                    // Canonical and locale-independent; see the replay note above.
                    $order->payment_type   = self::PAYMENT_TYPE;
                    $order->payment_status = $result['data']['status'];
                    $order->receipt        = '';
                    $order->user_id        = $user->id;
                    $order->save();

                    if(!empty($request->coupon))
                    {
                        $userCoupon         = new PlanUserCoupon();
                        $userCoupon->user   = $user->id;
                        $userCoupon->coupon = $coupons->id;
                        $userCoupon->order  = $orderID;
                        $userCoupon->save();

                        $usedCoupun = $coupons->used_coupon();
                        if($coupons->limit <= $usedCoupun)
                        {
                            $coupons->is_active = 0;
                            $coupons->save();
                        }

                    }
                    $assignPlan = $user->assignPlan($plan->id);
                    if($assignPlan['is_success'])
                    {
                        return redirect()->route('plan.index')->with('success', __('Plan activated Successfully.'));
                    }
                    else
                    {
                        return redirect()->route('plan.index')->with('error', $assignPlan['error']);
                    }
                }
                else
                {
                    return redirect()->back()->with('error', __('Transaction Unsuccesfull'));
                }

            }
            catch(\Exception $e)
            {
                return redirect()->route('plan.index')->with('error', __('Transaction has been failed.'));
            }
        }
        else
        {
            return redirect()->route('plan.index')->with('error', __('Plan is deleted.'));
        }
    }



}
