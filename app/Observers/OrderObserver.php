<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\OrderFinancialService;

class OrderObserver
{
    /**
     * 1. عند إنشاء طلب جديد
     */
    public function created(Order $order): void
    {
        $this->bindPendingGatewayClaim($order);

        try {
            // هذه الدالة ذكية: تنشئ السجل المالي، وإذا كان الطلب "Paid" تضيفه للمحفظة فوراً
            app(OrderFinancialService::class)->createForOrder($order);
        } catch (\Exception $e) {
            /*
             * P4-F032 -- THE SWALLOW IS KEPT; THE SILENCE IS NOT.
             * =====================================================================================
             *
             * `OrderFinancialService::createForOrder()` opens with
             * `StoreWallet::where('store_id', ...)->lockForUpdate()->firstOrFail()`, so a store
             * whose `store_wallets` row does not exist yet throws `ModelNotFoundException` -- an
             * `\Exception`, caught here. The order commits, no `store_order_financials` row is
             * written, and the merchant's credit for that order is lost PERMANENTLY: nothing on
             * any path revisits it.
             *
             * THE SWALLOW ITSELF IS RIGHT and is deliberately left alone. Letting this throw would
             * now roll back the whole order write (P4-F026 gave the two storefront writers a
             * transaction), so a missing wallet row would stop the store selling. Losing a ledger
             * entry is bad; refusing every order is worse.
             *
             * WHAT IS FIXED HERE IS THAT NOBODY COULD TELL. `Log::error` with a concatenated
             * message named no store, no order and no amount, and the observability census tracks
             * `critical` and `warning` only -- so a merchant could lose every wallet credit they
             * ever earned and the only trace was one unattributed line nothing reads.
             *
             * WHAT IS **NOT** FIXED HERE, deliberately: creating the missing wallet. That would
             * start crediting orders that credit nothing today, which changes a merchant's balance
             * semantics mid-stream and does nothing for the credits already lost. It is an owner
             * decision of the same family as P4-F124, and it is recorded as one.
             */
            /*
             * `getAttributes()` AND NOT `$order->payment_status`, and this is not style.
             *
             * Eloquent's `getAttribute()` falls through to the RELATIONSHIP resolver for any name
             * that is not a loaded column, and throws `LogicException: must return a relationship
             * instance`. `??` does not suppress it -- the throw happens before the coalesce. So
             * the first version of this line threw FROM INSIDE THIS CATCH, replacing the real
             * financial error with a confusing one, exactly the failure mode the compensation
             * guards elsewhere in this change were written to avoid. Caught by the Unit suite
             * (`MigrationPortabilityTest::test_order_insert_persists_currency_code_and_symbol`),
             * whose thin schema has no `payment_status` column -- a reading a full-schema test
             * could not have produced.
             *
             * The raw attribute bag has no fallback of any kind, which is the only safe shape for
             * a diagnostic that runs in a catch.
             */
            $ssAttributes = $order->getAttributes();

            \Illuminate\Support\Facades\Log::critical('Order financial record was not written; the wallet credit for this order is lost.', [
                'order_id' => $order->getKey(),
                'store_id' => $ssAttributes['store_id'] ?? null,
                'final_price' => $ssAttributes['final_price'] ?? null,
                'payment_status' => $ssAttributes['payment_status'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * `P01-D2` — BIND THE DURABLE GATEWAY CLAIM TO THE ORDER IT PRODUCED.
     * =============================================================================================
     *
     * `GuardsGatewayReturn::claimGatewayReturnDurably()` records the capture in
     * `order_gateway_references` BEFORE the order exists — a claim taken afterwards cannot refuse
     * the replay that has already written the row. This is the other half: the order now exists, so
     * the capture can say which order it produced.
     *
     * WHY HERE AND NOT IN THE SEVEN HANDLERS. This is the one place every order write passes
     * through, so no branch can be missed — and the census's own history is the argument: the
     * previous replay census read a writer as guarded *because its sibling in the same file
     * claimed*, and `PayUPaymentController` imports the guard trait and never calls it. Two of the
     * seven return handlers are over 1,300 lines with several write branches. A control that must
     * be remembered at every branch is a control that will be missed at one.
     *
     * IT IS A NO-OP FOR EVERY OTHER WRITER. The holder is request-scoped and only the gateway-return
     * trait ever fills it, so a merchant form, a till sale, an API post or a COD checkout reaches
     * this line, finds nothing, and does nothing. `take()` is single-use, so a second order in the
     * same request cannot inherit the binding either.
     *
     * WHAT IT IS FOR, beyond tidiness: `GatewayReference::unreconciled()` is the review queue owner
     * decision **D-29.4** requires — *captures in this store that produced no order* — and it
     * selects on `order_id IS NULL`. Without this bind, every successful checkout would enter that
     * queue and the merchant finance screen would list its own successes as unreconciled money. A
     * working replay control that breaks a different surface is not a working slice, which is why
     * the bind ships with the claim rather than after it.
     *
     * IT MOVES NO MONEY. `bind()` writes `order_id` and `bound_at` and nothing else — no
     * `payment_status`, no wallet, no stock. D-29.4 reserves all of those.
     *
     * FAILURE IS SWALLOWED AND LOGGED, for the same reason as the financial record below: this runs
     * inside the order write, and letting a reconciliation bookkeeping failure roll back a paid
     * customer's order would be a far worse outcome than an unbound row an operator can see in the
     * queue the row is already in.
     */
    private function bindPendingGatewayClaim(Order $order): void
    {
        try {
            $claim = app(\App\Support\Commerce\PendingGatewayClaim::class)->take();

            if ($claim === null) {
                return;
            }

            /*
             * THE ORDER MUST BE IN THE CLAIM'S OWN STORE, and this guard came out of reviewing my
             * own change rather than from a failure.
             *
             * The claim's `store_id` is the stored checkout state's; the order's is whatever its
             * handler wrote. Today they cannot diverge -- each handler writes the order for the
             * store it read the state for -- but "today they cannot" is not a control, and what
             * this method writes is a FINANCIAL record: binding a capture to an order in another
             * store would be a cross-tenant one, and `bind()`'s own predicate is on the CLAIM's
             * store, so it could not refuse it. CLAUDE.md's standing rule is that a predicate must
             * come from the principal and never be assumed, and `null_tenant => 'open'` is the
             * reason assumptions here have cost four separate defects.
             *
             * It fails CLOSED, deliberately: a mismatch leaves the capture unbound, which puts it
             * in `GatewayReference::unreconciled()` -- the queue an operator already reads -- and
             * logs at `warning`. A wrong binding would be silent and permanent, since `bind()`
             * never moves an existing one.
             */
            $orderStore = $order->getAttributes()['store_id'] ?? null;

            if ($orderStore === null || (int) $orderStore !== (int) $claim['store_id']) {
                /* NO APOSTROPHE IN THIS MESSAGE, deliberately: the observability census reads a
                   message as the first single-quoted string, so an escaped apostrophe truncates it
                   and the inventory row can never match the source. Measured -- the resync tool
                   refused to write until this was reworded. */
                \Illuminate\Support\Facades\Log::warning('Gateway capture not bound: the order belongs to another store.', [
                    'order_id' => $order->getKey(),
                    'order_store_id' => $orderStore,
                    'claim_store_id' => $claim['store_id'],
                    'gateway' => $claim['gateway'],
                    'reason' => 'P01-D2. Binding a capture to an order in another store would be a '
                        . 'cross-tenant financial record, and bind() predicates on the CLAIM\'s '
                        . 'store so it could not refuse it. The capture stays unbound and visible '
                        . 'in GatewayReference::unreconciled().',
                ]);

                return;
            }

            /*
             * EVERY identity, since `B2`: the claim covers each one a return can be known by, and
             * all of them must point at the order so none is left unbound in
             * `GatewayReference::unreconciled()` -- the queue D-29.4 requires for captures that
             * produced NO order. `order_id` carries only a plain index, so several references
             * pointing at one order is what the schema already allows.
             */
            foreach ($claim['references'] as $reference) {
                \App\Services\GatewayReference::bind(
                    $claim['store_id'],
                    $claim['gateway'],
                    $reference,
                    $order->getKey()
                );
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Gateway capture was not bound to the order it produced.', [
                'order_id' => $order->getKey(),
                'error' => $e->getMessage(),
                'reason' => 'P01-D2. The replay claim itself is unaffected -- the row exists and '
                    . 'still refuses a replay. What is lost is the link from the capture to this '
                    . 'order, so the capture stays in GatewayReference::unreconciled(), which is '
                    . 'the queue an operator reads. Visible rather than silent, and not worth '
                    . 'rolling back a paid order for.',
            ]);
        }
    }

    /**
     * 2. عند تحديث بيانات الطلب
     */
    public function updated(Order $order): void
    {
        $this->reverseReferralRewardIfSettled($order);

        /*
         * ما نهتم بأي تعديل آخر على الطلب.
         * فقط إذا تغيرت حالة الدفع (payment_status)
         */
        if (!$order->wasChanged('payment_status')) {
            return;
        }

        try {
            // مزامنة المحفظة بناءً على الحالة الجديدة (مدفوع أو غير مدفوع)
            app(OrderFinancialService::class)->syncFromOrder($order);
        } catch (\Exception $e) {
            \Log::error('Order Observer - Updated Error: ' . $e->getMessage());
        }
    }

    /**
     * `MKT-006` / `J37` — «عكس المكافآت عند الإلغاء والاسترداد». REVERSE A REFERRAL COMMISSION.
     * =============================================================================================
     *
     * The recovered plan's own words: *reverse rewards on cancellation and refund*. `GAP-191`
     * measured the gap — the vendored referral module *"has no cancel, refund or reversal
     * handling"* — so a cancelled order left its commission on a referrer's balance for ever.
     *
     * WHY HERE AND NOT IN THE HANDLERS, which is the same argument `bindPendingGatewayClaim()`
     * makes one method up: this is the one place every order UPDATE passes through. Cancellation
     * and return are written from several screens and an API, two of the shipped controllers are
     * over 1,300 lines with several branches each, and a control that must be remembered at every
     * branch is one that will be missed at one.
     *
     * IT IS A NO-OP FOR EVERY STORE THAT HAS NOT SWITCHED A REFERRAL PROGRAMME ON, which is the
     * safety argument for landing it on a money path at all. `ReferralRewards::reverseFor()`
     * returns immediately when the substrate is absent, and then again when no
     * `affiliate_transactions` row exists for the order — and `affiliate_settings.is_enable`
     * defaults to `0`, so no commission has ever been granted anywhere in this deployment. The
     * change therefore cannot alter any balance that exists today; what it changes is what happens
     * to a commission granted AFTER a merchant configures a rule.
     *
     * `delivered_status` AND `wasChanged`, SO IT FIRES ON THE TRANSITION AND NOT ON EVERY SAVE. A
     * cancelled order is saved again by other writers, and a reversal that re-ran would be refused
     * by its own idempotence anyway — but asking `wasChanged` first keeps the cost at zero and
     * keeps the intent readable: this acts when an order BECOMES settled.
     *
     * BOTH TERMINAL STATES, because the plan names both halves: `STATE_CANCELLED` is the
     * cancellation and `STATE_RETURN` is the refund route — `FulfilmentStateMachine::TERMINAL` is
     * exactly those two, and reading it rather than restating the integers is what stops this and
     * the state machine drifting apart.
     *
     * IT CANNOT FAIL THE SAVE. `reverseFor()` swallows and reports everything it throws, for the
     * reason the two methods above record: this runs inside an order write, and letting reward
     * bookkeeping roll back a merchant's status change would be a far worse outcome than a
     * commission that stayed on a balance.
     */
    private function reverseReferralRewardIfSettled(Order $order): void
    {
        if (! $order->wasChanged('delivered_status')) {
            return;
        }

        $state = \App\Support\Orders\FulfilmentStateMachine::stateOf(
            $order->getAttributes()['delivered_status'] ?? null
        );

        if ($state === null || ! in_array($state, \App\Support\Orders\FulfilmentStateMachine::TERMINAL, true)) {
            return;
        }

        \App\Support\Referrals\ReferralRewards::reverseFor(
            $order,
            $state === \App\Support\Orders\FulfilmentStateMachine::STATE_CANCELLED ? 'cancelled' : 'returned'
        );
    }
}