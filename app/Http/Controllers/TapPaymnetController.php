<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Order;
use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\PlanCoupon;
use App\Models\Coupon;
use App\Models\PlanUserCoupon;
use Illuminate\Http\Request;
use App\Package\Payment;

use Illuminate\Support\Facades\Auth;

use App\Http\Controllers\Concerns\GuardsPlanActivation;

class TapPaymnetController extends Controller
{
    use GuardsPlanActivation;

    //
    public function planPayWithTap(Request $request)
    {
        $payment_setting = getSuperAdminAllSetting();
        $tap_secret_key = isset($payment_setting['tap_secret_key']) ? $payment_setting['tap_secret_key'] : '';

        $currency = isset($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'USD';
        $planID = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);

        $plan = Plan::find($planID);
        $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
        $user = Auth::user();

        if ($plan) {
            try {
                $price = $plan->price;
                if (!empty($request->coupon))
                {
                    $coupons = PlanCoupon::whereRaw('BINARY `code` = ?', [$request->coupon])->where('is_active', '1')->first();
                    if ($coupons) {
                        $coupon_code = $coupons->code;
                        $usedCoupun     = $coupons->used_coupon();
                        if ($coupons->limit == $usedCoupun) {
                            $res_data['error'] = __('This coupon code has expired.');
                        } else {
                            $discount_value = ($plan->price / 100) * $coupons->discount;
                            $price  = $price - $discount_value;
                            if ($price < 0) {
                                $price = $plan->price;
                            }
                            $coupon_id = $coupons->id;
                        }
                    }else {
                        return redirect()->back()->with('error', __('This coupon code is invalid or has expired.'));
                    }
                }

                // Instantiate Payment class directly
                $tapPay = new Payment(['tap_secret_key'=> $tap_secret_key]);

                return $tapPay->charge([
                    'amount' => $price,
                    'currency' => $currency,
                    'threeDSecure' => 'true',
                    'description' => 'test description',
                    'statement_descriptor' => 'sample',
                    'customer' => [
                        'first_name' => Auth::user()->name,
                        'email' => Auth::user()->email,
                    ],
                    'source' => [
                        'id' => 'src_card'
                    ],
                    'post' => [
                        'url' => null
                    ],
                    'redirect' => [
                        'url' => route('plan.get.tap.status', [ 'plan' =>$plan->id,
                        'amount' => $price,
                        'coupon_code' => $request->coupon,
                        ])
                    ]
                ],true);

            } catch (\Exception $e) {
                return redirect()->route('plan.index')->with('error', __($e->getMessage()));
            }
        }
        else{
            return redirect()->back()->with('error',__('Something went wrong.'));
        }
    }


    /**
     * The refusal this handler answers a return it cannot verify with. Named so a test can key on
     * the REASON rather than on the status -- a success here is also a 302 to `plan.index`, and the
     * pre-fix behaviour flashed a PDO message from an unrelated line, so "an error was flashed" is
     * not evidence of a refusal.
     */
    public const UNVERIFIABLE_TAP_RETURN = 'Plan was not activated, Please try again.';

