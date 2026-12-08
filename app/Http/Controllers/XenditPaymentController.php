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

                /*
                 * ââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââ
                 * `F229` / `GAP-449` -- THE XENDIT INVOICE ID IS THE INTENT'S REFERENCE, AND UNTIL
                 * THIS LINE EXISTED THIS WAS THE LAST PLAN RAIL THAT COULD BE SUBSTITUTED.
                 * ââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââââ
                 *
                 * WHAT THE RETURN USED TO DO, MEASURED FROM ITS OWN SOURCE: `planGetXenditStatus()`
                 * read the plan from `$request['plan']` -- a plain query parameter of the URL the
                 * buyer lands on, placed there by the `success_redirect_url` three lines above --
                 * and activated it on the single test `$getInvoice['status'] == 'PAID'`. That is a
                 * property of the INVOICE and says nothing about which plan the money was for, and
                 * no amount comparison stood anywhere on the path. So a buyer could pay for the
                 * cheapest plan and edit one query parameter on the way back to activate the
                 * dearest: `F229` substitution, exactly as `MolliePaymentController` and
                 * `CashfreeController` already had closed and this rail did not.
                 *
                 * AND THE SHARED SESSION KEY MADE IT WIDER THAN THE PLAN PAGE. `Session()->put(
                 * 'invoice', ...)` on the line above is the SAME KEY `PaymentService::processXendit()`
                 * writes for a STOREFRONT checkout, and no path `forget()`s it. A merchant who
                 * bought anything at all through Xendit on a storefront therefore held a PAID
                 * invoice in the one key this return reads, so the plan activation needed no plan
                 * purchase at all -- `App\Services\Payments\Refunds\XenditCaptureHandoff` carries
                 * that half of the measurement, because it is why the refund rail does not reuse
                 * this key either.
                 *
                 * THE INVOICE ID IS THE RIGHT REFERENCE for the same reason Mollie's payment id is:
                 * Xendit mints it here, in a server-to-server call, before the buyer leaves, and it
                 * is the value the return asks Xendit about. A caller cannot name it.
                 *
                 * FAIL CLOSED. Without the intent the return cannot tell which plan the money was
                 * for, which IS the defect. The invoice exists at this point but the buyer has not
                 * been sent to it, so nothing is captured; an unpaid Xendit invoice expires.
                 */
                $ssIntentReference = \App\Services\PlanPurchaseIntent::create([
                    'provider' => 'Xendit',
                    'reference' => is_array($invoice) ? ($invoice['id'] ?? null) : null,
                    'user_id' => $user->id ?? null,
                    'plan_id' => $plan->id,
                    'coupon_id' => isset($coupons) && $coupons ? $coupons->id : null,
                    'coupon_code' => $request->coupon,
                    'expected_amount' => (string) $get_amount,
                    'currency' => $CURRENCY_NAME,
                ]);

                if ($ssIntentReference === null) {
                    \Illuminate\Support\Facades\Log::warning('Xendit plan purchase refused: the purchase intent could not be recorded.', [
                        'plan_id' => $plan->id ?? null,
                        'user_id' => $user->id ?? null,
                        'reason' => 'F229 / GAP-449. Without the intent the return would read the '
                            . 'plan from a query parameter again, which is the substitution this '
                            . 'records closes. Nothing is captured yet: the buyer has not been '
                            . 'sent to the invoice.',
                    ]);

                    return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
                }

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

        /*
         * `F229` / `GAP-449` -- THE PLAN COMES FROM THE INTENT, NOT FROM `$request['plan']`.
         *
         * `$plan` above is `Plan::find($request['plan'])`: a query parameter of the URL the buyer
         * lands on. The only other test on this path is `$getInvoice['status'] == 'PAID'`, which is
         * a property of the invoice and names no plan, and nothing here compares the invoice's
         * amount with the plan's price. So one cheap paid invoice activated any plan named on the
         * way back, and a storefront Xendit purchase activated one with no plan purchase at all --
         * `PaywithXendit()` carries both measurements.
         *
         * `consumeForPlanBinding()` and not `verifyAndConsume()`, for the reason that method
         * states: it enforces the intent's existence, its purchaser and one consumption per
         * reference, and does NOT compare the captured amount, which would need a verified Xendit
         * amount contract this project does not have. The amount is server-owned at initiation in
         * any case (`'amount' => $get_amount`, computed from `$plan->price` less a server-resolved
         * coupon, in a server-to-server invoice creation), so a buyer cannot lower what Xendit
         * asks for. `D-31` requirement 8's BLOCKED status for the Xendit amount check stands.
         *
         * AFTER THE REPLAY GUARD, as Mollie, Cashfree, Tap and Paytm all are. The guard answers a
         * reference that has already activated a plan with its own refusal and gives the buyer who
         * paid the success they earned; checking the intent first would replace both answers with
         * "no intent exists".
         */
        [$ssIntentState, $ssIntent, $ssIntentReason] = \App\Services\PlanPurchaseIntent::consumeForPlanBinding(
            'Xendit',
            (string) $xenditReference,
            $user->id ?? null,
            $xenditReference
        );

        if ($ssIntentState !== \App\Services\PlanPurchaseIntent::VERIFIED) {
            \App\Services\PlanPurchaseIntent::recordRefusal(
                'Xendit',
                (string) $xenditReference,
                $ssIntentState . ': ' . $ssIntentReason,
                $xenditReference,
                $user->id ?? null
            );

            \Illuminate\Support\Facades\Log::warning('Xendit plan activation refused: the payment does not match a recorded purchase intent.', [
                'state' => $ssIntentState,
                'reason' => $ssIntentReason,
                'user_id' => $user->id ?? null,
            ]);

            return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
        }

        /* THE PLAN THE MONEY WAS ACTUALLY FOR. Everything below reads `$plan`. */
        $plan = Plan::find($ssIntent->plan_id);

        if (empty($plan)) {
            \Illuminate\Support\Facades\Log::warning('Xendit plan activation refused: the intent names a plan that no longer exists.', [
                'intent_plan_id' => $ssIntent->plan_id ?? null,
                'user_id' => $user->id ?? null,
            ]);

            return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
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
                /*
                 * `GAP-1180` / `J23` -- THE ORDER IS ATTACHED TO THE INTENT IT WAS PAID FOR.
                 *
                 * `PlanPurchaseIntent::unreconciled()` surfaces `status = consumed AND
                 * plan_order_id IS NULL`, which is the "captured and activated nothing" state an
                 * operator looks for. A rail that consumes and never attaches reports EVERY
                 * success in that state, so the real cases drown -- which is what
                 * `PlanIntentAttachmentCensusTest` records Cashfree and Mollie still doing. This
                 * rail attaches rather than joining them.
                 *
                 * AFTER `assignPlan()`, which is Paytm's reviewed ordering: it makes
                 * `plan_order_id` mean *"this purchase completed"* rather than *"an order row
                 * exists"*. The call is total and logs its own failures.
                 */
                \App\Services\PlanPurchaseIntent::attachOrder('Xendit', (string) $xenditReference, $order->id);

                return redirect()->route('plan.index')->with('success', __('Plan activated Successfully!'));
            } else {
                return redirect()->route('plan.index')->with('error', __($assignPlan['error']));
            }
        }

    }

}
