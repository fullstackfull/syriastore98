<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Plan;
use App\Models\PlanOrder;
use Exception;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\Concerns\GuardsPlanActivation;

class SspayController extends Controller
{
    use GuardsPlanActivation;
    public $secretKey, $callBackUrl, $returnUrl, $categoryCode, $is_enabled;

    public function __construct()
    {

        $payment_setting = getSuperAdminAllSetting();

        $this->secretKey = isset($payment_setting['sspay_secret_key']) ? $payment_setting['sspay_secret_key'] : '';
        $this->categoryCode = isset($payment_setting['sspay_category_code']) ? $payment_setting['sspay_category_code'] : '';
        $this->is_enabled = isset($payment_setting['is_sspay_enabled']) ? $payment_setting['is_sspay_enabled'] : 'off';
    }

    public function SspayPaymentPrepare(Request $request)
    {
        $this->assertPlanActivationEnabled('sspay');


        try {
            $planID = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);
            $plan = Plan::find($planID);

            if ($plan) {
                $get_amount = $plan->price;

                if (!empty($request->coupon)) {
                    $coupons = $this->planCouponForRecording($request->coupon); // portable; see the callback's note
                    if (!empty($coupons)) {
                        $usedCoupun = $coupons->used_coupon();
                        $discount_value = ($plan->price / 100) * $coupons->discount;
                        $get_amount = $plan->price - $discount_value;

                        if ($coupons->limit <= $usedCoupun) {
                            return redirect()->back()->with('error', __('This coupon code has expired.'));
                        }
                    } else {
                        return redirect()->back()->with('error', __('This coupon code is invalid or has expired.'));
                    }
                }
                $coupon = (empty($request->coupon)) ? "0" : $request->coupon;
                $this->callBackUrl = route('plan.sspay.callback', [$plan->id, $get_amount, $coupon]);
                $this->returnUrl = route('plan.sspay.callback', [$plan->id, $get_amount, $coupon]);

                $Date = date('d-m-Y');
                $ammount = $get_amount;
                $billName = $plan->name;
                $description = $plan->name;
                $billExpiryDays = 3;
                $billExpiryDate = date('d-m-Y', strtotime($Date . ' + 3 days'));
                $billContentEmail = "Thank you for purchasing our product!";

                $some_data = array(
                    'userSecretKey' => $this->secretKey,
                    'categoryCode' => $this->categoryCode,
                    'billName' => $billName,
                    'billDescription' => $description,
                    'billPriceSetting' => 1,
                    'billPayorInfo' => 1,
                    'billAmount' => 100 * $ammount,
                    'billReturnUrl' => $this->returnUrl,
                    'billCallbackUrl' => $this->callBackUrl,
                    'billExternalReferenceNo' => 'AFR341DFI',
                    'billTo' => \Auth::user()->name,
                    'billEmail' => \Auth::user()->email,
                    'billPhone' => '000000000',
                    'billSplitPayment' => 0,
                    'billSplitPaymentArgs' => '',
                    'billPaymentChannel' => '0',
                    'billContentEmail' => $billContentEmail,
                    'billChargeToCustomer' => 1,
                    'billExpiryDate' => $billExpiryDate,
                    'billExpiryDays' => $billExpiryDays
                );
                $curl = curl_init();
                curl_setopt($curl, CURLOPT_POST, 1);
                curl_setopt($curl, CURLOPT_URL, 'https://sspay.my/index.php/api/createBill');
                curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($curl, CURLOPT_POSTFIELDS, $some_data);
                $result = curl_exec($curl);

                $info = curl_getinfo($curl);
                curl_close($curl);
                $obj = json_decode($result);

                return redirect('https://sspay.my/' . $obj[0]->BillCode);
            } else {
                return redirect()->route('plan.index')->with('error', __('Plan is deleted.'));
            }
        } catch (Exception $e) {
            return redirect()->back()->with('error', __($e->getMessage()));
        }
    }

    public function SspayPlanGetPayment(Request $request, $planId, $getAmount, $couponCode)
    {
        // FAIL CLOSED FIRST. The gate below is `$request->status_id == 1`, a query parameter --
        // and the initiator registers ONE url as billReturnUrl AND billCallbackUrl (:53-54), so
        // there is not even a server-to-server channel to tell apart from the browser. The plan
        // and the price are both route parameters. See config/payments.php.
        $this->assertPlanActivationEnabled('sspay', $planId);

        /*
         * PORTABLE AND CASE-EXACT -- `GuardsPlanActivation::planCouponForRecording()`, the same
         * conversion `TapPaymnetController` records. `PlanCoupon::whereRaw('BINARY `code` = ?')`
         * is MySQL-only: on SQLite it is a hard syntax error (`near "`code`": syntax error`), and
         * it runs here BEFORE this method's `try`, so the coupon arm of an Sspay plan return could
         * not be driven at all and the defect below was invisible. It also dereferenced `->id` on
         * a null coupon, so an unknown code was a 500 rather than a plan bought at full price.
         */
        $coupons = $couponCode != 0 ? $this->planCouponForRecording($couponCode) : null;

        $plan = Plan::find($planId);
        $user = auth()->user();
        $admin_payment_setting = getSuperAdminAllSetting();
        $currency = $admin_payment_setting['CURRENCY_NAME'];
        // $request['status_id'] = 1;

        // 1=success, 2=pending, 3=fail
        try {
            $orderID = strtoupper(str_replace('.', '', uniqid('', true)));

            /*
             * `plan_orders.txn_id` IS `NOT NULL` AND THIS HANDLER NEVER SET IT [2026-12-06, found
             * while fixing `F-2`].
             *
             * WHAT PRODUCTION DID, which is the serious half and was measured rather than reasoned
             * about -- `verify-plan-order-txn-id-strict-mode-on-mysql.php`, 17 checks / 0 failures
             * on MariaDB 10.11.14. Production is `DB_CONNECTION=mysql` and that connection ships
             * `'strict' => false`, so Laravel sends `sql_mode='NO_ENGINE_SUBSTITUTION'` and the
             * server's own `STRICT_TRANS_TABLES` default does not decide this. The INSERT omitted
             * the column -- Eloquent sends only the attributes that were set -- and a non-strict
             * session substitutes the implicit default: **the row was accepted and stored with
             * `txn_id = ''`**. No exception, so no `catch`, no error page, no log line; the engine
             * raised session warning 1364 and PDO turns a warning into nothing, nothing in this
             * application reads `SHOW WARNINGS`, and one SELECT later it is gone. A column
             * constraint the schema declares was turned by the connection's own `sql_mode` into a
             * silent substitution, on the ONE value needed to reconcile a captured subscription
             * payment against the provider's ledger. Every such row also sits permanently outside
             * replay detection, because `existingPlanOrderForProviderTxn()` refuses an empty
             * reference as a key -- correctly, which makes the blindness a cost of the empty string
             * rather than a defect in the guard. This repository has no production access (incident
             * #120 forbids restoring a copy here), so the count of affected rows is unknown and is
             * not claimed; what is established is what the engine does with the statement this
             * handler sent.
             *
             * AND IT WAS LOUD IN THE OTHER DIRECTION, which is why no test ever saw the silent one:
             * the `mariadb` connection ships `'strict' => true` (1364, refused, nothing written)
             * and the suite's SQLite rejects it outright -- MEASURED: *"NOT NULL constraint failed:
             * plan_orders.txn_id"*, which `catch (Exception $e)` turned into a raw SQL message
             * flashed at a merchant who had just paid, with no PlanOrder and no plan. So on SQLite
             * the whole success arm of this return, the coupon redemption below included, was
             * unreachable from any test. One statement, three engines, three outcomes.
             *
             * The PROVIDER'S OWN REFERENCE is preferred over the empty string the house default
             * (`PaytrController`) uses, because it is what `existingPlanOrderForProviderTxn()`
             * keys replay detection on and an empty reference can never match a prior row. The
             * minted order id is the fallback so the column is never empty and never null.
             */
            $providerTxn = $request->input('transaction_id', $request->input('billcode'));
            $providerTxn = is_scalar($providerTxn) ? trim((string) $providerTxn) : '';
            $txnId = $providerTxn !== '' ? $providerTxn : $orderID;
            if ($request->status_id == 3) {
                $statuses = 'Fail';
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
                $order->payment_type = 'Sspay';
                $order->payment_status = $statuses;
                $order->receipt = '';
                $order->txn_id = $txnId;
                $order->user_id = $user->id;
                $order->save();
                return redirect()->route('plan.index')->with('success', __('Your Transaction is fail please try again.'));
            } else if ($request->status_id == 2) {
                $statuses = 'pandding';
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
                $order->payment_type = 'Sspay';
                $order->payment_status = $statuses;
                $order->receipt = '';
                $order->txn_id = $txnId;
                $order->user_id = $user->id;
                $order->save();
                return redirect()->route('plan.index')->with('success', __('Your transaction on pending'));
            } else if ($request->status_id == 1) {
                $statuses = 'success';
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
                $order->payment_type = 'Sspay';
                $order->payment_status = $statuses;
                $order->receipt = '';
                $order->txn_id = $txnId;
                $order->user_id = $user->id;
                $order->save();
                $assignPlan = $user->assignPlan($plan->id);
                /*
                 * `F-2` [2026-12-06, from an independent review] -- A PLAN COUPON IS NOT A
                 * STOREFRONT COUPON, AND THIS RESOLVED ONE AS THE OTHER.
                 *
                 * This was `Coupon::find($request->coupon_id)` followed by `new UserCoupon()`.
                 * `$request['coupon_id']` is overwritten above with a **`PlanCoupon`** id, and
                 * `plan_coupons` and `coupons` both start at id 1, so the row landed against
                 * whatever STOREFRONT coupon shared that id -- guaranteed to be a real one,
                 * because `user_coupons.coupon_id` is foreign-keyed to `coupons.id`. Every coupon
                 * cap in this application counts `user_coupons` by `coupon_id` alone, so a SaaS
                 * plan purchase spent an unrelated store's shopper allowance, and the request then
                 * DIED on `Coupon::used_coupon()`, which does not exist -- after the insert had
                 * committed and after `assignPlan()` had granted the plan.
                 *
                 * `$coupons` here is the `PlanCoupon` already resolved above from the route's
                 * CODE, so the request round-trip through `coupon_id` is gone as well: the subject
                 * is derived from the server-resolved row, never re-read from request input.
                 * {@see \App\Http\Controllers\Concerns\GuardsPlanActivation::recordPlanCouponRedemption()}
                 * carries the full account and is shared with the two sibling handlers that had
                 * the identical block.
                 */
                $this->recordPlanCouponRedemption($coupons, $user, $orderID);
                if ($assignPlan['is_success']) {
                    return redirect()->route('plan.index')->with('success', __('Plan activated Successfully.'));
                } else {
                    return redirect()->route('plan.index')->with('error', __($assignPlan['error']));
                }
            } else {
                return redirect()->route('plan.index')->with('error', __('Plan is deleted.'));
            }
        } catch (Exception $e) {

            return redirect()->route('plan.index')->with('error', __($e->getMessage()));
        }
    }

}