    /**
     * THE TAP PLAN RETURN. ITS VERIFICATION USED TO BE SKIPPABLE BY DELETING ONE QUERY PARAMETER.
     * =============================================================================================
     *
     * `GAP-440`. Until 2026-12-01 the whole verification sat inside
     * `if (isset($request->tap_id) && $payment_setting['tap_secret_key'])`. `Request` defines
     * `__isset()`, so an ABSENT `tap_id` made the first operand false and `&&` short-circuited --
     * the settings read never happened, so there was no undefined-key error either, and no cURL was
     * attempted. Execution fell through to `new PlanOrder` with `payment_status = 'success'` at the
     * plan's own price and then to `assignPlan()`.
     *
     * **So any merchant with a web session and a verified e-mail could send
     * `GET /plan-get-tap-status?plan=<any paid plan id>` and be given that plan** -- no Tap account,
     * no configured key, no network, repeatable. That is a FREE ACTIVATION, not a replay, on a
     * provider `config/payments.php` classifies as verified and therefore does not fail closed.
     *
     * THE SHAPE IS NOT INVENTED HERE. `PaymentController`'s Benefit block is this rail's storefront
     * twin, and its docblock already said of this handler: *"`Tap`'s reads
     * `if (isset($request->tap_id))`: no id, no lookup, order written. Copying that would leave a
     * verification any shopper defeats by deleting one query parameter from their own return URL --
     * which is not a weaker control, it is none."* It then recorded that Tap's arm was
     * *"deliberately NOT changed here"*, because that task was a storefront one. Nobody applied it
     * to the plan arm; this does, with the same fail-closed boolean and the same ordering.
     *
     * WHY THIS DOES NOT WAIT ON OWNER QUESTION `B1`, which holds the rest of `GAP-440` unfixed.
     * `B1` asks whether `assignPlan()` should accumulate remaining entitlement rather than reset
     * it, so it governs refusals that take something from a merchant who really paid. **A Tap return
     * carrying no charge id did not come from Tap**, so refusing it takes nothing from anyone.
     *
     * FAIL CLOSED, AND THE MISSING KEY IS NOW A REFUSAL RATHER THAN A BYPASS. `$verified` starts
     * false and only the provider answering `CAPTURED` sets it true; an unconfigured
     * `tap_secret_key`, a non-string or empty `tap_id`, an unreachable provider and a status that is
     * not `CAPTURED` all leave it false. The `isset()` on the settings array is kept because
     * `getSuperAdminAllSetting()` legitimately returns an array without that key.
     *
     * WHAT THIS DOES NOT CLAIM, AND THE RESIDUALS ARE NAMED SO THE FIX IS NOT OVER-READ. It closes
     * the arm that needed no payment at all. It does NOT make this rail trustworthy, and two things
     * stay open — both found by hand-reviewing this very fix:
     *
     *   1. **THE CHARGE IS BOUND TO NEITHER THE PLAN NOR THE AMOUNT.** `$plan` is
     *      `Plan::find($request->plan)` — caller-named — and nothing compares the charge's amount
     *      or currency with `serverOwnedPlanPrice()`. So a merchant who really pays for the
     *      CHEAPEST plan can present that `CAPTURED` charge and name the DEAREST one. The trait's
     *      header explains why no blind amount comparison is added (a verified provider may post
     *      minor units, and refusing real payments is worse), so this is a known deferral rather
     *      than an oversight — but it is now the sharpest thing left here.
     *   2. ~~**THE CHARGE IS NOT CLAIMED, so it is re-presentable.** That is `GAP-440`'s replay
     *      half for this rail, which waits on owner question `B1`.~~ **CLOSED 2026-12-01, AND THE
     *      REASON THIS BULLET GAVE FOR LEAVING IT OPEN WAS FALSE.** Two independent reviews of
     *      this fix refuted it separately, both by reading `GuardsPlanActivation`:
     *      `refusePlanActivationReplay()`'s refusal arms never call `assignPlan()` at all, and its
     *      same-buyer arm calls it only `if (! $alreadyHoldsIt)` -- so no arm of that guard can
     *      reset or extend an expiry. `B1` asks whether a NEW genuine purchase should accumulate
     *      remaining entitlement rather than reset it; the guard permits no new purchase at all,
     *      so `B1` was never implicated. The real blocker was narrower, was in THIS file, and was
     *      not the owner's: `$order->txn_id = time()` was overwritten by `$order->txn_id = ''`
     *      three lines later, so no reference was recorded for any guard to key on. Both halves
     *      are now done -- the guard above the outbound call, and the charge id recorded below --
     *      the same two-part repair `BenefitPaymentController`'s own comment records having
     *      needed. Mutation-proved both ways: with the guard removed 4 of
     *      `PlanActivationReplayGuardTest`'s Tap cases fail, and with the reference discarded
     *      again its recording census fails.
     *
     * The positive path also still cannot be exercised from this environment, because `getCharge()`
     * is a live cURL on an object constructed inside the method.
     */
    public function planGetTapStatus(Request $request)
    {
        $payment_setting = getSuperAdminAllSetting();
        try {
            $verified = false;
            $tapChargeId = $request->tap_id;
            $tapSecretKey = isset($payment_setting['tap_secret_key']) ? $payment_setting['tap_secret_key'] : '';

            $plan = Plan::find($request->plan);
            $user = \Auth::user();

            /*
             * ONE CHARGE, ONE ACTIVATION -- and ABOVE the outbound call, which is the trait's own
             * documented rule for three reasons: a known-spent reference should not cost a network
             * call, nothing in the reference's meaning depends on the verification, and a guard
             * placed AFTER the call cannot be driven from a container no payment provider is
             * reachable from. `PlanActivationReplayGuardTest`'s first version passed 12 of 12
             * against unguarded code for exactly that reason.
             *
             * The guard is keyed on `plan_orders.txn_id`, so it is only as good as the reference
             * the success path records -- see the `txn_id` write below, which used to be ''.
             */
            if (is_string($tapChargeId) && $tapChargeId !== '') {
                $tapReplay = $this->refusePlanActivationReplay('Tap', $tapChargeId, $plan, $user);

                if ($tapReplay !== null) {
                    return $tapReplay;
                }
            }

            if (is_string($tapChargeId) && $tapChargeId !== '' && $tapSecretKey) {
                $tapPay       = new Payment(['tap_secret_key' => $tapSecretKey]);
                $tapPayStatus = $tapPay->getCharge($tapChargeId);

                /*
                 * THE SHARED CAPTURE PREDICATE — owner decision `J4`.
                 *
                 * This was `is_object(...) && isset(...->status) && $tapPayStatus->status ==
                 * "CAPTURED"`, which is the same decision spelled a third way. `J4` adopts tap's
                 * own `CAPTURED` state as the ONE predicate for every tap-backed rail; the three
                 * defensive clauses are now inside `TapChargeCapture`, which is default-deny for
                 * `false` (`getCharge()`'s answer for a null id), for a body with no `status`, and
                 * for a non-string `status`.
                 *
                 * The loose `==` is gone with them. It is a no-op between two strings and a hazard
                 * the moment a provider answers a non-string, and a money decision should not rest
                 * on the corners of PHP's loose comparison.
                 */
                if (\App\Support\Payments\TapChargeCapture::isCaptured($tapPayStatus)) {
                    $verified = true;
                }
            }

            if (! $verified) {
                return redirect()->route('plan.index')->with('error', __(self::UNVERIFIABLE_TAP_RETURN));
            }

            $currency = isset($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'USD';
            $orderID = strtoupper(str_replace('.', '', uniqid('', true)));

            // `$plan` and `$user` are resolved above the replay guard, which needs both.
            $coupanCode = $request->coupon_code;
            // Server-owned: was `$request->amount`. See GuardsPlanActivation.
            //
            // THIS COMMENT USED TO SAY "This provider verifies with Tap ... so only the RECORDED
            // price changes", AND THAT WAS FALSE ABOUT FORGERY UNTIL 2026-12-01 (`GAP-440`): the
            // verification sat inside `isset($request->tap_id)`, so a return with no charge id
            // skipped it entirely and activated a paid plan for nothing. The refusal above now
            // makes the claim true as far as it goes.
            //
            // AS FAR AS IT GOES. The charge is verified CAPTURED and bound to NEITHER this plan
            // nor this amount. The REPLAY half is closed as of 2026-12-01 (the guard above the
            // outbound call, and the `txn_id` write below), so what is left is SUBSTITUTION: a
            // merchant who really pays for the cheapest plan can present that CAPTURED charge
            // once and name the dearest.
            //
            // NO AMOUNT-MISMATCH REFUSAL IS ADDED, AND THE REASON THIS COMMENT USED TO GIVE WAS
            // WRONG. It said "the unit Tap posts back cannot be established from this
            // environment". An independent review refuted that from inside this same file:
            // `planPayWithTap()` sends 'amount' => $price in major units from the same
            // computation, so the unit IS known here. The honest reason to defer is different and
            // narrower -- a verified provider may apply its own per-currency rounding, and a BHD
            // store carries 3 decimals (`J23`), so a blind comparison can refuse a payment that
            // really moved, which is worse than the substitution. That makes it an owner-facing
            // money decision, not an unknowable. Carried by `GAP-440` and `J23`.
            $getAmount = $plan ? $this->serverOwnedPlanPrice($plan, $coupanCode) : 0;

            $order = new PlanOrder();
            $order->order_id = $orderID;
            $order->name = $user->name;
            $order->card_number = '';
            $order->card_exp_month = '';
            $order->card_exp_year = '';
            $order->plan_name = $plan->name ?? '';
            $order->plan_id = $plan->id ?? '';
            $order->price = $getAmount;
            $order->price_currency = $currency;
            $order->payment_type = __('Tap');
            $order->payment_status = 'success';
            /*
             * THE CHARGE ID, RECORDED. This was `$order->txn_id = time()` and then
             * `$order->txn_id = ''` three lines later -- so the Tap charge was discarded, a
             * verified activation left no audit link to the payment that bought it, and
             * `refusePlanActivationReplay()` above had nothing to key on. The identical defect is
             * recorded in `BenefitPaymentController`'s own comment ("`txn_id` was recorded as ''
             * so the replay left nothing to find afterwards"); this is the same repair, and it is
             * what makes the guard load-bearing rather than decorative.
             */
            $order->txn_id = (string) $tapChargeId;
            $order->receipt = '';
            $order->user_id = $user->id;
            $order->save();

            $coupons = PlanCoupon::whereRaw('BINARY `code` = ?', [$coupanCode])->where('is_active', '1')->first();
            if (!empty($coupons)) {
                $userCoupon         = new PlanUserCoupon();
                $userCoupon->user_id   = $user->id;
                $userCoupon->coupon_id = $coupons->id;
                $userCoupon->order  = $order->order_id;
                $userCoupon->save();
                $usedCoupun = $coupons->used_coupon();
                if ($coupons->limit <= $usedCoupun) {
                    $coupons->is_active = 0;
                    $coupons->save();
                }
            }

            $assignPlan = $user->assignPlan($plan->id);
            if ($assignPlan['is_success']) {
                return redirect()->route('plan.index')->with('success', __('Plan activated Successfully.'));
            } else {
                return redirect()->route('plan.index')->with('error', __($assignPlan['error']));
            }
        } catch (\Exception $e) {
            return redirect()->route('plan.index')->with('error', $e->getMessage());
        }
    }
}
