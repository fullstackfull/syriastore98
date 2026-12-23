<?php

namespace App\Http\Controllers;

use Exception;
use App\Models\Plan;
use App\Models\PlanCoupon;
use App\Models\PlanOrder;
use App\Models\PlanUserCoupon;
use Illuminate\Http\Request;
use App\Models\Senangpay;
use App\Http\Controllers\Concerns\GuardsPlanActivation;

class SenangPayController extends Controller
{
    use GuardsPlanActivation;

    public function planPayWithSenangpay(Request $request)
    {
        $this->assertPlanActivationEnabled('senangpay');

        $payment_setting = getSuperAdminAllSetting();

        $currency = isset($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'USD';
        $planID = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);

        $plan = Plan::find($planID);
        $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
        $user = \Auth::user();

        if ($plan) {
            try {
                $price = $plan->price;
                if (!empty($request->coupon)) {
                    $coupons = PlanCoupon::whereRaw('BINARY `code` = ?', [$request->coupon])->where('is_active', '1')->first();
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
                        return redirect()->back()->with('error', __('This coupon code is invalid or has expired.'));
                    }
                }

                try {
                    $transactionId = uniqid();

                    $senangPaySession = [
                        'order_id' => $orderID,
                        'plan_id' => $plan->id,
                        'price' => $price,
                        'coupon' => !empty($request->coupon) ? $request->coupon : '',
                    ];
                    $request->session()->put('senangPaySession', $senangPaySession);

                    $request = [
                        'full_name' => $user->name,
                        'email' => $user->email,
                        'contact_number' => $user->mobile_no
                    ];
                    $senangPay = new Senangpay();
                    $senangPay->setSendPaymentDetails($request, $user->name, $orderID, $price, $user->id);
                    return redirect($senangPay->processPayment());

                } catch (\Exception $e) {
                    /*
                     * RAISED FROM `debug`. Same defect and same reasoning as the two arms in
                     * `PaymentService`: `debug` is below the observability inventory's floor
                     * (`SecurityLogInventoryTest::LEVELS` is `['critical', 'warning']`), so a
                     * failed SenangPay PLAN purchase left no record anything reads while the
                     * merchant was redirected with the gateway's message.
                     *
                     * THIS ONE IS A PLAN PURCHASE, not a shopper's order -- the payer is the
                     * MERCHANT buying a subscription -- so the context names the plan rather than
                     * a store slug. `warning`, because nothing was captured and no plan was
                     * activated. The swallow and the redirect are unchanged.
                     */
                    \Log::warning('SenangPay plan checkout could not be started; the merchant was returned to the plan list.', [
                        'plan_id' => $plan->id ?? null,
                        'order_id' => $orderID ?? null,
                        'error' => $e->getMessage(),
                    ]);

                    return redirect()->route('plan.index')->with('error', $e->getMessage());
                }

            } catch (\Exception $e) {
                return redirect()->route('plan.index')->with('error', __($e->getMessage()));
            }
        } else {
            return redirect()->route('plan.index')->with('error', __('Plan is deleted.'));
        }
    }

    /**
     * A MILDER SUB-CLASS OF THE SAME DEFECT, AND THE ONE PROVIDER WHOSE VERIFICATION IS
     * IMPLEMENTABLE FROM IN-REPO EVIDENCE ALONE.
     *
     * WHAT WAS NOT WRONG. The plan AND the price come from server-side session state written by
     * planPayWithSenangpay (:52-58), so neither can be forged and the recorded amount was always
     * right. That session price is KEPT below rather than recomputed: it is the amount the
     * server actually charged at checkout time, which is strictly more accurate than a
     * recompute if the plan's price changes while a payment is in flight.
     *
     * WHAT WAS WRONG. The only gate was `$request->status_id == 1`, which the caller supplies.
     * A merchant could start a SenangPay checkout (populating the session), abandon the payment,
     * and then hit the callback with status_id=1 to get the plan at the correct price without
     * paying for it.
     *
     * WHAT IS NOW ALSO REQUIRED. App\Models\Senangpay::checkIfReturnHashCorrect() -- a
     * return-hash verifier that has been sitting in this repo (app/Models/Senangpay.php:120)
     * with ZERO call sites, confirmed by grepping app/ and packages/. It recomputes an md5 over
     * status_id, order_id, transaction_id and message keyed on the MERCHANT SECRET, so a caller
     * who does not hold that secret cannot forge a passing return. That is a real cryptographic
     * gate, and it is the reason this provider needs no guesswork.
     *
     * WHY THE PROVIDER IS STILL DISABLED BY DEFAULT ANYWAY. That verifier has never been
     * exercised by any code path here, so there is no evidence its formula matches SenangPay's:
     * generateReturnHash() (:115) appends a literal '&hash=[HASH]' to the signed string, which
     * is unusual enough that real payments should not depend on it until one sandbox payment has
     * confirmed it. Enabling it is an env flip, not a code change. The hash check itself IS
     * covered by a test (a correct hash passes, a wrong one is refused), so what ships is a
     * tested mechanism with an unconfirmed constant -- not an untested one.
     *
     * ANY ERROR WHILE VERIFYING IS A REFUSAL. If the merchant secret is not configured,
     * payment_setting() throws on an undefined settings key; failing closed there is correct,
     * because an unverifiable return must not activate a plan.
     *
     * THE `slug` BRANCH BELOW IS THE STOREFRONT ORDER PATH, AND THIS PARAGRAPH SAID IT WAS
     * "DELIBERATELY UNTOUCHED BY ALL OF THIS -- the guard, the hash check and the replay check all
     * sit inside the plan branch". HALF OF THAT IS NO LONGER TRUE, and it is the half that mattered:
     * `P04-PAY-03` applies the HASH CHECK to that branch as well, through the same extracted
     * computation ({@see returnHashVerified()}), because `status_id` is the caller's word and an
     * unauthenticated return on a storefront order means anyone who can POST can have an order
     * written for a payment nobody made. What remains inside the plan branch alone is the
     * PLAN-SPECIFIC machinery -- `assertPlanActivationEnabled()`, the `plan_orders` replay lookup
     * and the coupon recording -- none of which has a storefront equivalent: the storefront
     * replay control is `GuardsGatewayReturn::claimGatewayReturn()`, taken by the writer this
     * branch redirects to.
     */
    public function paymentCallback(Request $request)
    {
        $senangPaySession = $request->session()->get('senangPaySession');
        $request->session()->forget('senangPaySession');

        if ($request->status_id == 1) {
            if(isset($senangPaySession['plan_id']) && !empty($senangPaySession['plan_id'])){
                $this->assertPlanActivationEnabled('senangpay', $senangPaySession['plan_id']);

                $user = \Auth::user();

                /* `P04-PAY-03`: the same computation the storefront branch below now uses --
                   extracted, not copied. Two verifiers that could disagree would leave nobody able
                   to say which was right. */
                $hashVerified = $this->returnHashVerified($request, optional($user)->id, [
                    'plan_id' => $senangPaySession['plan_id'],
                    'user_id' => optional($user)->id,
                ]);

                if (! $hashVerified) {
                    \Log::warning('SenangPay plan return refused: return hash mismatch.', [
                        'plan_id' => $senangPaySession['plan_id'],
                        'user_id' => optional($user)->id,
                    ]);

                    abort(403, __('The payment confirmation could not be verified.'));
                }

                $payment_setting = getSuperAdminAllSetting();
                $currency = isset($payment_setting['CURRENCY_NAME']) ? $payment_setting['CURRENCY_NAME'] : 'USD';
                $plan = Plan::find($senangPaySession['plan_id']);

                if (empty($plan)) {
                    abort(404, __('Plan not found.'));
                }

                $paymentType = __('SenangPay');

                // REPLAY / RETRY IS A NO-OP, NOT A SECOND PURCHASE.
                //
                // Consuming the session (forget(), above) already stops the common browser
                // replay, but it does not stop two arrivals that both read the session before
                // either response is written back, and it is not a claim about the provider.
                // SenangPay's own transaction_id is the key.
                if ($this->existingPlanOrderForProviderTxn($paymentType, $request->transaction_id) !== null) {
                    return redirect()->route('plan.index')->with('success', __('Plan activated Successfully!'));
                }

                $order = new PlanOrder();
                $order->order_id = $senangPaySession['order_id'];
                $order->name = $user->name;
                $order->card_number = '';
                $order->card_exp_month = '';
                $order->card_exp_year = '';
                $order->plan_name = $plan->name;
                $order->plan_id = $plan->id;
                $order->price = !empty($senangPaySession['price']) ? $senangPaySession['price'] : 0;
                $order->price_currency = $currency;
                // The provider's transaction id, so the idempotency lookup above has something
                // to find. Upstream recorded time(), which identifies nothing.
                $order->txn_id = (string) $request->transaction_id;
                $order->payment_type = $paymentType;
                $order->payment_status = 'Succeeded';
                $order->receipt = '';
                $order->user_id = $user->id;
                $order->save();

                if ($senangPaySession['coupon']) {
                    // Portable and case-exact; see GuardsPlanActivation::findPlanCouponExact().
                    $coupons = $this->planCouponForRecording($senangPaySession['coupon']);
                    if (!empty($coupons)) {
                        $userCoupon = new PlanUserCoupon();
                        $userCoupon->user_id = $user->id;
                        $userCoupon->coupon_id = $coupons->id;
                        $userCoupon->order = $order->order_id;
                        $userCoupon->save();
                        $usedCoupun = $coupons->used_coupon();
                        if ($coupons->limit <= $usedCoupun) {
                            $coupons->is_active = 0;
                            $coupons->save();
                        }
                    }
                }

                $assignPlan = $user->assignPlan($plan->id);
                if ($assignPlan['is_success']) {
                    return redirect()->route('plan.index')->with('success', __('Plan activated Successfully!'));
                } else {
                    return redirect()->route('plan.index')->with('error', __($assignPlan['error']));
                }
            }elseif(isset($senangPaySession['slug']) && !empty($senangPaySession['slug'])){
                $slug=$senangPaySession['slug'];

                /*
                 * `P04-PAY-03` -- THE STOREFRONT RETURN IS NOW AUTHENTICATED. IT WAS NOT.
                 * =====================================================================
                 *
                 * Until this line the only gate on this branch was `$request->status_id == 1`,
                 * which the CALLER supplies. So anyone who could start a SenangPay checkout --
                 * populating `senangPaySession` -- could abandon the payment and then POST this
                 * callback with `status_id=1` and reach `store.payment.status`, which writes the
                 * order. An unauthenticated payment return on a storefront order means anyone who
                 * can POST can have an order written for a payment nobody made. The paragraph
                 * above this method said this branch was "deliberately untouched by all of this",
                 * and that sentence is now false in the half that matters: the guard applies here
                 * too.
                 *
                 * THE SAME SCHEME, NOT A NEW ONE. `returnHashVerified()` is the plan branch's own
                 * computation, extracted so the two cannot drift -- if a storefront verifier and a
                 * plan verifier ever disagreed, one of them would be wrong and nothing would say
                 * which.
                 *
                 * THE SETTINGS OWNER IS `null`, WHICH IS NOT AN OVERSIGHT: it is the argument the
                 * SIGNER used. `PaymentService::processSenagePay()` calls
                 * `setSendPaymentDetails($request, $name, $orderID, $price)` with NO `$user_id`,
                 * so the storefront rail signs with `payment_setting(null)`. Both arms of that
                 * method resolve the secret from `getSuperAdminAllSetting()['senang_pay_secret_key']`
                 * -- the `\Auth::check()` arm and the empty-id arm read the same key from the same
                 * function -- so the verifying secret is the signing secret whether or not the
                 * returning browser happens to hold a `web` session. Passing the STORE's owner
                 * instead would verify against a secret that never signed anything and refuse
                 * every real payment.
                 *
                 * `abort(403)` IS THE PLAN BRANCH'S SHAPE, COPIED ON PURPOSE. Not a 401: the
                 * shipped Flutter app force-logs-out on any 401, and the owner's standing decision
                 * makes a new one a user-visible regression. The message is the same key.
                 */
                if (! $this->returnHashVerified($request, null, ['slug' => $slug])) {
                    \Log::warning('SenangPay storefront return refused: return hash mismatch.', [
                        'slug' => $slug,
                        'ip' => $request->ip(),
                        'reason' => 'P04-PAY-03. `status_id` is the caller\'s word. The return hash '
                            . 'is keyed on the merchant secret, so a caller who does not hold it '
                            . 'cannot forge a passing return.',
                    ]);

                    abort(403, __('The payment confirmation could not be verified.'));
                }

                /*
                 * `P04-PAY-01`. SENANGPAY'S OWN `transaction_id`, CARRIED TO THE REQUEST THAT
                 * WRITES THE ORDER.
                 *
                 * The PLAN branch above stores exactly this field in `plan_orders.txn_id`, with
                 * its own comment -- "Upstream recorded time(), which identifies nothing" -- and
                 * the storefront branch, three lines as it stood, parsed nothing and kept
                 * nothing: the same field, already read from the same request, thrown away on the
                 * side of the house where the money is a shopper's. Carrying it is the storefront
                 * half of the fix that branch already has.
                 *
                 * REACHED ONLY INSIDE `status_id == 1` AND AFTER THE SESSION IS CONSUMED, so a
                 * failed transaction leaves nothing behind. This branch takes no money itself and
                 * writes no order; the next request does both, and
                 * `GuardsGatewayReturn::durableGatewayIdentities()` is where this value becomes a
                 * claim -- bounded there by the `F9` rule, not here.
                 *
                 * THE HASH IS VERIFIED ABOVE, at the `P04-PAY-03` guard a few lines up: this branch
                 * is reached only after `returnHashVerified()` has passed and `abort(403)`ed every
                 * mismatch, so the reference persisted here belongs to a return the merchant secret
                 * signed. (This sentence read "THE HASH IS NOT VERIFIED ON THIS BRANCH" until
                 * `P04-PAY-03` added that guard in the same file; the two commits left the comments
                 * disagreeing, and the `ProviderCaptureReference` docblock was corrected while this
                 * one was not -- the "comment that states the opposite of the code" hazard. Persisting
                 * the reference is still a SEPARATE step from accepting the payment: it only records
                 * SenangPay's own `transaction_id` for the request that writes the order.)
                 */
                \App\Support\Commerce\ProviderCaptureReference::rememberInCheckoutState(
                    $request->transaction_id,
                    'senangpay'
                );

                return redirect()->route('store.payment.status',$slug);
            }else{
                return redirect()->back()->with('error', __('Oops something went wrong.'));
            }
        } else {
            return redirect()->back()->with('error', __('Transaction has been failed.'));
        }
    }

    /**
     * `P04-PAY-03` -- SENANGPAY'S RETURN HASH, FOR BOTH BRANCHES, FROM ONE PLACE.
     *
     * ONE COMPUTATION, TWO CALLERS. The plan branch has verified since the guard landed; the
     * storefront branch did not verify at all. Extracting rather than writing a second verifier is
     * the whole point: two of them could disagree, and then one would be wrong with nothing to say
     * which. `App\Models\Senangpay::checkIfReturnHashCorrect()` recomputes an md5 over
     * `status_id`, `order_id`, `transaction_id` and `message` keyed on the MERCHANT SECRET, so a
     * caller who does not hold that secret cannot forge a passing return.
     *
     * `$settingOwnerId` IS WHOEVER SIGNED. The plan rail signs with the activating merchant's id;
     * the storefront rail signs with `payment_setting(null)` -- see the call site. Getting this
     * argument wrong does not weaken the check, it refuses every legitimate payment, which is why
     * each caller passes the id its own SIGNER used rather than the id that looks right.
     *
     * ANY ERROR IS A REFUSAL. `payment_setting()` throws on an undefined settings key when the
     * secret is not configured, and an unverifiable return must not complete a payment. Logged with
     * its reason, because a refusal nobody can see is indistinguishable from a return that never
     * arrived.
     *
     * THE FORMULA ITSELF IS STILL UNCONFIRMED AGAINST THE PROVIDER, and that caveat belongs here
     * rather than in one branch's comment: `generateReturnHash()` appends a literal `&hash=[HASH]`
     * to the signed string, which no code path in this repository has ever exercised against a real
     * SenangPay payment. The provider is disabled by default for exactly that reason. What ships is
     * a tested mechanism with an unconfirmed constant -- and it is now the same mechanism and the
     * same constant on both rails, which is strictly better than one rail enforcing it and the
     * other accepting the caller's word.
     *
     * @param  array<string, mixed>  $context  what to name in the log if verifying fails
     */
    private function returnHashVerified(Request $request, $settingOwnerId, array $context): bool
    {
        try {
            $senangPay = new Senangpay();
            $senangPay->payment_setting($settingOwnerId);

            return (bool) $senangPay->checkIfReturnHashCorrect($request);
        } catch (\Throwable $e) {
            \Log::warning('SenangPay return refused: the return hash could not be verified.', $context + [
                'reason' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
