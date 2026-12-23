<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Plan;
use App\Models\PlanOrder;
use App\Http\Controllers\Concerns\GuardsPlanActivation;
use Dipesh79\LaravelEsewa\LaravelEsewa as eSewa;

class ESewaPaymentController extends Controller
{
    use GuardsPlanActivation;

    public function addpayment(Request $request){
        $this->assertPlanActivationEnabled('esewa');

        $objUser               = \Auth::user();
        $planID                = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);
        $plan                  = Plan::find($planID);
        // GAP-529. The two arguments were DISCARDED: getSuperAdminAllSetting() declares none.
        // The operator's bag is nevertheless the right answer on this handler -- it is a PLAN
        // purchase (a merchant paying the platform), and CURRENCY_NAME is the platform's own
        // display label -- so the call is corrected to its real arity and the behaviour is
        // unchanged. Written out rather than left misleading: the shape invited a future reader
        // to 'fix' it towards the merchant's currency, which would be the wrong direction here.
        $admin_payment_setting = getSuperAdminAllSetting();
        $currency = $admin_payment_setting['CURRENCY_NAME'];
        if ($plan) {
            try {
                $couponRefusal = $this->planCouponRefusal($request->coupon);

                if ($couponRefusal !== null) {
                    return redirect()->back()->with('error', $couponRefusal);
                }

                $price = $this->serverOwnedPlanPrice($plan, $request->coupon);

                $orderID = strtoupper(str_replace('.', '', uniqid('', true)));

                config([
                    'esewa.scd' => isset($admin_payment_setting['esewa_merchant_key']) ? $admin_payment_setting['esewa_merchant_key'] : '',
                    'esewa.env' => ucfirst(isset($admin_payment_setting['esewa_mode']) ? $admin_payment_setting['esewa_mode'] : 'Sandbox'),
                ]);
                $payment    = new eSewa();
                $successURL = route('plan.esewa.payment.success', ['plan_id' => $planID,'coupon_code'=>$request->coupon,'amount' => $price,'plan' => $plan->id, 'status' => 'success']);
                $faildURL   = route('plan.esewa.payment.failure', ['status' => 'faild']);
                $pay        =  $payment->esewaCheckout($price, 0, 0, 0, $planID, $successURL, $faildURL);

                return redirect()->away($pay);
            } catch (\Exception $e) {
                return redirect()->back()->with('error', __($e->getMessage()));
            }
        } else {
            return redirect()->back()->with('error', __('Plan is deleted.'));
        }
    }

    public function success(Request $request){
        $this->assertPlanActivationEnabled('esewa', $request->plan_id);

        $admin_payment_setting = getSuperAdminAllSetting();
        $plan           = Plan::find($request->plan_id);

        // The plan must exist before anything is priced or activated. Previously a bad
        // plan_id reached `$plan->name` and 500ed with a half-built order in scope.
        if (empty($plan)) {
            abort(404, __('Plan not found.'));
        }

        // P0: price comes from the PLAN, never from the query string. See
        // priceFromPlanOrFail() for the bypass this closes.
        $serverPrice = $this->priceFromPlanOrFail($plan, $request);
        $user = \Auth::user();
        $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
        if ($request->status == 'success') {
            $order                 = new PlanOrder();
            $order->order_id       = $orderID;
            $order->name           = $user->name;
            $order->card_number    = '';
            $order->card_exp_month = '';
            $order->card_exp_year  = '';
            $order->plan_name      = $plan->name;
            $order->plan_id        = $plan->id;
            $order->price          = $serverPrice;
            $order->price_currency = $admin_payment_setting['CURRENCY_NAME'];
            $order->txn_id         = '';
            $order->payment_type   = 'ESewa';
            $order->payment_status = 'success';
            $order->receipt        = '';
            $order->user_id        = $user->id;
            $order->save();

            // The money is here: a coupon used up in the meantime is recorded, it refuses nothing.
            $this->recordPlanCouponRedemption($this->planCouponForPricing($request->coupon_code), $user, $orderID);

            $assignPlan = $user->assignPlan($plan->id);
            if($assignPlan['is_success'])
            {
                return redirect()->route('plan.index')->with('success', __('Plan activated Successfully.'));
            }else {
                return redirect()->back()->with('error', __($assignPlan['error']));
            }
        } else {
            return redirect()->route('plan.index')->with('error', __('Your Payment has failed!'));
        }
    }

    public function failure(){
        return redirect()->route('plan.index')->with('error', __('Your payment has failed.'));
    }

    public function Transactionfailure($slug){
        return redirect()->route('checkout', $slug)->with('error', __('Transaction has been failed!'));
    }

    /**
     * RECOMPUTE THE PRICE SERVER-SIDE AND REFUSE A RETURN THAT CLAIMS A DIFFERENT ONE.
     *
     * THE DEFECT THIS CLOSES (P0, revenue bypass). success() took BOTH the plan and the
     * price from the query string and then hardcoded `payment_status = 'success'` before
     * calling assignPlan(), with no verification against the provider and no signature.
     * One authenticated GET to this route therefore activated any paid plan for zero:
     * `?plan_id=<id>&amount=0` (eSewa additionally supplied its own `status=success`,
     * which is attacker-controlled like everything else on the URL). The replayable URL
     * is published by this controller's own addpayment(), so a merchant who starts one
     * legitimate checkout holds every parameter needed to replay it.
     *
     * WHY AN AMOUNT CHECK IS THE RIGHT FIX HERE AND CANNOT BREAK A REAL PAYMENT: the
     * amount on a legitimate return is the one THIS SERVER put into the success_url in
     * addpayment(), computed from $plan->price and a validated coupon. Recomputing it and
     * comparing is therefore a no-op for every genuine return, and it rejects the
     * zero-amount replay outright.
     *
     * THE COUPON IS LOOKED UP WITHOUT `is_active` ON PURPOSE. addpayment() deactivates a
     * coupon once its limit is reached, so a coupon that was valid when checkout started
     * can be inactive by the time the provider returns. Filtering on is_active here would
     * recompute a HIGHER price than the server itself advertised and 403 a paid customer.
     * The coupon still has to exist, so this cannot be used to invent a discount.
     *
     * WHAT THIS DOES NOT DO, AND MUST NOT BE READ AS DOING: it does not verify that any
     * money moved. A URL that states the plan's own price passes it, and for five weeks that was
     * a free plan. Since 2026-12-22 `assertPlanActivationEnabled()` refuses both doors until the
     * payment is asked about at the provider; see config/payments.php for the conditions.
     */
    private function priceFromPlanOrFail(Plan $plan, Request $request): float
    {
        $price = $this->serverOwnedPlanPrice($plan, $request->coupon_code);

        if ($request->has('amount')) {
            $claimed = round((float) $request->amount, 2);

            // 0.009 rather than an equality test: these amounts travel through a query
            // string and back, so a half-cent of float noise must not 403 a real payment.
            if (abs($claimed - $price) > 0.009) {
                \Log::warning('Plan payment return rejected: claimed amount does not match the plan price.', [
                    'controller' => static::class,
                    'plan_id'    => $plan->id,
                    'claimed'    => $claimed,
                    'expected'   => $price,
                    'user_id'    => optional(\Auth::user())->id,
                ]);

                abort(403, __('The payment amount does not match the plan price.'));
            }
        }

        return $price;
    }
}
