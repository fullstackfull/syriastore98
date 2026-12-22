<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\AuditLog;
use App\Models\Plan;
use App\Models\User;
use App\Models\PlanOrder;
use App\Models\Utility;
use App\Http\Controllers\Concerns\GuardsPlanActivation;
use App\Support\Database\RetriedTransaction;


class BankTransferController extends Controller
{
    use GuardsPlanActivation;

    public function planPayWithbank(Request $request)
    {
        if ($request->payment_receipt)
        {
            $request->validate(
                [
                    'payment_receipt' => 'image',
                ]
            );
        }
        $admin_payment_setting = getSuperAdminAllSetting();
        $currency       = $admin_payment_setting['CURRENCY_NAME'];
        $planID         = \Illuminate\Support\Facades\Crypt::decrypt($request->plan_id);
        $plan           = Plan::find($planID);
        $user = Auth::user();
        if ($this->transferIsWaiting($user, $planID))
        {
            return redirect()->route('plan.index')->with('error', __('You already send Payment request to this plan.'));
        }
        // Before the receipt is stored.
        if ($refusal = $this->planCouponRefusal(trim((string) $request->coupon)))
        {
            return redirect()->back()->with('error', $refusal);
        }
        $coupon = $request->coupon ? $this->planCouponForRecording(trim((string) $request->coupon)) : null;
        if ($request->payment_receipt)
        {

            $dir = 'uploads/receipt';
            if($request->payment_receipt) {
                // P1-SEC-73. A merchant's payment slip is opened by the PLATFORM OPERATOR from a link (plans/receipt.blade.php, `target="_blank"`, no
                // `download`), and anyone can be a merchant: the caller's own gate (`image`) admits SVG in this framework version, which is script on
                // the application's origin in the operator's browser. So the slip is a raster image, under a name the server chose -- it was
                // the client's own, in the folder every store's guest receipts share, where a name known to a stranger could be written over.
                $fileName = \App\Services\PlatformUploadPolicy::receiptName($request->payment_receipt);
                $path = Utility::upload_file($request, 'payment_receipt', $fileName, $dir, \App\Services\PlatformUploadPolicy::imageRules(['bmp']));
            }
            if ($path['flag'] == 1) {
                $payment_receipt = $path['url'];
            } else {
                return redirect()->back()->with('error', __($path['msg']));
            }
            if ($plan) {
                // One at a time for an account: two requests at once, a double click for instance, left two transfers
                // waiting for one payment, and approving both gives the plan twice.
                $refusal = RetriedTransaction::run(function () use ($request, $user, $plan, $coupon, $currency, $payment_receipt): ?string {
                    User::disableCache()->whereKey($user->id)->lockForUpdate()->first();

                    if ($this->transferIsWaiting($user, $plan->id)) {
                        return __('You already send Payment request to this plan.');
                    }

                    if ($coupon !== null && ! $this->planCouponHasAUseLeft($coupon)) {
                        return __('This coupon code has expired.');
                    }

                    // Not the time in seconds: two merchants who sent theirs in the same second had one number, and
                    // the second of them was answered with an error page.
                    $orderID = strtoupper(str_replace('.', '', uniqid('', true)));

                    $order                 = new PlanOrder();
                    $order->order_id       = $orderID;
                    $order->name           = $user->name;
                    $order->card_number    = '';
                    $order->card_exp_month = '';
                    $order->card_exp_year  = '';
                    $order->plan_name      = $plan->name;
                    $order->plan_id        = $plan->id;
                    $order->price          = $coupon === null ? $plan->price : $this->planPriceAfterCoupon($plan, $coupon);
                    $order->price_currency = $currency;
                    $order->txn_id         = isset($request->TXNID) ? $request->TXNID : '';
                    $order->payment_type   = 'Bank Transfer';
                    $order->payment_status = 'Pending';
                    $order->receipt        = $payment_receipt;
                    $order->user_id        = $user->id;
                    $order->save();

                    $this->recordPlanCouponRedemption($coupon, $user, $orderID);

                    return null;
                });

                if ($refusal !== null) {
                    return redirect()->back()->with('error', $refusal);
                }

                return redirect()->route('plan.index')->with('success', __('Plan payment request send successfully!'));
            }
        }

        return redirect()->back()->with('error', __('Something is wrong'));
    }

    public function show(PlanOrder $order, $id)
    {
        $order = PlanOrder::find($id);
        $admin_payment_setting = getSuperAdminAllSetting();

        return view('order.show', compact('order', 'admin_payment_setting'));
    }

