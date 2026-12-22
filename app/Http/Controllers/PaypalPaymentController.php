<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Http\Controllers\Api\ApiController;
use App\Models\ActivityLog;
use App\Models\Cart;
use App\Models\City;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderBillingDetail;
use App\Models\OrderCouponDetail;
use App\Models\OrderTaxDetail;
use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\Product;
use App\Models\Utility;
use App\Models\Store;
use App\Models\UserCoupon;
use Illuminate\Support\Facades\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Srmklive\PayPal\Services\PayPal as PayPalClient;

use App\Models\OrderNote;
use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use App\Http\Controllers\Concerns\GuardsPlanActivation;

class PaypalPaymentController extends Controller
{
    use GuardsPlanActivation;

    public function paymentConfig()
    {
        if (\Auth::check()) {
            $payment_setting = getSuperAdminAllSetting();
        }

        if ($payment_setting['paypal_mode'] == 'live') {
            config([
                'paypal.live.client_id' => isset($payment_setting['paypal_client_id']) ? $payment_setting['paypal_client_id'] : '',
                'paypal.live.client_secret' => isset($payment_setting['paypal_secret_key']) ? $payment_setting['paypal_secret_key'] : '',
                'paypal.mode' => isset($payment_setting['paypal_mode']) ? $payment_setting['paypal_mode'] : '',
            ]);
        } else {
            config([
                'paypal.sandbox.client_id' => isset($payment_setting['paypal_client_id']) ? $payment_setting['paypal_client_id'] : '',
                'paypal.sandbox.client_secret' => isset($payment_setting['paypal_secret_key']) ? $payment_setting['paypal_secret_key'] : '',
                'paypal.mode' => isset($payment_setting['paypal_mode']) ? $payment_setting['paypal_mode'] : '',
            ]);
        }
    }
    public function addpayment(Request $request)
    {

        $planID = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);

