<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\ApiController;
use App\Models\ActivityLog;

use App\Models\AppSetting;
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
use App\Models\UserCoupon;
use App\Models\Utility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use App\Xendit\Xendit;
use App\Xendit\Invoice;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Cache;

use App\Http\Controllers\Concerns\GuardsPlanActivation;

class XenditPaymentController extends Controller
{
    use GuardsPlanActivation;

    public function PaywithXendit(Request $request)
    {
        $planID = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);
        $plan   = Plan::find($planID);

        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        $user = \Auth::user();
        $admin_payment_setting = getSuperAdminAllSetting();
        $xendit_api = $admin_payment_setting['Xendit_api_key'];
        $CURRENCY_NAME = $admin_payment_setting['CURRENCY_NAME'];
        $CURRENCY = $admin_payment_setting['CURRENCY'];

        $orderID = $request->user_id . date('YmdHis');
        try
        {
            if ($plan) {
                $get_amount = $plan->price;


                if (isset($request->coupon) && !empty($request->coupon)) {
                    $request->coupon = trim($request->coupon);

                    $coupons         = PlanCoupon::whereRaw('BINARY `code` = ?', [$request->coupon])->where('is_active', '1')->first();
                    if (!empty($coupons)) {
                        $usedCoupun             = $coupons->used_coupon();
                        $discount_value         = ($get_amount / 100) * $coupons->discount;
                        $plan->discounted_price = $get_amount - $discount_value;

                        if ($usedCoupun >= $coupons->limit) {
                            return redirect()->back()->with('error', __('This coupon code has expired.'));
                        }
                        $get_amount     = $get_amount - $discount_value;
                        $coupon_id = $coupons->id;
                    } else {
                        return redirect()->back()->with('error', __('This coupon code is invalid or has expired.'));
                    }
                }
                if(empty($coupons)){
                    $response = ['orderId' => $orderID, 'user' => $user, 'get_amount' => $get_amount, 'plan' => $plan, 'currency' => $CURRENCY_NAME ];
                }else{

                    $response = ['orderId' => $orderID, 'user' => $user, 'get_amount' => $get_amount, 'plan' => $plan, 'currency' => $CURRENCY_NAME ,'coupon_id' => $coupons->id];
                }

                Xendit::setApiKey($xendit_api);
                $params = [
                    'external_id' => $orderID,
                    'payer_email' => Auth::user()->email,
                    'description' => 'Payment for order ' . $orderID,
                    'amount' => $get_amount,
                    'callback_url' =>  route('plan.xendit.status'),
                    'success_redirect_url' => route('plan.xendit.status', $response),
                    'failure_redirect_url' => route('plan.index'),
                ];

                $invoice = Invoice::create($params);

                Session()->put('invoice',$invoice);

                return redirect($invoice['invoice_url']);
            }
        }
        catch(\Exception $e)
        {

            return redirect()->route('plan.index')->with('error', __($e->getMessage()));
        }

    }

    public function planGetXenditStatus(Request $request)
    {
        $admin_payment_setting = getSuperAdminAllSetting();

        $xendit_api = $admin_payment_setting['Xendit_api_key'];
        $currency = $admin_payment_setting['CURRENCY_NAME'];

        $plan    = Plan::find($request['plan']);
        $user    = \Auth::user();

        $session = Session()->get('invoice');

        /*
         * ═══════════════════════════════════════════════════════════════════════════════════════
         * ONE XENDIT INVOICE, ONE PLAN ACTIVATION — `GAP-440`, closed because of `J28`.
         * ═══════════════════════════════════════════════════════════════════════════════════════
         *
         * WHY NOW. Replaying this return used to RESET the merchant's expiry to
         * `now() + 1 month`, so a merchant with time left LOST it -- self-harming, which is why
         * `GAP-440` could sit open as a structural finding. Owner ruling `J28` (2026-12-02) made
         * `App\Support\Saas\RenewalAnchor` measure a same-plan assignment from the stored expiry
         * while it is still in the future, so the identical replay now ADDS a month.
         *
         * AND THIS RAIL'S EXPOSURE IS THE LONGEST-LIVED OF THE THREE. `Session()->put('invoice')`
         * in `PaywithXendit()` has NO `forget()` anywhere in this file, so one paid invoice stays
         * spendable for the whole life of the session -- the identical finding
         * `PlanActivationReplayGuardTest` recorded against Mollie, whose clear existed and was
         * unreachable. The unique key on `plan_orders.order_id` does not help here either:
         * `order_id` is `$request->orderId`, caller-supplied and NOT the value verified, so a
         * replay simply varies it while the session invoice still reads PAID.
         *
         * THE REFERENCE IS READ NULL-SAFELY ON PURPOSE. `$session['id']` on a null session raises
         * "Trying to access array offset on value of type null", which Laravel promotes to an
         * ErrorException -- the behaviour `Invoice::retrieve($session['id'])` below has always
         * had. Reading it defensively HERE keeps that unchanged rather than moving the error
         * earlier: an unusable reference cannot be the key of a prior row, so the guard answers
         * null and the handler carries on exactly as before.
         *
         * WHY ABOVE `Invoice::retrieve()` AND ABOVE `setApiKey()`. A known-spent invoice should
         * not cost an outbound call, and a refusal behind the Xendit SDK could not be driven from
         * this container at all. Moving `setApiKey()` below the guard also means a replay is
         * refused on an installation whose key has since been rotated away.
         *
         * Driven by `tests/Feature/Security/PlanActivationRailguardTest`.
         */
        $xenditReference = is_array($session) ? ($session['id'] ?? null) : null;

        $planActivationReplay = $this->refusePlanActivationReplay(
            'Xendit',
            $xenditReference,
            $plan,
            $user
        );

        if ($planActivationReplay !== null) {
            return $planActivationReplay;
        }

        Xendit::setApiKey($xendit_api);

        $getInvoice = Invoice::retrieve($session['id']);
        $orderID = time();
        if($getInvoice['status'] == 'PAID'){
            if ($request->has('coupon_id') && $request->coupon_id != '') {
                $coupons = PlanCoupon::find($request->coupon_id);
                if (!empty($coupons)) {
                    $userCoupon         = new PlanUserCoupon();
                    $userCoupon->user_id   = $user->id;
                    $userCoupon->coupon_id = $coupons->id;
                    $userCoupon->order  = $request->orderId;
                    $userCoupon->save();

                    $usedCoupun = $coupons->used_coupon();
                    if ($coupons->limit <= $usedCoupun) {
                        $coupons->is_active = 0;
                        $coupons->save();
                    }
                }
            }

            $order                 = new PlanOrder();
            $order->order_id       = $request->orderId;
            $order->name           = $user->name;
            $order->card_number    = '';
            $order->card_exp_month = '';
            $order->card_exp_year  = '';
            $order->plan_name      = $plan->name;
            $order->plan_id        = $plan->id;
            // Server-owned: was `$request['get_amount'] == null ? 0 : $request['get_amount']`.
            // Xendit IS verified on this path ($getInvoice['status'] == 'PAID'), so only the
            // RECORDED price changes. This gateway carries the coupon as an id rather than a
            // code, so the code is resolved before pricing.
            $order->price          = $this->serverOwnedPlanPrice(
                $plan,
                optional($request->coupon_id ? PlanCoupon::find($request->coupon_id) : null)->code
            );
            $order->price_currency = $currency;
            /*
             * THE XENDIT INVOICE ID, AND IT IS WHAT MAKES THE GUARD ABOVE REAL.
             *
             * This was `''`, so nothing identifying the payment was ever stored and
             * `existingPlanOrderForProviderTxn()` would have had nothing to find. That is not a
             * smaller defect than a missing guard -- it is the same one wearing a guard: measured
             * on Tap, the whole replay suite stayed green with the guard in place and `txn_id`
             * back at `''`.
             *
             * It is the SAME local the guard is keyed on, so the recorded value cannot drift away
             * from the looked-up one, and
             * `PlanActivationReplayGuardTest::test_each_guarded_handler_records_the_very_reference_it_keys_on`
             * asserts exactly that for every file calling the guard.
             *
             * NOTE THIS IS NOT `order_id`, which stays `$request->orderId` -- caller-supplied and
             * not the value verified. That column's provenance is `GAP-440`'s own finding and is
             * deliberately left alone here: changing it would move this rail between the census's
             * buckets on a different axis from the one this slice is closing.
             */
            $order->txn_id         = (string) $xenditReference;
            $order->payment_type   = __('Xendit');
            $order->payment_status = 'succeeded';
            $order->receipt        = null;
            $order->user_id        = $user->id;
            $order->save();


            $assignPlan = $user->assignPlan($plan->id, $request->payment_frequency);

            if ($assignPlan['is_success']) {
                return redirect()->route('plan.index')->with('success', __('Plan activated Successfully!'));
            } else {
                return redirect()->route('plan.index')->with('error', __($assignPlan['error']));
            }
        }

    }

}
