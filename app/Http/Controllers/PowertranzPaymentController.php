<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use Exception;
use Http;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use App\Models\PlanCoupon;
use App\Models\PlanOrder;
use Illuminate\Support\Facades\Auth;

use App\Http\Controllers\Concerns\GuardsPlanActivation;

class PowertranzPaymentController extends Controller
{
    use GuardsPlanActivation;


    private $currencyArray = [
        "USD" => "840",
        "EUR" => "978",
        "GBP" => "826",
        "CAD" => "124",
        "AUD" => "036",
        "JPY" => "392",
        "CHF" => "756",
        "SEK" => "752",
        "NOK" => "578",
        "DKK" => "208",
        "NZD" => "554",
        "SGD" => "702",
        "HKD" => "344",
        "ZAR" => "710",
        "MXN" => "484",
        "BRL" => "986",
        "INR" => "356",
        "CNY" => "156",
        "RUB" => "643",
    ];

    public function create(Request $request)
    {
        $response = $request->all();
        if ($request->plan_id) {
            /*
             * GAP-663. `plans/Powertranz-planpayment` picks its stylesheet from
             * `$setting['cust_darklayout']` and `$setting['SITE_RTL']`, and this handler passed
             * neither. Every read in the view is `isset`-guarded, so nothing errored and nothing
             * logged: the light, left-to-right branch rendered for every merchant on every render,
             * including an Arabic merchant with dark mode on paying for their plan.
             *
             * A hand-off page extends no layout, so the handler is the only thing that can supply
             * them. `PanelAppearance` is the panel layout's own derivation, named once instead of
             * copied: the merchant's settings bag, `'off'` where the host's setting reader is
             * empty, and right-to-left forced for `ar` and `he` whatever the setting says.
             *
             * NOTHING ABOUT THE POSTED FORM CHANGES. This adds one view variable; no field name,
             * no value, no route and no receiving handler is touched.
             */
            $setting = \App\Support\Appearance\PanelAppearance::forHandoffPage();

            return view('plans.Powertranz-planpayment', compact('response', 'setting'));
        } elseif ($request->slug) {

            $currentTheme = $request->currentTheme;
            $slug = $request->slug;
            $currantLang = $request->currantLang;

            return view('plans.Powertranz-payment', compact('response', 'currentTheme', 'slug', 'currantLang'));
        } else {
            return redirect()->back()->with('error', __('Oops something went wrong.'));
        }
    }
    public function planPayWithPowertranz(Request $request)
    {

        $request->validate([
            'PowerTranz_cardholder_name' => 'required|string',
            'PowerTranz_card_number' => 'required|string',
            'PowerTranz_expiration_date' => 'required|string',
            'PowerTranz_cvv_code' => 'required|string',
        ]);

        $responseData = json_decode($request->input('response_data'), true);
        $payment_setting = getSuperAdminAllSetting();

        $currency = isset($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'USD';
        $planID = \Illuminate\Support\Facades\Crypt::decrypt($responseData['plan_id']);
        $plan = Plan::find($planID);
        $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
        $user = \Auth::user();
        if ($plan) {

            try {
                $price = $plan->price;
                if (!empty($responseData['coupon'])) {
                    $coupons = PlanCoupon::where('code', $responseData['coupon'])->where('is_active', '1')->first();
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
                        return redirect()->route('plan.index')->with('error', __('This coupon code is invalid or has expired.'));
                    }
                }

                if (array_key_exists($currency, $this->currencyArray)) {
                    $currency = $this->currencyArray[$currency];
                } else {
                    return redirect()->route('plan.index')->with('error', __('Currency not supported'));
                }

                $PowerTranzmode = isset($payment_setting['powertranz_mode']) ? $payment_setting['powertranz_mode'] : '';
                $PowerTranzPasswordId = isset($payment_setting['powertranz_pay_merchant_id']) ? $payment_setting['powertranz_pay_merchant_id'] : '';
                $PowerTranzPassword = isset($payment_setting['powertranz_pay_processing_password']) ? $payment_setting['powertranz_pay_processing_password'] : '';
                $PowerTranzurl = isset($payment_setting['powertranz_pay_production_url']) ? $payment_setting['powertranz_pay_production_url'] : '';
                $plan_id = $plan->id;

                $PowerTranz_expiration_date = explode('/', $request->PowerTranz_expiration_date);
                $PowerTranz_expiration_date = $PowerTranz_expiration_date[1] . $PowerTranz_expiration_date[0];

                if($PowerTranzmode == 'sandbox'){
                    $url = 'https://staging.ptranz.com/api/spi/sale';
                }elseif($PowerTranzmode == 'production'){
                    $url = $PowerTranzurl.'/api/spi/sale';
                }

                $headers = [
                    "Accept: application/json",
                    "PowerTranz-PowerTranzId: $PowerTranzPasswordId",
                    "PowerTranz-PowerTranzPassword: $PowerTranzPassword",
                    "Content-Type: application/json; charset=utf-8",
                    "Host: staging.ptranz.com",
                    "Connection: Keep-Alive"
                ];

                $fields = [
                    "TotalAmount" => $price,
                    "CurrencyCode" => $currency,
                    "ThreeDSecure" => true,
                    "Source" => [
                        "CardPan" => $request->PowerTranz_card_number,
                        "CardCvv" => $request->PowerTranz_cvv_code,
                        "CardExpiration" => $PowerTranz_expiration_date,
                        "CardholderName" => $request->PowerTranz_cardholder_name,
                    ],
                    "OrderIdentifier" => "$orderID",
                    "BillingAddress" => [
                        "FirstName" => $user->name,
                        "EmailAddress" => $user->email,
                        "PhoneNumber" => $user->mobile,
                    ],
                    "AddressMatch" => false,
                    "ExtendedData" => [
                        "ThreeDSecure" => [
                            "ChallengeWindowSize" => 4,
                            "ChallengeIndicator" => "01"
                        ],
                        "MerchantResponseUrl" => route('plan.get.Powertranz.status', [
                            $plan_id,
                            'amount' => $price,
                            'duration' => $plan->duration,
                            'coupon_code' => $responseData['coupon'],
                        ])
                    ]
                ];

                if (! $this->planPurchaseIsWrittenDown('PowerTranz', $orderID, $user, $plan, $coupons ?? null, $price,
                    isset($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'USD')) {
                    return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
                }

                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $url);
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
                curl_setopt($ch, CURLOPT_POST, 1);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($fields));
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
                curl_setopt($ch, CURLOPT_TIMEOUT, 30);
                $response = curl_exec($ch);
                curl_close($ch);
                $json_response = json_decode($response, true);

                if (isset($json_response['Approved']) && $json_response['Approved'] === false) {
                    if (isset($json_response['RedirectData'])) {
                        return response($json_response['RedirectData']);
                    } else {
                        return redirect()
                            ->route('plan.index', \Illuminate\Support\Facades\Crypt::encrypt($plan->id))
                            ->with('error', $response['message'] ?? 'Something went wrong.');
                    }
                } else {
                    return redirect()
                        ->route('plan.index', \Illuminate\Support\Facades\Crypt::encrypt($plan->id))
                        ->with('error', $response['message'] ?? 'Something went wrong.');
                }

            } catch (\Exception $e) {
                return redirect()->route('plan.index')->with('error', __($e->getMessage()));
            }
        } else {
            return redirect()->route('plan.index')->with('error', __('Plan is deleted.'));
        }

    }

    public function planGetPowertranzStatus(Request $request, $plan_id)
    {

        $user = Auth::user();
        $plan = Plan::find($plan_id);
        $payment_setting = getSuperAdminAllSetting();
        $PowerTranzmode = isset($payment_setting['powertranz_mode']) ? $payment_setting['powertranz_mode'] : '';
        $PowerTranzPasswordId = isset($payment_setting['powertranz_pay_merchant_id']) ? $payment_setting['powertranz_pay_merchant_id'] : '';
        $PowerTranzPassword = isset($payment_setting['powertranz_pay_processing_password']) ? $payment_setting['powertranz_pay_processing_password'] : '';
        $PowerTranzurl = isset($payment_setting['powertranz_pay_production_url']) ? $payment_setting['powertranz_pay_production_url'] : '';
        $currency = isset($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'USD';

        if($PowerTranzmode == 'sandbox'){
            $url = 'https://staging.ptranz.com/api/spi/Payment';
        }elseif($PowerTranzmode == 'production'){
            $url = $PowerTranzurl.'/api/spi/Payment';
        }

        if ($plan) {
            try {
                $response = Http::withHeaders([
                    "Accept: text/plain",
                    "Content-Type: application/json-patch+json",
                    "Host: staging.ptranz.com",
                    "Connection: Keep-Alive"
                ])->post($url, $request->SpiToken);
                $response_data = $response->json();
                if (isset($response_data['Approved']) && $response_data['Approved'] == true && isset($response_data['IsoResponseCode']) && $response_data['IsoResponseCode'] == "00") {

                    // The plan is the one the paid order was opened for, not the one in the address.
                    $paidOrder = $response_data['OrderIdentifier'] ?? null;
                    $purchase = $this->planPurchaseWrittenDown('PowerTranz', $paidOrder);
                    $plan = Plan::find($purchase->plan_id ?? null);

                    $refusal = $this->refusePlanActivationReplay('PowerTranz', $paidOrder, $plan, $user)
                        ?? $this->refuseUnknownPlanPurchase('PowerTranz', $paidOrder, $purchase, $plan, $user)
                        ?? $this->refuseUnderpaidPlanPurchase('PowerTranz', $purchase, $response_data['TotalAmount'] ?? null, $user)
                        ?? $this->refuseSpentPlanPurchase('PowerTranz', $purchase, $user, $paidOrder);

                    if ($refusal !== null) {
                        return $refusal;
                    }

                    $order = new PlanOrder();
                    $order->order_id = $response_data['OrderIdentifier'];
                    $order->name = $user->name;
                    $order->card_number = '';
                    $order->card_exp_month = '';
                    $order->card_exp_year = '';
                    $order->plan_name = $plan->name;
                    $order->plan_id = $plan->id;
                    // Server-owned: was `!empty($request->amount) ? $request->amount : 0`.
                    //
                    // HAND-CLASSIFIED THIS CYCLE, and it resolves onto the SAFE side: previously
                    // recorded as "not hand-verified". It posts to .../api/spi/Payment and
                    // requires $response_data['Approved'] == true AND
                    // $response_data['IsoResponseCode'] == '00' (above), which is a real
                    // provider check, so it is NOT on the config/payments.php map. Only the
                    // RECORDED price changes.
                    $order->price = $this->serverOwnedPlanPrice($plan, $purchase->coupon_code);
                    $order->price_currency = $currency;
                    $order->payment_type = 'PowerTranz';
                    $order->payment_status = 'Succeeded';
                    $order->txn_id = (string) $paidOrder;
                    $order->receipt = '';
                    $order->user_id = $user->id;
                    $order->save();

                    $this->recordPlanCouponRedemption($this->planCouponForPricing($purchase->coupon_code), $user, $order->order_id);

                    $assignPlan = $user->assignPlan($plan->id);

                    if ($assignPlan['is_success']) {
                        \App\Services\PlanPurchaseIntent::attachOrder('PowerTranz', $purchase->reference, $order->id);

                        return redirect()->route('plan.index')->with('success', __('Plan activated Successfully.'));
                    } else {
                        return redirect()->route('plan.index')->with('error', __($assignPlan['error']));
                    }

                } else {
                    return redirect()->route('plan.index')->with('error', __('Transaction has been failed.'));
                }

            } catch (\Exception $e) {
                $this->planReturnFailed('PowerTranz', $paidOrder ?? null, $user, $e);

                return redirect()->route('plan.index')->with('error', __('Oops something went wrong.'));
            }

        } else {
            return redirect()->route('plan.index')->with('error', __('Oops something went wrong.'));
        }
    }

    public function storePayWithPowertranz(Request $request)
    {
        $request->validate([
            'PowerTranz_cardholder_name' => 'required|string',
            'PowerTranz_card_number' => 'required|string',
            'PowerTranz_expiration_date' => 'required|string',
            'PowerTranz_cvv_code' => 'required|string',
        ]);

        $responseData = json_decode($request->input('response_data'), true);
        $slug = $responseData['slug'];
        $amount = $responseData['amount'];
        $store_id = $responseData['store_id'];
        $user = (object) $responseData['user'];
        $orderID = strtoupper(str_replace('.', '', uniqid('', true)));

        if ($slug) {

            try {
                $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store_id) ? \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store_id) : 'USD';
                $PowerTranzmode = \App\Models\Utility::GetValueByName('powertranz_mode', $store_id) ? \App\Models\Utility::GetValueByName('powertranz_mode', $store_id) : '';
                $PowerTranzPasswordId = \App\Models\Utility::GetValueByName('powertranz_pay_merchant_id', $store_id) ? \App\Models\Utility::GetValueByName('powertranz_pay_merchant_id', $store_id) : '';
                $PowerTranzPassword = \App\Models\Utility::GetValueByName('powertranz_pay_processing_password', $store_id) ? \App\Models\Utility::GetValueByName('powertranz_pay_processing_password', $store_id) : '';
                $PowerTranzurl = \App\Models\Utility::GetValueByName('powertranz_pay_production_url', $store_id) ? \App\Models\Utility::GetValueByName('powertranz_pay_production_url', $store_id) : '';

                $PowerTranz_expiration_date = explode('/', $request->PowerTranz_expiration_date);
                $PowerTranz_expiration_date = $PowerTranz_expiration_date[1] . $PowerTranz_expiration_date[0];

                if (array_key_exists($currency, $this->currencyArray)) {
                    $currency = $this->currencyArray[$currency];
                } else {
                    return redirect()->route('checkout', $slug)->with('error', __('Currency not supported'));
                }

                if($PowerTranzmode == 'sandbox'){
                    $url = 'https://staging.ptranz.com/api/spi/sale';
                }elseif($PowerTranzmode == 'production'){
                    $url = $PowerTranzurl.'/api/spi/sale';
                }

                $headers = [
                    "Accept: application/json",
                    "PowerTranz-PowerTranzId: $PowerTranzPasswordId",
                    "PowerTranz-PowerTranzPassword: $PowerTranzPassword",
                    "Content-Type: application/json; charset=utf-8",
                    "Host: staging.ptranz.com",
                    "Connection: Keep-Alive"
                ];

                $fields = [
                    "TotalAmount" => $amount,
                    "CurrencyCode" => $currency,
                    "ThreeDSecure" => true,
                    "Source" => [
                        "CardPan" => $request->PowerTranz_card_number,
                        "CardCvv" => $request->PowerTranz_cvv_code,
                        "CardExpiration" => $PowerTranz_expiration_date,
                        "CardholderName" => $request->PowerTranz_cardholder_name,
                    ],
                    "OrderIdentifier" => "$orderID",
                    "BillingAddress" => [
                        "FirstName" => $user->name,
                        "EmailAddress" => $user->email,
                        "PhoneNumber" => $user->contact_number,
                    ],
                    "AddressMatch" => false,
                    "ExtendedData" => [
                        "ThreeDSecure" => [
                            "ChallengeWindowSize" => 4,
                            "ChallengeIndicator" => "01"
                        ],
                        "MerchantResponseUrl" => route('store.get.Powertranz.status', [
                            $slug,
                            'amount' => $amount,
                            'store_id' => $store_id,
                        ])
                    ]
                ];
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $url);
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
                curl_setopt($ch, CURLOPT_POST, 1);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($fields));
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
                curl_setopt($ch, CURLOPT_TIMEOUT, 30);
                $response = curl_exec($ch);
                curl_close($ch);
                $json_response = json_decode($response, true);
                if (isset($json_response['Approved']) && $json_response['Approved'] === false) {
                    if (isset($json_response['RedirectData'])) {
                        return response($json_response['RedirectData']);
                    } else {
                        return redirect()
                            ->route('checkout', $slug)
                            ->with('error', $response['message'] ?? 'Something went wrong.');
                    }
                } else {
                    return redirect()
                        ->route('checkout', $slug)
                        ->with('error', $response['message'] ?? 'Something went wrong.');
                }

            } catch (\Exception $e) {
                return redirect()->route('checkout', $slug)->with('error', __($e->getMessage()));
            }
        } else {
            return redirect()->back()->with('error', __('Something went wrong.'));
        }

    }

    /*
     * P2.5 -- `$slug = null` SO THE HANDLER'S OWN else BRANCH CAN BE REACHED.
     *
     * `routes/customer.php:401` declares `store-get-Powertranz-status{storeSlug?}` -- optional,
     * and with no `/` before it, so the bare URL is `/store-get-Powertranz-status`. Laravel's
     * resolver is positional over `parametersWithoutNulls()`, so with the slug omitted nothing
     * reaches `$slug`, and a required parameter with no value is an ArgumentCountError BEFORE the
     * body runs: HTTP 500 on a payment-return URL.
     *
     * The body already ends `} else { return redirect()->back()->with('error', ...); }` -- the
     * author wrote the falsy-slug answer and the signature made it unreachable. A default is all
     * that was missing; the guard that was always there now handles it.
     */
    public function storeGetPowertranzStatus(Request $request, $slug = null)
    {
        if ($slug) {
            /*
             * `P04-PAY-02` -- WHOSE MERCHANT ACCOUNT THIS CALL IS MADE AGAINST WAS THE CALLER'S
             * CHOICE, AND THAT IS WORSE THAN A TENANCY LEAK.
             * =====================================================================================
             *
             * All four reads below were keyed on `$request->store_id` -- a QUERY PARAMETER. Two of
             * them are `powertranz_pay_merchant_id` and `powertranz_pay_processing_password`, so
             * the caller selected which merchant's gateway CREDENTIALS this server authenticates
             * with. Not "which tenant's rows do I see": which merchant's account a payment status
             * call is made against. CLAUDE.md names the shape -- *a tenant predicate built from
             * caller-supplied input is not a tenant check, it only compares the caller's own two
             * values* -- and records four separate defects from it.
             *
             * THE STORE COMES FROM THE ROUTE, which is this project's documented storefront rule:
             * *a storefront handler takes its store from the route (`getStore($slug)`)*. The slug
             * is the resource this return is addressed to and it is what every other line of this
             * flow already uses -- `route('checkout', $slug)`, `route('store.payment.status',
             * $slug)`. The `store_id` query parameter was a SECOND, independent store identifier
             * that could disagree with it, and the disagreement is the defect: slug of store A
             * paired with the merchant id and processing password of store B. It is no longer read
             * anywhere in this handler.
             *
             * NOT THE STORED CHECKOUT STATE, AND THE REASON IS MEASURED RATHER THAN PREFERRED.
             * This URL is the `MerchantResponseUrl` handed to Powertranz by
             * `storePayWithPowertranz()`, so the request that arrives here is a CROSS-SITE POST
             * from the 3-D Secure challenge -- which is exactly why `bootstrap/app.php` exempts
             * `store-get-Powertranz-status*` from CSRF. A cross-site POST does not carry a
             * `SameSite=Lax` session cookie, so the stored checkout state may legitimately be
             * ABSENT here even though the redirect that follows (a top-level GET) does carry it.
             * Requiring the state would therefore refuse real payments in a browser that applies
             * the modern default. The state is still USED, below, for the one thing it can prove:
             * a disagreement.
             */
            $store = getStore($slug);

            if ($store === null) {
                /* REFUSAL ONE: the slug names no store, so there is no merchant account to act
                   for. Previously this ran every settings read with the caller's `store_id` and
                   carried on. Its own sentence, because a refusal that cannot be told from the
                   next one is not evidence of anything. */
                \Log::warning('Powertranz return refused: the slug names no store.', [
                    'slug' => $slug,
                    'ip' => $request->ip(),
                    'reason' => 'P04-PAY-02. The merchant id and processing password are read for '
                        . 'the store this return is addressed to. With no such store there is no '
                        . 'account to authenticate as, and the caller-supplied `store_id` this '
                        . 'handler used to fall back on chose that account for us.',
                ]);

                return redirect()->back()->with('error', __('This payment return does not name a store.'));
            }

            $storeId = (int) $store->id;

            /*
             * REFUSAL TWO: the server's own stored checkout state names a DIFFERENT store.
             *
             * ABSENCE IS ACCEPTED AND ONLY A PROVABLE MISMATCH IS REFUSED -- the same posture the
             * foreign-basket guard takes, and for the same reason: see the SameSite paragraph
             * above, where a missing state is the normal cross-site case rather than evidence of
             * anything. A state that IS present and names another store cannot be a legitimate
             * return for this slug.
             */
            $state = \Illuminate\Support\Facades\Session::get('request_data');
            $statedStore = is_array($state) ? ($state['store_id'] ?? null) : null;

            if (is_numeric($statedStore) && (int) $statedStore !== $storeId) {
                \Log::warning('Powertranz return refused: the stored checkout belongs to another store.', [
                    'slug' => $slug,
                    'route_store_id' => $storeId,
                    'ip' => $request->ip(),
                    'reason' => 'P04-PAY-02. The server wrote the checkout state; a return whose '
                        . 'slug names a different store than the checkout it claims to complete '
                        . 'is not that checkout. Absence is accepted (a cross-site POST carries no '
                        . 'Lax cookie); a disagreement is not.',
                ]);

                return redirect()->route('checkout', $slug)
                    ->with('error', __('This payment return does not belong to this checkout.'));
            }

            $PowerTranzmode = \App\Models\Utility::GetValueByName('powertranz_mode', $storeId) ? \App\Models\Utility::GetValueByName('powertranz_mode', $storeId) : '';
            $PowerTranzPasswordId = \App\Models\Utility::GetValueByName('powertranz_pay_merchant_id', $storeId) ? \App\Models\Utility::GetValueByName('powertranz_pay_merchant_id', $storeId) : '';
            $PowerTranzPassword = \App\Models\Utility::GetValueByName('powertranz_pay_processing_password', $storeId) ? \App\Models\Utility::GetValueByName('powertranz_pay_processing_password', $storeId) : '';
            $PowerTranzurl = \App\Models\Utility::GetValueByName('powertranz_pay_production_url', $storeId) ? \App\Models\Utility::GetValueByName('powertranz_pay_production_url', $storeId) : '';

            if ((string) $PowerTranzmode === 'sandbox') {
                $url = 'https://staging.ptranz.com/api/spi/Payment';
            } elseif ((string) $PowerTranzmode === 'production' && trim((string) $PowerTranzurl) !== '') {
                $url = rtrim(trim((string) $PowerTranzurl), '/') . '/api/spi/Payment';
            } else {
                /*
                 * REFUSAL THREE, AND IT IS ABOVE THE `try` DELIBERATELY: THERE IS NO ENDPOINT TO
                 * CALL.
                 *
                 * `$url` was simply left UNDEFINED on this branch -- an unset mode, or `production`
                 * with no production URL -- so the call below ran with a null or a bare
                 * `/api/spi/Payment`, threw inside the `try`, and the payer was told "Oops
                 * something went wrong". Refusing here says which thing is wrong, makes no
                 * outbound request at all, and is the door a test can drive without touching a
                 * provider's host: a refusal chosen ABOVE the call rather than a credential-shaped
                 * placeholder sent to a live gateway.
                 */
                \Log::warning('Powertranz return refused: this store has no usable Powertranz endpoint.', [
                    'slug' => $slug,
                    'store_id' => $storeId,
                    'mode' => (string) $PowerTranzmode,
                    'production_url_present' => trim((string) $PowerTranzurl) !== '',
                    'reason' => 'P04-PAY-02. `$url` was undefined on this branch, so the status '
                        . 'call went out malformed and failed inside the catch as a generic error.',
                ]);

                return redirect()->route('checkout', $slug)
                    ->with('error', __('This store has not finished setting up card payments.'));
            }

            try {
                $response = Http::withHeaders([
                    "Accept: text/plain",
                    "Content-Type: application/json-patch+json",
                    "Host: staging.ptranz.com",
                    "Connection: Keep-Alive"
                ])->post($url, $request->SpiToken);
                $response_data = $response->json();
                if (isset($response_data['Approved']) && $response_data['Approved'] == true && isset($response_data['IsoResponseCode']) && $response_data['IsoResponseCode'] == "00") {
                    /*
                     * `P04-PAY-01`. POWERTRANZ'S OWN `SpiToken`, CARRIED TO THE REQUEST THAT
                     * WRITES THE ORDER.
                     *
                     * This handler reads the token and POSTs it to Powertranz's payment endpoint,
                     * so it is the identity that gateway settles against -- and on the line below
                     * it used to be dropped: the redirect carries only the slug, the NEXT request
                     * writes the order, and the reference existed nowhere an operator could
                     * reconcile against. `plan_orders.txn_id` unset by two plan rails is the same
                     * defect; this is its storefront shape.
                     *
                     * ONLY ON THE APPROVED BRANCH, so a declined or errored attempt leaves
                     * nothing behind: a reference recorded for a payment that did not happen
                     * would key a claim against money that never moved.
                     *
                     * THE STATE, NOT A ROW, and `ProviderCaptureReference`'s docblock holds the
                     * reason -- a row written here would have `order_id` NULL, which is exactly
                     * what `GatewayReference::unreconciled()` reports to an operator as "a
                     * capture with no order". It never creates a state, so with none this is a
                     * logged no-op and the return behaves as before.
                     */
                    \App\Support\Commerce\ProviderCaptureReference::rememberInCheckoutState(
                        $request->SpiToken,
                        'powertranz'
                    );

                    return redirect()->route('store.payment.status', $slug);
                } else {
                    return redirect()->route('checkout', $slug)->with('error', __('Transaction has been failed.'));
                }
            } catch (\Exception $e) {
                return redirect()->route('checkout', $slug)->with('error', __('Oops something went wrong.'));
            }
        } else {
            return redirect()->back()->with('error', __('Oops something went wrong.'));
        }
    }
}