    /**
     * Approve a bank-transfer plan order and grant the plan it paid for.
     *
     * Authorization is on the route (PlatformOperatorOnly, routes/web.php), which is why
     * there is no check here. What was missing was everything downstream of it:
     *
     *   - NOT IDEMPOTENT. The handler re-granted the plan on every call regardless of the
     *     order's current status, and assignPlan() rewrites plan_expire_date (now()+period, or
     *     -- since owner ruling J28, 2026-12-02 -- the merchant's own unexpired expiry +period
     *     when the approved order is for the plan they already hold, so a second approval of the
     *     same order adds a whole period rather than resetting to the same date)
     *     (User.php). A double-submit, a browser retry or a refresh therefore extended a
     *     subscriber's term for free, as many times as the button was pressed. The status
     *     guard below is the fix; it is the one behaviour change in this method.
     *   - A deleted user or a deleted plan fataled on `$user->assignPlan(...)` /
     *     `$plann->duration` instead of reporting the broken reference.
     *   - The status write and the plan grant were two uncommitted statements, so a failure
     *     between them left an order marked Approved with no plan granted.
     *   - Nothing was audited, on the one surface that converts money into entitlement.
     */
    /** Whether a transfer of this account for this plan still waits for the operator. */
    private function transferIsWaiting(User $user, $planId): bool
    {
        return PlanOrder::disableCache()->where('plan_id', $planId)->where('payment_status', 'Pending')->where('user_id', $user->id)->exists();
    }

    /**
     * REFUSE ANYTHING THAT IS NOT THE PLATFORM OPERATOR. GAP-307.
     *
     * `orderapprove()`'s own docblock said verbatim that it carried no in-handler check, and it is
     * the one in this bucket that matters most: it sets `payment_status = 'Approved'` and calls
     * `assignPlan()`, so it turns money into an entitlement. `PlatformOperatorOnly` was the SOLE
     * control on it, and neither route uses route-model binding, so `SubstituteBindings` could not
     * answer 404 ahead of the gate either.
     *
     * `instanceof User` BEFORE `isOperator()`, the same order `PlatformOperatorOnly:113` uses:
     * `isOperator()` reads `->type` off whatever it is handed and `'type'` is in
     * `Customer::$fillable`. And `isOperator()` rather than a raw `!==` comparison, because it
     * normalises a trailing space the way MySQL's PAD SPACE comparison does.
     *
     * `abort(403)` matches what the middleware already answers, so no principal that succeeds
     * today sees a different response.
     */
    private function refuseUnlessPlatformOperator()
    {
        $actor = auth()->user();

        if (! $actor instanceof \App\Models\User || ! \App\Policies\UserPolicy::isOperator($actor)) {
            abort(403, __('Permission denied.'));
        }

        return null;
    }

    public function orderapprove($id)
    {
        // GAP-307: the gate is no longer the only control on this write.
        if ($refusal = $this->refuseUnlessPlatformOperator()) {
            return $refusal;
        }

        // Decided on the locked row. Two answers at once both found the order open: approved twice it gave two periods,
        // and approved while it was being rejected it read 'Rejected' with the plan given.
        return RetriedTransaction::run(function () use ($id) {
            $order = PlanOrder::disableCache()->whereKey($id)->lockForUpdate()->first();

            if (! $order) {
                return redirect()->back()->with('error', __('Something is wrong'));
            }

            if ($order->payment_status === 'Approved') {
                return redirect()->back()->with('error', __('This order has already been approved.'));
            }

            // A rejected transfer, or an order that a gateway settled, is not waiting for an answer: approving it gave
            // a plan, or one more period, that nobody paid for.
            if ($order->payment_status !== 'Pending') {
                return redirect()->back()->with('error', $order->payment_status === 'Rejected'
                    ? __('This order has already been rejected.')
                    : __('Something is wrong'));
            }

            $user = User::disableCache()->whereKey($order->user_id)->lockForUpdate()->first();
            $plan = Plan::find($order->plan_id);

            if (! $user || ! $plan) {
                return redirect()->back()->with('error', __('Something is wrong'));
            }

            $previousStatus = $order->payment_status;

            $order->payment_status = 'Approved';
            $order->save();

            $user->assignPlan($order->plan_id, $plan->duration);

            AuditLog::record('plan_order_approved', $order, [
                'payment_status' => $previousStatus,
            ], [
                'payment_status' => 'Approved',
                'plan_id'        => $order->plan_id,
                'beneficiary_id' => $user->id,
            ]);

            return redirect()->back()->with('success', __('Order Successfully Approved'));
        });
    }

