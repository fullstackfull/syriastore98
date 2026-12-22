<?php

namespace App\Http\Controllers;
use App\Models\Plan;
use App\Models\PlanOrder;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\Concerns\GuardsPlanActivation;


class ToyyibpayController extends Controller
{
    use GuardsPlanActivation;
    public $secretKey, $callBackUrl, $returnUrl, $categoryCode, $is_enabled, $invoiceData;

    public function __construct()
    {

        $payment_setting = getSuperAdminAllSetting();

        $this->secretKey = isset($payment_setting['toyyibpay_secret_key']) ? $payment_setting['toyyibpay_secret_key'] : '';
        $this->categoryCode = isset($payment_setting['toyyibpay_category_code']) ? $payment_setting['toyyibpay_category_code'] : '';
        $this->is_enabled = isset($payment_setting['is_toyyibpay_enabled']) ? $payment_setting['is_toyyibpay_enabled'] : 'off';
    }

    public function toyyibpayPaymentPrepare(Request $request)
    {
        $this->assertPlanActivationEnabled('toyyibpay');

        try
        {
            $planID = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);
            $plan   = Plan::find($planID);

            if ($plan)
            {
                $get_amount = $plan->price;


                if (!empty($request->coupon)) {
                    $coupons = $this->planCouponForRecording($request->coupon); // portable; see the callback's note
                    if (!empty($coupons)) {
                        $usedCoupun     = $coupons->used_coupon();
                        $discount_value = ($plan->price / 100) * $coupons->discount;
                        $get_amount          = $plan->price - $discount_value;

                        if ($coupons->limit <= $usedCoupun) {
                            return redirect()->back()->with('error', __('This coupon code has expired.'));
                        }
                    } else {
                        return redirect()->back()->with('error', __('This coupon code is invalid or has expired.'));
                    }
                }
                $coupon = (empty($request->coupon)) ? "0" : $request->coupon;
                $this->callBackUrl = route('plan.toyyibpay.callback', [$plan->id, $get_amount, $coupon]);
                $this->returnUrl = route('plan.toyyibpay.callback', [$plan->id, $get_amount, $coupon]);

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
                curl_setopt($curl, CURLOPT_URL, 'https://toyyibpay.com/index.php/api/createBill');
                curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($curl, CURLOPT_POSTFIELDS, $some_data);
                $result = curl_exec($curl);
                $info = curl_getinfo($curl);
                curl_close($curl);
                $obj = json_decode($result);

                /*
                 * PLAN PURCHASE INTENT (mirrors XenditPaymentController, GAP-449). The billcode is
                 * Toyyibpay's own server-minted reference, known here and echoed back on the return,
                 * so it is what the return's replay guard and intent consume key on. Created AFTER
                 * the server-to-server createBill but BEFORE the buyer is sent to pay, and FAIL
                 * CLOSED: if the intent cannot be recorded, nothing is captured. `available()` is
                 * false in production (the table is dev/test-only), so this whole rail stays inert
                 * there -- which is correct while PLAN_ACTIVATION_TOYYIBPAY is off.
                 */
                $billCode = (is_array($obj) && isset($obj[0]->BillCode)) ? (string) $obj[0]->BillCode : null;

                $ssIntentReference = \App\Services\PlanPurchaseIntent::create([
                    'provider'        => 'Toyyibpay',
                    'reference'       => $billCode,
                    'user_id'         => \Auth::user()->id ?? null,
                    'plan_id'         => $plan->id,
                    'coupon_id'       => (isset($coupons) && $coupons) ? $coupons->id : null,
                    'coupon_code'     => empty($request->coupon) ? null : $request->coupon,
                    'expected_amount' => (string) $get_amount,
                    'currency'        => (getSuperAdminAllSetting()['CURRENCY_NAME'] ?? ''),
                ]);

                if ($ssIntentReference === null) {
                    \Log::warning('Toyyibpay plan purchase refused: the purchase intent could not be recorded.', [
                        'plan_id' => $plan->id ?? null, 'user_id' => \Auth::user()->id ?? null,
                    ]);
                    return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
                }

                return redirect('https://toyyibpay.com/' . $billCode);
            } else {
                return redirect()->route('plan.index')->with('error', __('Plan is deleted.'));
            }
        }
        catch (Exception $e) {
            return redirect()->back()->with('error', __($e->getMessage()));
        }
    }

    public function toyyibpayPlanGetPayment(Request $request, $planId, $getAmount, $couponCode)
    {
        // FAIL CLOSED FIRST. Identical to Sspay, from which this is copied: the gate below is
        // `$request->status_id == 1`, billReturnUrl and billCallbackUrl are the same single url
        // (:55-56), and the plan and price are route parameters. See config/payments.php.
        $this->assertPlanActivationEnabled('toyyibpay', $planId);

        /*
         * PORTABLE AND CASE-EXACT -- `GuardsPlanActivation::planCouponForRecording()`. The
         * `BINARY` form is MySQL-only (a hard syntax error on SQLite) and runs BEFORE this
         * method's `try`, so the coupon arm of a Toyyibpay plan return could not be driven at all;
         * it also dereferenced `->id` on a null coupon, making an unknown code a 500.
         */
        $coupons = $couponCode != 0 ? $this->planCouponForRecording($couponCode) : null;

        $plan = Plan::find($planId);
        $user = auth()->user();
        $admin_payment_setting = getSuperAdminAllSetting();
        $currency = $admin_payment_setting['CURRENCY_NAME'];

        /*
         * REPLAY + INTENT BINDING (mirrors XenditPaymentController::planGetXenditStatus, GAP-449).
         * The billcode is the provider's own reference, minted server-to-server at initiation and
         * echoed on this return, so it keys both the replay guard and the intent consume. This runs
         * OUTSIDE the `try` below so its refusal redirects are not swallowed by `catch`.
         *
         * NECESSARY-BUT-NOT-SUFFICIENT to enable the rail: it closes substitution (the plan is read
         * from the intent, not the route param), cross-user (the intent's purchaser check) and replay
         * (the atomic consume + the plan_orders txn_id guard). It does NOT close forgery of
         * `status_id`, still a URL parameter, so PLAN_ACTIVATION_TOYYIBPAY stays FALSE until the
         * getBillTransactions re-fetch (config/payments.php) is added -- out of scope here.
         *
         * THE RE-ENABLE SLICE MUST ALSO FIX THIS (independent review, 2026-12-07): consume and the
         * billcode `txn_id` stamp run below for EVERY status, so a fail/pending return consumes the
         * intent and records a PlanOrder keyed on the billcode. Because the replay-repair arm matches
         * on (payment_type, txn_id) regardless of `payment_status`, a later same-billcode return
         * could repair a FAILED order into an activation. NOT LIVE -- the rail is disabled, status_id
         * is forgeable anyway, and it is same-buyer/same-plan only (no substitution). When the
         * getBillTransactions re-fetch lands, move the consume + the billcode stamp into the
         * status==1 success arm (fail/pending stamping the minted order id instead), so only a
         * verified-success return can consume the intent or be repaired.
         */
        $toyyibpayReference = $request->input('billcode');
        $toyyibpayReference = is_scalar($toyyibpayReference) ? trim((string) $toyyibpayReference) : '';

        $planActivationReplay = $this->refusePlanActivationReplay('Toyyibpay', $toyyibpayReference, $plan, $user);
        if ($planActivationReplay !== null) {
            return $planActivationReplay;
        }

        [$ssIntentState, $ssIntent, $ssIntentReason] = \App\Services\PlanPurchaseIntent::consumeForPlanBinding(
            'Toyyibpay', (string) $toyyibpayReference, $user->id ?? null, $toyyibpayReference
        );
        if ($ssIntentState !== \App\Services\PlanPurchaseIntent::VERIFIED) {
            \App\Services\PlanPurchaseIntent::recordRefusal('Toyyibpay', (string) $toyyibpayReference,
                $ssIntentState . ': ' . $ssIntentReason, $toyyibpayReference, $user->id ?? null);
            \Log::warning('Toyyibpay plan activation refused: the payment does not match a recorded purchase intent.', [
                'state' => $ssIntentState, 'reason' => $ssIntentReason, 'user_id' => $user->id ?? null,
            ]);
            return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
        }

        // The plan the money was actually for -- never the route parameter.
        $plan = Plan::find($ssIntent->plan_id);
        if (empty($plan)) {
            \Log::warning('Toyyibpay plan activation refused: the intent names a plan that no longer exists.', [
                'intent_plan_id' => $ssIntent->plan_id ?? null, 'user_id' => $user->id ?? null,
            ]);
            return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
        }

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
            // txn_id is now the billcode reference the replay guard and intent consume keyed on
            // ($toyyibpayReference, resolved above). The consume VERIFIED, so it matched a recorded
            // intent and is therefore non-empty -- the empty-string strict-mode hazard the comment
            // above describes cannot arise on this path.
            if ($request->status_id == 3)
            {
                $statuses = 'Fail';
                $order                 = new PlanOrder();
                $order->order_id       = $orderID;
                $order->name           = $user->name;
                $order->card_number    = '';
                $order->card_exp_month = '';
                $order->card_exp_year  = '';
                $order->plan_name      = $plan->name;
                $order->plan_id        = $plan->id;
                $order->price          = $getAmount;
                $order->price_currency = $currency;
                $order->payment_type   = 'Toyyibpay';
                $order->payment_status = $statuses;
                $order->receipt        = '';
                $order->txn_id        = (string) $toyyibpayReference;
                $order->user_id        = $user->id;
                $order->save();
                return redirect()->route('plan.index')->with('success', __('Your Transaction is fail please try again.'));
            }
            else if ($request->status_id == 2)
            {
                $statuses = 'pandding';
                $order                 = new PlanOrder();
                $order->order_id       = $orderID;
                $order->name           = $user->name;
                $order->card_number    = '';
                $order->card_exp_month = '';
                $order->card_exp_year  = '';
                $order->plan_name      = $plan->name;
                $order->plan_id        = $plan->id;
                $order->price          = $getAmount;
                $order->price_currency = $currency;
                $order->payment_type   = 'Toyyibpay';
                $order->payment_status = $statuses;
                $order->receipt        = '';
                $order->txn_id        = (string) $toyyibpayReference;
                $order->user_id        = $user->id;
                $order->save();
                return redirect()->route('plan.index')->with('success', __('Your transaction on pending'));
            }
            else if ($request->status_id == 1)
            {
                $statuses = 'success';
                $order                 = new PlanOrder();
                $order->order_id       = $orderID;
                $order->name           = $user->name;
                $order->card_number    = '';
                $order->card_exp_month = '';
                $order->card_exp_year  = '';
                $order->plan_name      = $plan->name;
                $order->plan_id        = $plan->id;
                // Server-owned, not the route amount (defence in depth; mirrors Xendit).
                $order->price          = $this->serverOwnedPlanPrice($plan, $couponCode);
                $order->price_currency = $currency;
                $order->payment_type   = 'Toyyibpay';
                $order->payment_status = $statuses;
                $order->receipt        = '';
                $order->txn_id        = (string) $toyyibpayReference;
                $order->user_id        = $user->id;
                $order->save();
                $assignPlan = $user->assignPlan($plan->id);
                // Attach the order to the consumed intent so it leaves PlanPurchaseIntent::unreconciled().
                \App\Services\PlanPurchaseIntent::attachOrder('Toyyibpay', (string) $toyyibpayReference, $order->id);
                /*
                 * `F-2` [2026-12-06, from an independent review] -- A PLAN COUPON IS NOT A
                 * STOREFRONT COUPON. `Coupon::find($request->coupon_id)` + `new UserCoupon()`
                 * recorded an operator plan-coupon redemption against whatever shopper-facing
                 * coupon shared that id, spending an unrelated store's allowance, and then died on
                 * `Coupon::used_coupon()` after the insert had committed. Identical block to
                 * `SspayController`'s and `PaymentWallPaymentController`'s; the account is at
                 * {@see \App\Http\Controllers\Concerns\GuardsPlanActivation::recordPlanCouponRedemption()}.
                 * `$coupons` is the `PlanCoupon` resolved above from the route's CODE, so the
                 * round-trip through request input is gone with it.
                 */
                $this->recordPlanCouponRedemption($coupons, $user, $orderID);
                if ($assignPlan['is_success']) {
                    return redirect()->route('plan.index')->with('success', __('Plan activated Successfully.'));
                } else {
                    return redirect()->route('plan.index')->with('error', __($assignPlan['error']));
                }
            }
            else
            {
                return redirect()->route('plan.index')->with('error', __('Plan is deleted.'));
            }
        } catch (Exception $e) {
            return redirect()->route('plan.index')->with('error', __($e->getMessage()));
        }
    }

}
