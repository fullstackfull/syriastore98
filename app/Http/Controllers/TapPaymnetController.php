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

        /*
         * A MALFORMED CIPHERTEXT IS A REFUSAL, NOT A 500 — `GAP-1187`, found by independent review.
         *
         * `Crypt::decrypt()` sat OUTSIDE the `try` below, so a `plan_id` that is not a valid payload
         * raised `DecryptException` and reached the merchant as a 500 on a payment door. The value
         * is not a control in the first place — `APP_KEY` is in git history, so per CLAUDE.md an
         * encrypted id in a URL is forgeable by design and this only selects which plan the buyer
         * is CHARGED for, which `J23`'s intent then binds. So nothing is being tightened here; a
         * door that answers a bad parameter with an error page instead of a stack trace is.
         *
         * NOT `unserialize()`, AND THAT IS WHY THE CATCH IS SAFE TO ADD RATHER THAN THE DECRYPT
         * BEING REMOVED: the container's encrypter is `ObjectFreeEncrypter` (P1-SEC-77), which hands
         * PHP nothing but plain data and refuses the rest like a tampered payload. The refusal is
         * the pre-existing *"Something went wrong."* this method already answers for a plan it
         * cannot find — the same answer for the same class of unusable input, and it names nothing.
         */
        try {
            $planID = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);
        } catch (\Throwable $theCiphertextWasUnusable) {
            return redirect()->back()->with('error', __('Something went wrong.'));
        }

        $plan = Plan::find($planID);
        $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
        $user = Auth::user();

        if ($plan) {
            try {
                $price = $plan->price;
                if (!empty($request->coupon))
                {
                    /*
                     * PORTABLE AND CASE-EXACT — `GuardsPlanActivation::findPlanCouponExact()`.
                     *
                     * This was `PlanCoupon::whereRaw('BINARY `code` = ?', ...)`, which is MySQL-only:
                     * on sqlite it is a hard syntax error (`near "`code`": syntax error`). The trait's
                     * docblock already records this for five other handlers and this method is a
                     * sixth. Behaviour on MySQL is unchanged — a portable equality plus the trait's
                     * strict PHP comparison restores exactly what `BINARY` gave — and `is_active` is
                     * still required, matching this branch's own `where('is_active', '1')`.
                     *
                     * WHY IT IS FIXED IN THE SAME CHANGE AS `J23` RATHER THAN LEFT ALONE: the throw
                     * lands in this method's own `catch`, so the coupon arm of a Tap checkout could
                     * not be driven at all. `test_the_amount_sent_to_tap_is_the_amount_recorded_on_the_intent`
                     * exercises a 50%% coupon precisely because the intent must record the DISCOUNTED
                     * figure that was sent, and that case measured nothing until this changed.
                     */
                    $coupons = $this->planCouponForRecording($request->coupon);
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

                /*
                 * ═════════════════════════════════════════════════════════════════════════════
                 * AND THE FIGURE IS QUANTISED ONCE, BEFORE IT IS EITHER SENT OR RECORDED.
                 * `GAP-1181`, found by independent review of the `J23` change.
                 * ═════════════════════════════════════════════════════════════════════════════
                 *
                 * The discount above is computed inline and was previously subtracted with no
                 * rounding, while the RETURN records `plan_orders.price` through
                 * `serverOwnedPlanPrice()`, which rounds to two decimals. Two expressions for one
                 * figure, and they disagree the moment a percentage discount overflows the second
                 * decimal: a `29.99` plan with a 10% coupon asked tap for `26.991` and recorded
                 * `26.9910`, tap captures `26.99`, and the exact comparator on the return answered
                 * `AMOUNT_UNDERPAID` — **a real capture refused TERMINALLY**, with no retry (the
                 * retry path requires `status = pending`) and no reconciliation (`NOT_ELIGIBLE`).
                 *
                 * `quantisePlanPayable()` is now the single expression and
                 * `serverOwnedPlanPrice()` calls it too, so the amount asked for, the amount
                 * recorded on the intent and the amount recorded on the order are one figure by
                 * construction rather than by coincidence. No tolerance was added — the owner
                 * refused one — and no currency→exponent table was built, which `J5` reserves. The
                 * residual is unchanged and still two decimals on a three-decimal currency; see
                 * `quantisePlanPayable()`'s docblock.
                 *
                 * `test_a_coupon_whose_discount_does_not_land_on_two_decimals_still_completes`
                 * drives the whole round trip, because the sibling case that compares *sent*
                 * against *recorded* reads the same variable twice and cannot fail in this
                 * direction.
                 */
                $price = $this->quantisePlanPayable((float) $price);

                /*
                 * ═════════════════════════════════════════════════════════════════════════════
                 * OWNER DECISION `J23` — WHAT IS BEING BOUGHT IS RECORDED BEFORE THE BUYER PAYS.
                 * ═════════════════════════════════════════════════════════════════════════════
                 *
                 * > *"Bind provider-confirmed payments to the intended plan, merchant, currency
                 * > and server-owned payable amount."*
                 *
                 * The charge is created WITHOUT redirecting (`$redirect = false`), so tap's own
                 * charge id is in hand here. That id is the intent's reference, and the redirect
                 * is issued below from the charge's own `transaction->url` — the same URL
                 * `charge($data, true)` would have redirected to, built from the same response.
                 *
                 * WHY THE CHARGE ID AND NOT A SERVER-MINTED REFERENCE. `CashfreeController`'s own
                 * comment settles this: *"the reference has to be the value [the provider] knows,
                 * and inventing a second identifier would leave the two to drift."* Tap mints the
                 * charge before the buyer leaves and the return then asks tap about that same id,
                 * so it is provider-attested by construction and needs no new round trip and no
                 * new contract. `reference` is UNIQUE on the intent table, so a collision is
                 * refused by the engine rather than overwriting another purchase.
                 *
                 * `$price` IS SENT AND `$price` IS RECORDED — one figure, computed above from
                 * `$plan->price` and a server-resolved coupon, never from the request.
                 * `TapPlanChargeBindingTest::test_the_amount_sent_to_tap_is_the_amount_recorded_on_the_intent`
                 * asserts the identity rather than trusting this sentence: if the two ever
                 * diverged, the return would refuse every genuine payment, which is worse than
                 * the substitution it exists to stop and would be invisible from either side.
                 */
                $tapCharge = $this->createTapCharge([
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
                ], (string) $tap_secret_key);

                /*
                 * A CHARGE THIS SERVER CANNOT IDENTIFY CANNOT BE BOUND, so the purchase does not
                 * start. `App\Package\Payment::charge()` already throws for an error body and
                 * for a transport failure, and requires `transaction->url` before answering — so
                 * this is the shape-of-the-answer guard rather than a second error path.
                 */
                if (! is_object($tapCharge) || ! isset($tapCharge->id) || ! is_scalar($tapCharge->id)
                    || (string) $tapCharge->id === ''
                    || ! isset($tapCharge->transaction->url) || ! is_string($tapCharge->transaction->url)) {
                    \Illuminate\Support\Facades\Log::warning('Tap plan purchase refused: the purchase intent could not be recorded.', [
                        'reason' => 'the provider returned no usable charge id or redirect url',
                        'plan_id' => $plan->id ?? null,
                        'user_id' => $user->id ?? null,
                    ]);

                    return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
                }

                $ssTapIntent = \App\Services\PlanPurchaseIntent::create([
                    'provider' => 'Tap',
                    'reference' => (string) $tapCharge->id,
                    'user_id' => $user->id ?? null,
                    'plan_id' => $plan->id,
                    'coupon_id' => isset($coupon_id) ? $coupon_id : null,
                    /*
                     * THE COUPON CODE IS RECORDED ONLY WHEN IT WAS APPLIED, and the difference is a
                     * recorded-price defect this binding would otherwise carry forward.
                     *
                     * `$coupon_id` is set only on the branch that actually took the discount. A
                     * coupon that has reached its usage limit sets `$res_data['error']` — a variable
                     * **nothing reads** — and then falls through WITHOUT discounting, so the buyer
                     * is charged the full price. Recording the code anyway meant the return
                     * recomputed `serverOwnedPlanPrice()` WITH that coupon (the pricing lookup does
                     * not require `is_active`, deliberately), so `plan_orders.price` was the
                     * DISCOUNTED figure for a FULL-price charge.
                     *
                     * That divergence is not new — before `J23` the return read the same code out of
                     * `$request->coupon_code`, which the initiator put in the return URL from the
                     * same variable — so this is the pre-existing shape, fixed here rather than
                     * propagated into the intent. **The charge is unaffected either way**: the
                     * amount sent to tap is `$price`, computed above, and the comparison on the
                     * return uses the intent's `expected_amount`, which is that same figure. Only
                     * the RECORDED price changes, and it changes to the amount actually charged.
                     *
                     * The sibling rails still carry the old shape; that is reported, not swept in.
                     */
                    'coupon_code' => isset($coupon_id) ? $request->coupon : null,
                    'expected_amount' => (string) $price,
                    'currency' => $currency,
                ]);

                if ($ssTapIntent === null) {
                    /*
                     * FAIL CLOSED, AND AT INITIATION RATHER THAN ON THE RETURN — `D-33`'s lesson.
                     *
                     * The intent migration's own docblock sets the rule: *"every reader must
                     * consult `PlanPurchaseIntent::available()` first and **refuse** when it is
                     * false -- never treat a missing table as 'no intent'."* Without the intent
                     * the return cannot tell which plan the money was for, which is the whole
                     * defect.
                     *
                     * Refusing HERE means the buyer never reaches tap's payment page, so **no
                     * money moves**. `RefusesDeferredGateway` records why that matters: a refusal
                     * on the return lands after the provider may already have captured, and
                     * *"the platform had taken their money and given them nothing."* The charge
                     * object exists at tap and is simply never completed.
                     *
                     * THE COST IS STATED RATHER THAN HIDDEN: the intent table is development and
                     * test only today, so on an installation without it a Tap plan purchase
                     * refuses instead of completing. That is the direction `J23` chooses — an
                     * entitlement granted on evidence nobody checked cannot be undone by a refund,
                     * because the platform cannot tell which grants were real.
                     */
                    \Illuminate\Support\Facades\Log::warning('Tap plan purchase refused: the purchase intent could not be recorded.', [
                        'reason' => 'the purchase-intent record is unavailable or refused the row',
                        'plan_id' => $plan->id ?? null,
                        'user_id' => $user->id ?? null,
                    ]);

                    return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
                }

                return redirect($tapCharge->transaction->url);

            } catch (\Exception $e) {
                return redirect()->route('plan.index')->with('error', __($e->getMessage()));
            }
        }
        else{
            return redirect()->back()->with('error',__('Something went wrong.'));
        }
    }


    /**
     * THE AMOUNT TAP SAYS IT CAPTURED, as a plain decimal string, or null when it said nothing.
     *
     * NULL IS "NOT REPORTED", AND IT IS A DIFFERENT ANSWER FROM "ZERO" — the caller branches on it
     * and must not be able to confuse the two. Tap's charge-object field names cannot be confirmed
     * from this environment without a credential (`J23`'s own row says so), so `amount`'s ABSENCE
     * is treated as "the secondary control cannot run" rather than as a refusal; see the caller.
     *
     * A BOOLEAN IS NOT AN AMOUNT. `is_scalar()` admits `true`, and `(string) true` is `'1'` — a
     * figure tap never sent, which could compare EQUAL to a one-unit plan. Booleans are excluded
     * explicitly.
     *
     * NO PARSING, NO `number_format`, NO CAST TO FLOAT. The string is handed to
     * `PlanPurchaseIntent`'s exact scaled-integer comparator, which refuses anything that is not a
     * plain decimal — a thousands separator, a currency sign, scientific notation — rather than
     * coercing it. A float that PHP stringifies as `1.0E+25` therefore reads as UNREADABLE and
     * refuses, which is the fail-closed direction.
     *
     * @param  mixed  $charge
     */
    protected function tapReportedAmount($charge): ?string
    {
        if (! is_object($charge) || ! isset($charge->amount)) {
            return null;
        }

        if (! is_scalar($charge->amount) || is_bool($charge->amount)) {
            return null;
        }

        $amount = trim((string) $charge->amount);

        return $amount === '' ? null : $amount;
    }

    /**
     * THE CURRENCY TAP SAYS IT CHARGED IN, or `''` when it said nothing.
     *
     * `''` AND NOT NULL, DELIBERATELY, because `PlanPurchaseIntent::compare()` already decides what
     * an empty reported currency means and its reasoning is this repository's own:
     *
     *   > *"Both non-empty and different is a real mismatch; an empty one means the platform has not
     *   > configured a currency, and refusing every purchase over a missing setting would be the
     *   > wrong failure direction."*
     *
     * So an absent currency is tolerated there, and a PRESENT one that differs is refused
     * recoverably. Returning null and branching here would be a second copy of that decision.
     *
     * @param  mixed  $charge
     */
    protected function tapReportedCurrency($charge): string
    {
        if (! is_object($charge) || ! isset($charge->currency) || ! is_string($charge->currency)) {
            return '';
        }

        return trim($charge->currency);
    }

    /**
     * CREATE THE TAP CHARGE. One overridable method, and NOT a swappable transport.
     *
     * THE ONLY REASON THIS IS A METHOD: `App\Package\Payment::charge()` is a raw `curl_init()`
     * constructed with `new` inside the handler, so `Http::fake()` cannot see it and there is
     * nothing to intercept — the same seam gap `GatewayCallbackDestinationTest` records for the
     * vendored `new Client()`. Without a seam the whole of `J23`'s initiator half is unreachable
     * from any test, and `PlanActivationReplayGuardTest` records what that costs: twelve of its own
     * cases once passed against unguarded code because they were measuring the network failure.
     *
     * IT IS NOT A SWAPPABLE TRANSPORT, and that is the rule `GAP-138`'s
     * `SendsBenefitCharge::sendBenefitCharge()` and `PaymentController::benefitChargeStatus()` both
     * set: **no property, no setter and NO production container binding**, so the only way to
     * replace it is to subclass — which is what a test double does and what nothing in production
     * does. A mutable transport on a payment path would be a worse thing than the defect being
     * fixed.
     *
     * `$redirect = false`, so the CHARGE OBJECT comes back rather than a redirect. The caller needs
     * tap's charge id to bind the purchase to it, and `charge()` discards the whole body when it
     * redirects. The redirect the caller then issues is to the charge's own `transaction->url`,
     * which is the identical URL `charge($data, true)` would have sent the buyer to — read from the
     * same field of the same response.
     *
     * @param  array<string, mixed>  $payload
     * @return mixed the decoded charge object, or whatever the package answers
     */
    protected function createTapCharge(array $payload, string $secretKey)
    {
        return (new Payment(['tap_secret_key' => $secretKey]))->charge($payload, false);
    }

    /**
     * ASK TAP WHETHER A CHARGE WAS CAPTURED. The same seam, for the return.
     *
     * `App\Package\Payment::getCharge()` is the raw `curl_init()` at the other end of the rail,
     * and the precedent is literally the same method on the storefront twin
     * (`PaymentController::benefitChargeStatus()`), whose docblock carries the full reasoning. Every
     * refusal below this point — the capture state, the intent binding, the amount — was unreachable
     * from a test until this existed.
     *
     * @return mixed the decoded charge, `false` as `getCharge()` answers for a null id, or a throw
     */
    protected function tapChargeStatus(string $chargeId, string $secretKey)
    {
        return (new Payment(['tap_secret_key' => $secretKey]))->getCharge($chargeId);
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
     *   1. ~~**THE CHARGE IS BOUND TO NEITHER THE PLAN NOR THE AMOUNT.** `$plan` is
     *      `Plan::find($request->plan)` — caller-named — and nothing compares the charge's amount
     *      or currency with `serverOwnedPlanPrice()`. So a merchant who really pays for the
     *      CHEAPEST plan can present that `CAPTURED` charge and name the DEAREST one.~~
     *      **CLOSED 2026-12-02 BY OWNER DECISION `J23`.** The charge is now bound to a
     *      `PlanPurchaseIntent` recorded at initiation and keyed on tap's own charge id: the plan,
     *      the purchaser, the currency and the server-owned payable all come from that row, and
     *      `$request->plan` reaches nothing. **AND THE REASON THIS BULLET GAVE FOR DEFERRING IS NOT
     *      WHAT THE OWNER DECIDED.** It proposed an owner-facing decision about a per-currency
     *      tolerance; the owner took the binding and **refused the tolerance** — *"do not invent an
     *      arbitrary tolerance"* — so there is no epsilon. The comparison is
     *      `PlanPurchaseIntent`'s exact scaled-integer one at scale 4, which represents BHD's three
     *      decimals exactly, and where the provider's minor-unit exponent would be needed the
     *      refusal names `J5` instead of guessing it. Driven by
     *      `TapPlanChargeBindingTest`, which needed two seams to reach this code at all.
     *   2. ~~**THE CHARGE IS NOT CLAIMED, so it is re-presentable.** That is `GAP-440`'s replay
     *      half for this rail, which waits on owner question `B1`.~~ **CLOSED 2026-12-01, AND THE
     *      REASON THIS BULLET GAVE FOR LEAVING IT OPEN WAS FALSE.** Two independent reviews of
     *      this fix refuted it separately, both by reading `GuardsPlanActivation`:
     *      `refusePlanActivationReplay()`'s refusal arms never call `assignPlan()` at all, and its
     *      same-buyer arm calls it only `if (! $alreadyHoldsIt)`. **THE CLAUSE THAT FOLLOWED THAT
     *      ONE WAS FALSE, AND IT WAS FALSE ABOUT A LIVE DEFECT -- `GAP-1180`, 2026-12-02.** It read
     *      *"so no arm of that guard can reset or extend an expiry"*, and `$alreadyHoldsIt` does
     *      not support it: a lapsed merchant is downgraded to the free plan on their next login
     *      (`SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade()` -> `assignPlan(1)`), so
     *      `plan_id` stops matching, the arm re-ran `assignPlan()`, and `plan_expire_date` was
     *      recomputed from `Carbon::now()` -- **a fresh month on a month-old charge id, repeatable
     *      for ever on one payment, across Tap, Cashfree, Mollie and Paytm.** Measured on three
     *      rails: NULL -> a date one month after the replay. The arm now derives what the payment
     *      bought from the recorded order's own `created_at` (`App\Support\Saas\PaidPeriod`),
     *      re-runs nothing once that period has ended, and caps a repair inside it at the period
     *      that was paid for. `B1` asks whether a NEW genuine purchase should accumulate
     *      remaining entitlement rather than reset it; the guard permits no new purchase at all,
     *      so `B1` was never implicated -- that part stands, and `J28` is the owner's answer to it.
     *      A valid renewal carries a NEW provider reference and never reaches this arm. The real blocker was narrower, was in THIS file, and was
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
             *
             * ═══════════════════════════════════════════════════════════════════════════════════
             * "ONE CHARGE, ONE ACTIVATION" IS TRUE OF A REPLAY AND FALSE OF A RACE, AND THE
             * SENTENCE IS CORRECTED RATHER THAN DELETED BECAUSE IT IS LOAD-BEARING -- `GAP-326`,
             * measured 2026-12-14 on MariaDB 10.11.14.
             * ═══════════════════════════════════════════════════════════════════════════════════
             *
             * This call is a plain `SELECT`. It answers whatever is COMMITTED when it runs, so when
             * the same return arrives N times at once -- two tabs, a double-click, a retrying proxy
             * -- every arrival that reads before the first writer commits finds no prior row and
             * proceeds. Driven at 8 simultaneous arrivals of one captured charge by
             * `tests/Support/Security/bin/verify-tap-plan-activation-claim-on-mysql.php`: this
             * guard ALONE has written MORE THAN ONE `plan_orders` row on every run of one commit
             * so far, anywhere between 3 and all 8 of a logical 1. The exact figure is scheduling,
             * so the harness asserts the inequality and NO count here is the expected one --
             * re-measure rather than quote one.
             *
             * **THE CONTROL THAT HOLDS THE RACE IS THE INTENT CONSUMPTION FURTHER DOWN**, not this
             * one: `PlanPurchaseIntent::verifyAndConsume()` / `consumeForPlanBinding()` is a single
             * conditional `UPDATE ... WHERE status = 'pending'`, which is atomic on the row it
             * matches, so exactly one of N can move the intent off `pending`. Measured alone, with
             * no lookup in front of it: **1** row, seven refusals. The shipped sequence -- both
             * branches -- writes exactly one, with the losers split between the two controls
             * according to timing.
             *
             * SO THE TWO ARE NOT REDUNDANT AND NEITHER IS REMOVABLE. This one is what answers a
             * SEQUENTIAL replay cheaply, above the outbound call, and it still refuses the same
             * reference after the intent row has been tidied away; the intent is what answers a
             * CONCURRENT one. A reader who notices that `plan_purchase_intents` is a
             * development-and-test-only table (D-31, D-15 condition 9) could reasonably read the
             * intent as scaffolding beside a "real" replay guard. It is the opposite.
             *
             * **AND A ROW LOCK IS NOT AN ALTERNATIVE TO EITHER.** The same harness keeps the broken
             * shape CLAUDE.md §1 records as a permanent control: a plain read, THEN
             * `lockForUpdate()` on the plan row, then this plain lookup wrote **8 of 1** -- every
             * arrival admitted, the same count the UNGUARDED arm writes, so the lock bought exactly
             * nothing -- because the pre-lock read pins the transaction's REPEATABLE READ view and
             * every waiter wakes holding a pre-queue snapshot. (CLAUDE.md §1 records the coupon
             * rail measuring this shape as *worse* than no guard, 8 against 5; that is not
             * reproduced here and is not claimed -- the unguarded arm on this rail writes
             * unconditionally, so it has no "lose by luck" case to be worse than.) Locking FIRST happens
             * to write one, and that is an ordering accident, not a control: one earlier plain read
             * anywhere in the transaction re-breaks it, and no reviewer reading a handler can see
             * which of the two a call site is.
             *
             * NONE OF THIS IS VISIBLE TO THE SUITE. `phpunit.xml` runs SQLite `:memory:`, a single
             * writer on which `lockForUpdate()` compiles to nothing -- both re-measured off one
             * builder in that script's section [2] -- so no Feature test in this repository can
             * fail for any concurrency defect on this rail. That is why the evidence is a standalone
             * harness on the roster and not a test.
             */
            if (is_string($tapChargeId) && $tapChargeId !== '') {
                $tapReplay = $this->refusePlanActivationReplay('Tap', $tapChargeId, $plan, $user);

                if ($tapReplay !== null) {
                    return $tapReplay;
                }
            }

            $tapPayStatus = null;

            if (is_string($tapChargeId) && $tapChargeId !== '' && $tapSecretKey) {
                $tapPayStatus = $this->tapChargeStatus($tapChargeId, (string) $tapSecretKey);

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

            /*
             * ═══════════════════════════════════════════════════════════════════════════════════
             * OWNER DECISION `J23` — THE CHARGE IS NOW BOUND TO A RECORDED PURCHASE.
             * ═══════════════════════════════════════════════════════════════════════════════════
             *
             * > *"Bind provider-confirmed payments to the intended plan, merchant, currency and
             * > server-owned payable amount. Underpayments must never activate a higher
             * > entitlement. Unexpected overpayments must be recorded and reconciled rather than
             * > silently activating an unmatched entitlement. Use provider-correct currency
             * > precision. Do not invent an arbitrary tolerance."*
             *
             * WHAT STOOD HERE, in this file's own words, is the defect this closes:
             *
             *   > *"THE CHARGE IS BOUND TO NEITHER THE PLAN NOR THE AMOUNT. `$plan` is
             *   > `Plan::find($request->plan)` -- caller-named -- and nothing compares the
             *   > charge's amount or currency with `serverOwnedPlanPrice()`. So a merchant who
             *   > really pays for the CHEAPEST plan can present that `CAPTURED` charge and name
             *   > the DEAREST one."*
             *
             * AND THE REASON THAT COMMENT GAVE FOR DEFERRING IS NOT WHAT THE OWNER DECIDED.
             * It proposed *"an owner-facing money decision"* about a per-currency tolerance; the
             * owner took the binding and **refused the tolerance** — *"do not invent an arbitrary
             * tolerance."* There is no epsilon below. The comparison is
             * `PlanPurchaseIntent`'s exact scaled-integer one at scale 4, which represents three
             * decimals EXACTLY, so a BHD amount is compared correctly rather than approximately
             * and no fudge factor exists to be tuned.
             *
             * ORDER OF OPERATIONS, and each position is load-bearing:
             *
             *   1. the replay guard (far above, before the outbound call) — unchanged;
             *   2. the capture state — `J4`'s shared predicate, already decided above;
             *   3. THE INTENT, here, AFTER the capture. `claimBenefitCharge()`'s rule: *"a charge
             *      that is not CAPTURED must not burn its own id, or a shopper who completes the
             *      payment on a second attempt would be refused for a charge that never paid for
             *      anything."* `TapPlanChargeBindingTest::test_an_uncaptured_charge_leaves_the_intent_untouched`
             *      is the case that fails if 2 and 3 are swapped.
             *
             * THE INTENT GOES AFTER THE REPLAY GUARD AND NOT BEFORE IT, which `CashfreeController`
             * learned by breaking eight tests: *"putting the intent check first replaced that
             * refusal with 'no intent exists' for every spent reference -- a different answer to
             * the same question, and a worse one, because the guard's same-buyer branch is what
             * gives a buyer who paid the success they earned."*
             */
            $ssTapReportedAmount = $this->tapReportedAmount($tapPayStatus);
            $ssTapReportedCurrency = $this->tapReportedCurrency($tapPayStatus);

            if ($ssTapReportedAmount !== null) {
                [$ssTapState, $ssTapIntent, $ssTapReason] = \App\Services\PlanPurchaseIntent::verifyAndConsume(
                    'Tap',
                    (string) $tapChargeId,
                    $user->id ?? null,
                    $ssTapReportedAmount,
                    $ssTapReportedCurrency,
                    (string) $tapChargeId
                );
            } else {
                /*
                 * AN ABSENT AMOUNT IS NOT A REFUSAL, AND THAT IS THIS REPOSITORY'S PRIOR DECISION
                 * RATHER THAN A SOFTENING OF `J23`.
                 *
                 * `PaymentVerificationService::verifyKhaltiCapture()` settled the identical
                 * question against the identical evidence (a provider whose response shape this
                 * repository holds no contract, fixture or recorded response for):
                 *
                 *   > *"when `amount` IS present it must equal the expected paisa exactly and a
                 *   > mismatch is REJECTED; when it is ABSENT the 200 is accepted on the strength
                 *   > of the primary control. **Failing closed on an absent field would instead
                 *   > make every Khalti order Pending the moment the response shape differed from
                 *   > a guess -- a commercial regression justified by nothing measured.**"*
                 *
                 * THE PRIMARY CONTROL HERE IS THE INTENT ITSELF. The plan, the purchaser and the
                 * payable all come from it, and the amount tap was ASKED for was server-owned at
                 * initiation — so the substitution `J23` is about is closed with or without tap
                 * echoing an amount back. The amount comparison is the SECONDARY, opportunistic
                 * control, exactly as it is on the Khalti rail.
                 *
                 * `consumeForPlanBinding()` is the method for that: it enforces the intent's
                 * existence, its purchaser and one-consumption-per-reference, and does not compare
                 * the captured amount. It is what `CashfreeController` uses for the same reason.
                 *
                 * LOGGED AT `info`, NOT `warning`, because this is a SUCCESS path.
                 * `GuardsPlanActivation::refusePlanActivationReplay()` states the rule for its own
                 * ordinary case: *"logging it at warning would put the success path into whatever
                 * anybody alerts on."* If this line appears on every Tap purchase, that is itself
                 * the signal that tap's amount field needs establishing.
                 */
                [$ssTapState, $ssTapIntent, $ssTapReason] = \App\Services\PlanPurchaseIntent::consumeForPlanBinding(
                    'Tap',
                    (string) $tapChargeId,
                    $user->id ?? null,
                    (string) $tapChargeId
                );

                \Illuminate\Support\Facades\Log::info('Tap plan activation: the captured amount was not reported, so only the intent binding applied.', [
                    'user_id' => $user->id ?? null,
                    'intent_plan_id' => $ssTapIntent->plan_id ?? null,
                ]);
            }

            if ($ssTapState !== \App\Services\PlanPurchaseIntent::VERIFIED) {
                /*
                 * WHICH KIND OF MISMATCH DECIDES WHETHER THE RECORD IS CLOSED — the owner's two
                 * sentences, which a single refusal could not carry.
                 *
                 *   UNDERPAID  -> terminal. *"Underpayments must never activate a higher
                 *                 entitlement."* Its cause cannot change, which is exactly when
                 *                 `PlanPurchaseIntent::REFUSED_RECOVERABLE`'s docblock says a
                 *                 terminal refusal is right (*"a cheaper amount, a stranger's
                 *                 reference"*).
                 *   OVERPAID   -> recoverable. *"Unexpected overpayments must be recorded and
                 *                 reconciled rather than silently activating an unmatched
                 *                 entitlement."* Closing the row would destroy a captured payment
                 *                 instead of parking it for a human.
                 *   SCALE      -> recoverable, and the reason names `J5`. The exponent a
                 *                 minor-unit report would be using is a fact this repository must
                 *                 not guess.
                 *
                 * `REFUSED_RECOVERABLE` from the intent itself (a currency mismatch, which that
                 * class already classifies as a platform misconfiguration rather than a
                 * substitution) is honoured as recoverable too.
                 *
                 * The verdict is only ever used to CLASSIFY a refusal `verifyAndConsume()` has
                 * already produced — it never admits anything. `CapturedAmountVerdictTest` asserts
                 * over its whole table that the verdict and `compare()` cannot disagree about
                 * equality, so there is one comparator and not two.
                 */
                /*
                 * ONE EVALUATION OF THE COMPARISON, NOT TWO. The verdict and the sentence that
                 * explains it come out of the SAME call. The first form of this block called
                 * `amountVerdict()` again further down just to recover the reason — a second
                 * evaluation of a money comparison whose answer was already in hand, which is the
                 * duplicated-comparator hazard this project records: if the two ever disagreed, the
                 * RECORDED reason would describe a different verdict from the LOGGED one.
                 */
                $ssTapVerdict = \App\Services\PlanPurchaseIntent::AMOUNT_UNREADABLE;
                $ssTapVerdictReason = '';

                /*
                 * AND THE VERDICT IS DERIVED ONLY FROM AN INTENT THIS CALLER OWNS — `GAP-1188`,
                 * found by independent review.
                 *
                 * `verifyAndConsume()` hands back the row it matched on the REFERENCE, which is
                 * deliberately not scoped to the caller (scoping the lookup would let a second
                 * account present a spent reference, find nothing, and have its own plan activated
                 * on a stranger's payment — `GuardsPlanActivation` states that reasoning). So when a
                 * stranger presents a foreign charge id, `$ssTapIntent` is somebody else's purchase
                 * and this block was computing a verdict from THEIR `expected_amount`.
                 *
                 * It reached only the operator log and never the response, so the *"a prober learns
                 * nothing"* property survived in substance — the refusal is the same sentence either
                 * way, and the state had already been refused on principal binding above. What is
                 * wrong is narrower and worth not having: a figure in a money log attributed to this
                 * request was derived from a row this request does not own, which is the shape
                 * CLAUDE.md warns about one step further on.
                 *
                 * For a stranger the intent's OWN reason is the informative one anyway (*"a
                 * stranger's reference"*), and it is what `$ssTapRecorded` falls back to when the
                 * verdict carries no sentence. The owner's own mismatch — the case the verdict
                 * exists for — is unaffected: ownership holds there by construction.
                 */
                $ssTapIntentIsThisBuyers = $ssTapIntent !== null
                    && is_numeric($user->id ?? null)
                    && (int) ($ssTapIntent->user_id ?? 0) === (int) $user->id;

                if ($ssTapIntentIsThisBuyers && $ssTapReportedAmount !== null) {
                    [$ssTapVerdict, $ssTapVerdictReason] = \App\Services\PlanPurchaseIntent::amountVerdict(
                        (string) $ssTapIntent->expected_amount,
                        $ssTapReportedAmount
                    );
                }

                $ssTapRecoverable = $ssTapState === \App\Services\PlanPurchaseIntent::REFUSED_RECOVERABLE
                    || in_array($ssTapVerdict, [
                        \App\Services\PlanPurchaseIntent::AMOUNT_OVERPAID,
                        \App\Services\PlanPurchaseIntent::AMOUNT_SCALE_UNRESOLVED,
                    ], true);

                /* The verdict's own sentence is the reconcilable half, so it is what is recorded
                   when there is one. `amountVerdict()` returns an empty reason only for a MATCH and
                   for the default no-amount case, which is exactly when the intent's own reason is
                   the informative one (a stranger's reference, an already-spent intent, a currency
                   that disagrees). */
                $ssTapRecorded = $ssTapVerdictReason !== ''
                    ? $ssTapVerdict . ': ' . $ssTapVerdictReason
                    : $ssTapState . ': ' . $ssTapReason;

                if ($ssTapRecoverable) {
                    \App\Services\PlanPurchaseIntent::recordRecoverableRefusal(
                        'Tap',
                        (string) $tapChargeId,
                        $ssTapRecorded,
                        $user->id ?? null
                    );
                } else {
                    \App\Services\PlanPurchaseIntent::recordRefusal(
                        'Tap',
                        (string) $tapChargeId,
                        $ssTapRecorded,
                        (string) $tapChargeId,
                        $user->id ?? null
                    );
                }

                /*
                 * THE OPERATOR LOG, per `J63`'s sibling rule: a sanitized diagnostic for an
                 * authorized reader. The verdict, the state and the server's own reason — never a
                 * credential, never a provider payload, never a payment instrument. The amounts
                 * are the platform's own figures about its own plan.
                 */
                \Illuminate\Support\Facades\Log::warning('Tap plan activation refused: the payment does not match a recorded purchase intent.', [
                    'state' => $ssTapState,
                    'amount_verdict' => $ssTapVerdict,
                    'reason' => $ssTapReason,
                    'recoverable' => $ssTapRecoverable,
                    'user_id' => $user->id ?? null,
                ]);

                return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
            }

            /*
             * THE PLAN THE MONEY WAS ACTUALLY FOR. Everything below reads `$plan` and
             * `$coupanCode`, so reassigning both here IS the fix: the forgeable `$request->plan`
             * and `$request->coupon_code` no longer reach the entitlement or the recorded price.
             */
            $plan = Plan::find($ssTapIntent->plan_id);

            if (empty($plan)) {
                \Illuminate\Support\Facades\Log::warning('Tap plan activation refused: the payment does not match a recorded purchase intent.', [
                    'state' => 'intent_plan_missing',
                    'amount_verdict' => \App\Services\PlanPurchaseIntent::AMOUNT_MATCHES,
                    'reason' => 'the intent names a plan that no longer exists',
                    'recoverable' => true,
                    'user_id' => $user->id ?? null,
                ]);

                return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
            }

            $coupanCode = $ssTapIntent->coupon_code;

            /*
             * Server-owned: was `$request->amount`. See GuardsPlanActivation — and since `J23` the
             * PLAN it is computed from comes from the intent rather than from the URL, which is the
             * half that makes the figure mean anything.
             *
             * THE RESIDUAL, STATED: `serverOwnedPlanPrice()` rounds to TWO decimals, so on a
             * three-decimal currency the RECORDED figure can differ from the figure charged in the
             * third decimal. That is a reporting figure and not the charge, and it is deliberately
             * left alone: `AuthorizeNetPaymnetController` uses the same shared rule as the amount
             * actually captured from a card, so changing its rounding would change what a card is
             * charged on a different rail. The figure that was CHARGED is on the intent
             * (`expected_amount`, scale 4) and is what the comparison above used.
             */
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
            $order->payment_type = 'Tap';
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

            /*
             * PORTABLE AND CASE-EXACT, AND THIS ONE WAS A HALF-WRITTEN STATE ON ANY NON-MySQL
             * CONNECTION — measured, not inferred.
             *
             * `whereRaw('BINARY `code` = ?')` runs UNCONDITIONALLY here, AFTER `$order->save()` and
             * BEFORE `assignPlan()`. On sqlite it raises `near "`code`": syntax error`, so a
             * genuinely captured Tap payment wrote the plan order and then threw, leaving the order
             * recorded and the entitlement never assigned — the exact shape
             * `GuardsPlanActivation::findPlanCouponExact()` documents for five sibling handlers.
             * MEASURED while driving `J23`'s positive case: the order row existed, `users.plan_id`
             * was still NULL, and the merchant was shown the PDO message.
             *
             * Production is MySQL, so this is not a production defect — it is why the positive path
             * of this rail had never been exercised by anything. On MySQL the replacement is
             * behaviourally identical.
             */
            $coupons = $this->planCouponForRecording($coupanCode);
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

            /*
             * ═══════════════════════════════════════════════════════════════════════════════════
             * THE ENTITLEMENT FIRST, THEN THE ATTACHMENT — and WITHOUT the attachment this whole
             * decision's "recorded and reconciled" half would have been drowned by its own
             * successes. Found by self-review of this change.
             * ═══════════════════════════════════════════════════════════════════════════════════
             *
             * `PlanPurchaseIntent::unreconciled()` surfaces, among other shapes,
             * `status = consumed AND plan_order_id IS NULL` — *"spent with nothing to show"*, the
             * captured-payment-that-activated-nothing state `J23` asks to be able to see. A rail
             * that consumes an intent and never attaches its order therefore reports **every
             * successful purchase** as unreconciled, and the real cases are lost in them.
             *
             * THE FIGURE THAT STOOD HERE WAS WRONG AND IS NOT RESTATED -- `GAP-1180`. It said
             * *"`attachOrder()` has ONE call site in the whole application
             * (`PaytmPaymentController`)"* and then called Tap's own *"a third"*, which does not
             * add up even against itself; the real set also holds
             * `PlanPurchaseSettlement::settleInsideTransaction()`, real code and not a comment.
             * **A COUNT IN PROSE IS WHAT THIS REPOSITORY HAS WATCHED ROT ELEVEN TIMES IN ONE
             * FIGURE**, so the census is `tests/Unit/Payments/PlanIntentAttachmentCensusTest` and
             * no number is written here. The SUBSTANTIVE claim is unaffected and is measured
             * there. Cashfree and Mollie USED to consume an intent and never attach, reporting every
             * successful purchase as unreconciled; `GAP-841` closed both (2026-12-19) — they now call
             * `attachOrder()` on their successful-assignPlan branch, so the census's
             * consume-without-attaching set is empty and no first-party plan rail is left in that
             * state. Adding Tap's attachment was not a fix for them; they were reported until fixed
             * in their own change rather than swept in here.
             *
             * THE ORDER OF THESE TWO LINES IS LOAD-BEARING AND IT IS NOT MINE — `PaytmPayment
             * Controller` had it wrong and an independent review corrected it there:
             * *"attachOrder() used to run BEFORE assignPlan(), which made plan_order_id mean 'an
             * order exists' rather than 'this purchase completed' ... unreconciled()'s
             * captured-payment clause requires plan_order_id IS NULL, so the one state requirement
             * 5 asks to surface was the one state it could not see."* Attaching only after a
             * successful activation makes the column set if and only if the purchase completed.
             *
             * AND THE THROW IS CAUGHT HERE RATHER THAN BY THE OUTER `catch`. `assignPlan()` can
             * raise as well as return `is_success => false`, and this method's outer catch flashes
             * `$e->getMessage()` — an internal message to the merchant, which is also the shape
             * `J63` forbids — while recording NOTHING about a payment that was captured. So the
             * raise is caught, logged at `error` (this codebase's established level for a
             * third-party-integration failure, and deliberately outside the observability
             * inventory per `SecurityLogInventoryTest`'s own documented choice), and the intent is
             * left UNATTACHED so `unreconciled()` surfaces it.
             *
             * **THIS CATCH ARM IS DEFENSIVE AND UNDRIVEN, AND THAT IS SAID RATHER THAN IMPLIED.**
             * `assignPlan()`'s reachable raise was closed by a `?->` on `$oldplan`, so no fixture
             * in `TapPlanChargeBindingTest` makes it throw; the attachment half IS driven. An arm
             * that cannot be driven is worth having here only because the alternative is a
             * captured payment with no record at all, which is the exact state Paytm measured.
             */
            try {
                $assignPlan = $user->assignPlan($plan->id);
            } catch (\Throwable $theEntitlementRaised) {
                \Illuminate\Support\Facades\Log::error('Tap payment verified and captured, but the entitlement did not activate.', [
                    'plan_order_id' => $order->id,
                    'plan_id' => $plan->id,
                    'user_id' => $user->id,
                    'reason' => 'assignPlan raised: ' . $theEntitlementRaised->getMessage(),
                ]);

                return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
            }

            if (! empty($assignPlan['is_success'])) {
                \App\Services\PlanPurchaseIntent::attachOrder('Tap', (string) $tapChargeId, $order->id);
            }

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