    /**
     * Reject a bank-transfer plan order.
     *
     * Rejecting an ALREADY-APPROVED order is refused. The old handler allowed it, and it
     * only rewrote `payment_status`: the plan granted at approval stayed on the user, so the
     * result was a rejected order and a live subscription. Reversing a granted plan is the
     * refund path (PlanController::refund), which revokes entitlement as well.
     */
    public function orderreject($id)
    {
        // GAP-307: the gate is no longer the only control on this write.
        if ($refusal = $this->refuseUnlessPlatformOperator()) {
            return $refusal;
        }

        // On the locked row, for the reason given in orderapprove().
        return RetriedTransaction::run(function () use ($id) {
            $order = PlanOrder::disableCache()->whereKey($id)->lockForUpdate()->first();

            if (! $order) {
                return redirect()->back()->with('error', __('Something is wrong'));
            }

            if ($order->payment_status === 'Approved') {
                return redirect()->back()->with('error', __('An approved order cannot be rejected. Use the refund flow instead.'));
            }

            if ($order->payment_status === 'Rejected') {
                return redirect()->back()->with('error', __('This order has already been rejected.'));
            }

            // What a gateway settled is paid, whatever word it wrote; only a waiting transfer can be turned down.
            if ($order->payment_status !== 'Pending') {
                return redirect()->back()->with('error', __('Something is wrong'));
            }

            $previousStatus = $order->payment_status;

            $order->payment_status = 'Rejected';
            $order->save();

            AuditLog::record('plan_order_rejected', $order, [
                'payment_status' => $previousStatus,
            ], [
                'payment_status' => 'Rejected',
            ]);

            return redirect()->back()->with('success', __('Order Successfully Rejected'));
        });
    }

    /*
     * P2.5-SEC-DESTRUCTIVE F-1. THIS DOOR HAD NO LOCK, AND IT IS THE IRREVERSIBLE ONE.
     *
     * `destroy(PlanOrder $order)` is route-model bound, so `if ($order)` below is decoration --
     * it is never null -- and the route carries `web, auth, xss, setlocate, verified` and NOTHING
     * else. MEASURED end to end: merchant A sent DELETE /bank_transfer/{B's plan order id} and the
     * row was gone; so did a STAFF member holding no permission at all. What goes is a
     * SUBSCRIPTION PAYMENT RECORD -- order id, price paid, payment status and the pointer to the
     * bank slip the merchant uploaded -- hard deleted, with no soft delete on PlanOrder and no
     * audit row to restore it from.
     *
     * THE REPOSITORY ALREADY STATED THIS PRINCIPLE AND THIS DOOR DID NOT READ IT.
     * `BulkDeleteTenantGuard` puts `plan-order` in PLATFORM_GLOBAL precisely because "letting the
     * payer erase it is an audit problem". The BULK door refuses it; the SINGLE-ROW door did not
     * look. Four of the five routes on this screen were gated by earlier reviews -- show, approve,
     * refund -- and the one that destroys was the one left open.
     *
     * THE GATE MIRRORS THE LIST'S OWN SCOPE, which is what makes it a fix and not a new policy:
     * `PlanOrderDataTable::query()` shows a non-operator only `users.id = auth()->user()->id`, so
     * a merchant can only ever SEE their own. This refuses what they could never have listed.
     * Operator-first, because `isAbleTo()` alone refuses the platform operator in this codebase.
     *
     * WHAT THIS DELIBERATELY DOES NOT DECIDE: whether the legitimate owner should be able to
     * erase their own payment record at all. That is an audit question with a financial
     * dimension, it is recorded for the owner in the acceptance report, and this change leaves
     * that behaviour exactly as it was.
     */
    /**
     * DELETION OF A SUBSCRIPTION PAYMENT RECORD IS PROHIBITED. This method refuses everyone.
     *
     * Owner instruction, 2026-11-11: *"Treat financial-record deletion as prohibited pending an
     * approved retention and correction policy."* A `PlanOrder` is a financial record -- order id,
     * price paid, payment status, and the pointer to the bank slip the merchant uploaded as proof
     * of payment. There is no retention or correction policy in `docs/security/` yet, so there is
     * nothing to delete *under*, and a hard delete leaves no audit row behind: `PlanOrder` is not
     * `Cachable`, has no `SoftDeletes`, and nothing writes an `AuditLog` on this path.
     *
     * THIS IS A DELIBERATE TIGHTENING OF AN EARLIER FIX, NOT A REGRESSION. The shipped code was
     * `if ($order) { $order->delete(); }` -- decoration, because route-model binding guarantees
     * `$order`, so any authenticated caller erased any merchant's payment record (F-1). That was
     * first repaired to admit the platform operator and the record's own owner, matching
     * `PlanOrderDataTable::query()`, which shows a non-operator only `users.id = auth()->id()`.
     * The instruction above then superseded that: the owner and the operator are now refused too.
     * Two tests in `DestructiveRoutesTenantGuardTest` were inverted to match and say so by name,
     * so this does not read as a broken feature.
     *
     * DO NOT re-admit a caller here to make a UI affordance work. The affordance was removed in
     * `resources/views/plans/action.blade.php` in the same change, precisely so that nobody
     * restores deletion in order to fix a button. When a retention and correction policy is
     * approved, implement correction (a reversing entry, or a soft delete with an audit row)
     * rather than reinstating a hard delete.
     */
    public function destroy(PlanOrder $order)
    {
        return redirect()->back()->with(
            'error',
            __('Deleting a payment record is not permitted.')
        );
    }

}
