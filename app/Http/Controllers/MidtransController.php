<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\ApiController;
use App\Models\ActivityLog;

use App\Models\AppSetting;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Cart;
use App\Models\City;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderBillingDetail;
use App\Models\OrderCouponDetail;
use App\Models\OrderNote;
use App\Models\OrderTaxDetail;
use App\Models\Plan;
use App\Models\PlanCoupon;
use App\Models\PlanOrder;
use App\Models\PlanUserCoupon;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Models\UserCoupon;
use App\Models\Utility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Session;
use App\Http\Controllers\Concerns\GuardsPlanActivation;

class MidtransController extends Controller
{
    use GuardsPlanActivation;
    public function paywithMidtrans(Request $request)
    {
        $payment_setting = getSuperAdminAllSetting();
        $midtrans_secret = $payment_setting['midtrans_secret_key'];
        $currency = isset($payment_setting['currency']) ? $payment_setting['currency'] : 'USD';
        $user = Auth::user();
        $planID = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);
        $plan = Plan::find($planID);
        $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
        // try
        // {
            $price     = $plan->price;

                if(!empty($request->coupon))
                {
                    $coupons = $this->planCouponForRecording($request->coupon);

                    if (! $coupons) {
                        return redirect()->route('plan.index')->with('error', __('This coupon code is invalid or has expired.'));
                    }

                    if ($coupons->limit <= $coupons->used_coupon()) {
                        return redirect()->route('plan.index')->with('error', __('This coupon code has expired.'));
                    }

                    $price = $this->planPriceAfterCoupon($plan, $coupons);
                }

            if ($price <= 0) {
                $assignPlan = $this->activatePlanWithoutPayment($user, $coupons ?? null, function (string $orderID) use ($user, $plan, $currency): array {
                    $assignPlan = $user->assignPlan($plan->id);

                    if ($assignPlan['is_success']) {
                        PlanOrder::create([
                            'order_id' => $orderID,
                            'name' => null,
                            'email' => null,
                            'card_number' => null,
                            'card_exp_month' => null,
                            'card_exp_year' => null,
                            'plan_name' => $plan->name,
                            'plan_id' => $plan->id,
                            'price' => 0,
                            'price_currency' => !empty($currency) ? $currency : 'USD',
                            'txn_id' => '',
                            'payment_type' => 'Midtrans',
                            'payment_status' => 'success',
                            'receipt' => null,
                            'user_id' => $user->id,
                        ]);
                    }

                    return $assignPlan;
                });

                if (! $assignPlan['is_success']) {
                    return redirect()->route('plan.index')->with('error', __($assignPlan['error']));
                }

                return redirect()->route('plan.index')->with('success', __('Plan activated Successfully.'));
            }

            // The money can only be matched to a plan on the way back. While that is switched off, none is taken.
            $this->assertPlanActivationEnabled('midtrans', $plan->id);

            // Set your Merchant Server Key
            \Midtrans\Config::$serverKey = $midtrans_secret;
            // Set to Development/Sandbox Environment (default). Set to true for Production Environment (accept real transaction).
            \Midtrans\Config::$isProduction = false;
            // Set sanitization on (default)
            \Midtrans\Config::$isSanitized = true;
            // Set 3DS transaction for credit card to true
            \Midtrans\Config::$is3ds = true;
            $params = array(
                'transaction_details' => array(
                    'order_id' => $orderID,
                    'gross_amount' => $price,
                ),
                'customer_details' => array(
                    'first_name' => Auth::user()->name,
                    'last_name' => '',
                    'email' => Auth::user()->email,
                    'phone' => '8787878787',
                ),
            );
            $snapToken = \Midtrans\Snap::getSnapToken($params);

            $authuser = Auth::user();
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
                    'price' => $price == null ? 0 : $price,
                    'price_currency' => $currency,
                    'txn_id' => '',
                    'payment_type' => 'Midtrans',
                    'payment_status' => 'pending',
                    'receipt' => null,
                    'user_id' => $authuser->id,
                ]
            );
            $data = [
                'snap_token' => $snapToken,
                // P1-SEC-17 F2: the SERVER key is no longer handed to the view. It was printed as
                // `data-client-key` and, through route($fallback_url, $data), into the form action URL.
                'order_id' => $orderID,
                'plan_id' => $plan->id,
                'amount' => $price,
                'coupon_id' => !empty($request->coupon) ? $request->coupon : 0,
                'fallback_url' => 'plan.get.midtrans.status'
            ];
            return view('midtras.payment', compact('data'));

        // }
        // catch(\Exception $e)
        // {
        //     return redirect()->route('plan.index')->with('error', __($e->getMessage()));
        // }
    }

    public function planGetMidtransStatus(Request $request)
    {
        // FAIL CLOSED FIRST. The gate below reads status_code out of a JSON document the
        // BROWSER posts back (the Snap.js client result), and the plan is taken from
        // $request['plan_id'] while the order that gets flipped to 'succeeded' is found by
        // $request['order_id'] -- two independent caller-supplied values. See
        // config/payments.php.
        $this->assertPlanActivationEnabled('midtrans', $request->input('plan_id'));

        $response = json_decode($request->json, true);
        if (isset($response['status_code']) && $response['status_code'] == 200) {
            $plan = Plan::find($request['plan_id']);
            $user = auth()->user();
            $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
            try {
                $Order                 = PlanOrder::where('order_id', $request['order_id'])->first();
                $Order->payment_status = 'succeeded';
                $Order->save();

                $assignPlan = $user->assignPlan($plan->id);

                if (!empty($request['coupon_id'])) {
                    $coupons = PlanCoupon::whereRaw('BINARY `code` = ?', [$request['coupon_id']])->where('is_active', '1')->first();
                    if (!empty($coupons)) {
                        $userCoupon = new PlanUserCoupon();
                        $userCoupon->user_id = $user->id;
                        $userCoupon->coupon_id = $coupons->id;
                        $userCoupon->order = $request['order_id'];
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
            } catch (\Exception $e) {
                return redirect()->route('plan.index')->with('error', __($e->getMessage()));
            }
        } else {
            return redirect()->back()->with('error', $response['status_message']);
        }

    }

}