        $plan   = Plan::find($planID);
        $user = Auth::user();
        $this->paymentconfig($user);
        $provider = app(PayPalClient::class);
        $provider->setApiCredentials(config('paypal'));
        $get_amount = $plan->price;
        $coupon_id = '';
        if ($plan) {
            try {
                $coupon_id = 0;
                $price     = $plan->price;

                    if(!empty($request->coupon))
                    {
                        $coupons = $this->planCouponForRecording($request->coupon);
                        if(!empty($coupons))
                        {
                            $usedCoupun     = $coupons->used_coupon();
                            $discount_value = ($plan->price / 100) * $coupons->discount;
                            $price          = $plan->price - $discount_value;
                            if($coupons->limit <= $usedCoupun)
                            {
                                return redirect()->route('plan.index')->with('error', __('This coupon code has expired.'));
                            }
                                $coupon_id = $coupons->id;
                    } else {
                        return redirect()->route('plan.index')->with('error', __('This coupon code is invalid or has expired.'));
                    }
                }
                $this->paymentConfig($user);
                $payment_setting = getSuperAdminAllSetting();
                $paypalToken = $provider->getAccessToken();
                $response = $provider->createOrder([
                    "intent" => "CAPTURE",
                    "application_context" => [
                        "return_url" => route('plan.get.payment.status', [$plan->id, $price, 'coupon_id' => $coupon_id]),
                        "cancel_url" =>  route('plan.get.payment.status', [$plan->id, $price, $coupon_id]),
                    ],
                    "purchase_units" => [
                        0 => [
                            "amount" => [
                                "currency_code" => !empty($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'USD',
                                "value" => $price
                            ]
                        ]
                    ]
                ]);
                if (isset($response['id']) && $response['id'] != null) {
                    if (! $this->planPurchaseIsWrittenDown('PAYPAL', $response['id'], $user, $plan, $coupons ?? null, $price,
                        !empty($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'USD')) {
                        return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
                    }

                    // redirect to approve href
                    foreach ($response['links'] as $links) {
                        if ($links['rel'] == 'approve') {
                            return redirect()->away($links['href']);
                        }
                    }
                    return redirect()
                        ->route('plan.index')
                        ->with('error', __('Something went wrong.'));
                } else {
                    return redirect()
                        ->route('plan.index')
                        ->with('error', $response['message'] ?? 'Something went wrong.');
                }
            } catch (\Exception $e) {

                return redirect()->route('plan.index')->with('error', __($e->getMessage()));
            }
        } else {
            return redirect()->route('plan.index')->with('error', __('Plan is deleted.'));
        }
    }

    public function planGetPaymentStatus(Request $request, $plan_id, $amount)
    {
        $this->paymentconfig();
        $user = Auth::user();

        // The plan is the one this PayPal order was opened for. The one in the address is anybody's to change.
        $paypalOrder = $request->query('token');
        $purchase = $this->planPurchaseWrittenDown('PAYPAL', $paypalOrder);
        $plan = Plan::find($purchase->plan_id ?? null);

        $refusal = $this->refusePlanActivationReplay('PAYPAL', $paypalOrder, $plan, $user)
            ?? $this->refuseUnknownPlanPurchase('PAYPAL', $paypalOrder, $purchase, $plan, $user);

        if ($refusal !== null) {
            return $refusal;
        }

        if ($plan) {

            // $this->paymentConfig();
            $provider = app(PayPalClient::class);
            $provider->setApiCredentials(config('paypal'));
            $provider->getAccessToken();
            $response = $provider->capturePaymentOrder($paypalOrder);
            $order_id = strtoupper(str_replace('.', '', uniqid('', true)));

            // $status  = ucwords(str_replace('_', ' ', $result['state']));

            if (isset($response['status']) && $response['status'] == 'COMPLETED') {
                if ($response['status'] == 'COMPLETED') {
                    $statuses = 'success';
                }
                $refusal = $this->refuseSpentPlanPurchase('PAYPAL', $purchase, $user, $paypalOrder);

                if ($refusal !== null) {
                    return $refusal;
                }

                $admin_payment_setting = getSuperAdminAllSetting();
                $currency = $admin_payment_setting['CURRENCY_NAME'];

                $order = new PlanOrder();
                $order->order_id = $order_id;
                $order->name = $user->name;
                $order->card_number = '';
                $order->card_exp_month = '';
                $order->card_exp_year = '';
                $order->plan_name = $plan->name;
                $order->plan_id = $plan->id;
                // Server-owned: was `$amount`, which is a ROUTE PARAMETER
                // ({id}/{amount}/plan-paypal-payment/, routes/web.php:601) -- so the recorded
                // amount was whatever the caller put in the URL, and `&amount=0` recorded a
                // zero-value purchase of a paid plan.
                //
                // PayPal IS verified on this path: capturePaymentOrder() above is an outbound
                // capture and the gate requires $response['status'] == 'COMPLETED', so a forged
                // return cannot activate a plan -- and what was paid is the plan of the order
                // written down in addpayment(), so this provider is NOT on the
                // config/payments.php map. Only the RECORDED price changes, which is why no
                // amount-mismatch refusal is added -- see GuardsPlanActivation.
                $order->price = $this->serverOwnedPlanPrice($plan, $purchase->coupon_code);
                $order->price_currency = $currency;
                $order->payment_type = 'PAYPAL';
                $order->payment_status = $statuses;
                $order->txn_id = (string) $paypalOrder;
                $order->receipt = '';
                $order->user_id = $user->id;
                $order->store_id = getCurrentStore();
                $order->save();


                $this->recordPlanCouponRedemption($this->planCouponForPricing($purchase->coupon_code), $user, $order_id);

                $assignPlan = $user->assignPlan($plan->id);
                if ($assignPlan['is_success']) {
                    \App\Services\PlanPurchaseIntent::attachOrder('PAYPAL', $purchase->reference, $order->id);

                    return redirect()->route('plan.index')->with('success', __('Plan activated Successfully.'));
                } else {
                    return redirect()->route('plan.index')->with('error', __($assignPlan['error']));
                }

                return redirect()
                    ->route('plan.index')
                    ->with('success', 'Transaction complete.');
            } else {
                return redirect()
                    ->route('plan.index')
                    ->with('error', $response['message'] ?? 'Something went wrong.');
            }
        } else {
            return redirect()->route('plan.index')->with('error', __('Plan is deleted.'));
        }
    }

}
