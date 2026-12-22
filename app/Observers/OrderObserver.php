<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\OrderFinancialService;

class OrderObserver
{
    /**
     * `orders.return_status` for a return the merchant has APPROVED.
     *
     * The vocabulary is `Order::getDeliveredStatusStringAttribute()`'s own branch chain: `1` is
     * "Return request processing", `2` is "Return", `3` is "Return cancelled". Named here because
     * `OrderController::order_return_request()` takes the integer straight off the request and the
     * column has no constant of its own anywhere in the application.
     */
    private const RETURN_APPROVED = 2;

    /**
     * 1. عند إنشاء طلب جديد
     */
    public function created(Order $order): void
    {
        $this->bindPendingGatewayClaim($order);

        /*
         * `P04-RET-02` -- THE RETURN-POLICY TERMS THAT APPLY TO THIS ORDER, CAPTURED ONCE.
         *
         * Owner Decision 10, 2026-12-05: *"Persist the approved return-policy terms applicable to
         * the order so a later merchant setting change does not silently alter existing customer
         * entitlements."*
         *
         * HERE, AND NOT IN THE THIRTEEN WRITERS, for the reason `bindPendingGatewayClaim()`'s own
         * docblock gives below: this is the one place every order write passes through, and *"a
         * control that must be remembered at every branch is a control that will be missed at
         * one."*
         *
         * IT CANNOT FAIL AN ORDER. `ReturnWindowPolicy::captureForOrder()` swallows and logs every
         * throw of its own, so there is no `try` here to add: a throw would roll back the whole
         * order write on the two storefront writers (`P4-F026` gave them a transaction) and stop a
         * store selling. An order with no recorded terms reads `policy_not_recorded` and is NEVER
         * enforced, so a failed capture withholds nothing from the shopper -- the direction every
         * uncertainty in that class resolves to.
         *
         * BEFORE the financial write below, so a store whose `store_wallets` row is missing --
         * the `ModelNotFoundException` the catch below exists for -- still gets its return terms
         * recorded. The two are independent and neither should cost the other.
         */
        \App\Services\ReturnWindowPolicy::captureForOrder($order);

        try {
            // هذه الدالة ذكية: تنشئ السجل المالي، وإذا كان الطلب "Paid" تضيفه للمحفظة فوراً
            app(OrderFinancialService::class)->createForOrder($order);
        } catch (\Exception $e) {
            \App\Support\Database\RetriedTransaction::rethrowIfLost($e);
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
            \App\Support\Database\RetriedTransaction::rethrowIfLost($e);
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
        $this->reverseLoyaltyPointsIfNoLongerFulfilled($order);
        $this->withdrawVerifiedPurchaseIfSettled($order);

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
            \App\Support\Database\RetriedTransaction::rethrowIfLost($e);
            \Log::error('Order Observer - Updated Error: ' . $e->getMessage());
        }

        if ($this->reverseReferralRewardIfNoLongerPaid($order)) {
            $this->reverseLoyaltyPointsIfNoLongerPaid($order);

            return;
        }

        $this->grantReferralRewardIfPaid($order);
        $this->earnLoyaltyPointsIfPaid($order);
    }

    /**
     * `MKT-005` — «نقاط ولاء». CREDIT LOYALTY POINTS WHEN THE MONEY ARRIVES.
     * =============================================================================================
     *
     * HERE, BESIDE THE REFERRAL GRANT, AND FOR THE SAME THREE REASONS that method's docblock sets
     * out at length. This is the one place every order UPDATE passes through; `payment_status` is
     * written from dozens of sites across `app/`, several of them in controllers over 1,300 lines;
     * and a control that must be remembered at every branch is one that will be missed at one.
     *
     * THE SETTLEMENT PREDICATE IS THE REFERRAL ONE AND NOT A SECOND READING OF THE SAME COLUMN.
     * `ReferralRewards::paymentHasSettled()` already owns the question "did the money arrive", over
     * a free-text column whose spellings were measured once; a loyalty-specific copy would be a
     * second vocabulary that drifts, and the two programmes disagreeing about whether one order was
     * paid is a defect no screen would explain.
     *
     * `product_price` IS NOT THE BASIS — `final_price` IS, which is what the shopper actually paid.
     * The vendored `AddRewardClubPointLis` earns on `product_price`, i.e. before shipping, tax and
     * any coupon; that is the vendored module's policy and it keeps it. A first-party programme
     * whose own rule is "points per unit spent" has to read the figure the shopper spent, or a
     * coupon-heavy order earns points the merchant never took money for.
     *
     * IT CANNOT FAIL THE SAVE. `earnForOrder()` catches and reports everything, for the reason the
     * referral methods record: this runs inside an order write, and letting points bookkeeping roll
     * back a payment confirmation would be a far worse outcome than a missing points row.
     */
    private function earnLoyaltyPointsIfPaid(Order $order): void
    {
        if (! \App\Support\Referrals\ReferralRewards::paymentHasSettled(
            $order->getAttributes()['payment_status'] ?? null
        )) {
            return;
        }

        $attributes = $order->getAttributes();

        \App\Support\Loyalty\LoyaltyProgramme::earnForOrder(
            (int) ($attributes['store_id'] ?? 0),
            (int) ($attributes['customer_id'] ?? 0),
            (int) ($attributes['id'] ?? 0),
            (float) ($attributes['final_price'] ?? 0),
        );
    }

    /**
     * `MKT-005` — THE PAYMENT CAME UNDONE, SO THE POINTS DO TOO.
     *
     * The mirror of {@see self::reverseReferralRewardIfNoLongerPaid()}, and it runs in the same
     * limb: an order that WAS settled and is no longer settled had its money taken back, so points
     * earned on it are points earned on nothing. `LoyaltyProgramme::reverseForOrder()` clamps at the
     * balance and records any shortfall, so a shopper who has already spent them is not driven
     * negative.
     */
    private function reverseLoyaltyPointsIfNoLongerPaid(Order $order): void
    {
        $attributes = $order->getAttributes();

        \App\Support\Loyalty\LoyaltyProgramme::reverseForOrder(
            (int) ($attributes['store_id'] ?? 0),
            (int) ($attributes['customer_id'] ?? 0),
            (int) ($attributes['id'] ?? 0),
            'The payment for this order is no longer settled',
        );
    }

    /**
     * `MKT-005` / `MKT-006` — A CANCELLED OR RETURNED ORDER'S POINTS ARE TAKEN BACK.
     *
     * THE STATE VOCABULARY IS READ AND NOT RESTATED, exactly as
     * {@see self::reverseReferralRewardIfSettled()} does: `FulfilmentStateMachine::TERMINAL` is the
     * authority on which `delivered_status` values mean the order is over, and reading it rather
     * than naming the integers is what stops this limb and the state machine drifting apart.
     *
     * BOTH TERMINAL STATES, because `MKT-006`'s recovered words are «عكس المكافآت عند الإلغاء
     * والاسترداد» — reverse rewards on cancellation AND refund — and a shopper keeping points for an
     * order they sent back is the same defect in points that the referral reversal closed in money.
     */
    private function reverseLoyaltyPointsIfNoLongerFulfilled(Order $order): void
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

        $attributes = $order->getAttributes();

        \App\Support\Loyalty\LoyaltyProgramme::reverseForOrder(
            (int) ($attributes['store_id'] ?? 0),
            (int) ($attributes['customer_id'] ?? 0),
            (int) ($attributes['id'] ?? 0),
            $state === \App\Support\Orders\FulfilmentStateMachine::STATE_CANCELLED
                ? 'This order was cancelled'
                : 'This order was returned',
        );
    }

    /**
     * `MKT-005` / `D-06` / `J37` — EARN THE REFERRAL COMMISSION WHEN THE MONEY ARRIVES.
     * =============================================================================================
     *
     * THE DEFECT, measured over HTTP on the real web checkout door before this existed. The seven
     * `Utility::affiliateTransaction()` call sites fire immediately after the order is written,
     * gated only on `auth('customers')->user() && module_is_active('ProductAffiliate')`, and
     * nothing in them or in `ReferralRewards` read `payment_status`. So a cash-on-delivery
     * checkout of 250.00 wrote the order `Pending` -- owner decision **D-06**, *"COD orders start
     * as Unpaid. Payment becomes Paid only after actual cash collection is verified. Do not credit
     * a merchant wallet at order creation"* -- and credited a referrer **25.00** for cash that had
     * not arrived and need never arrive. The same held for an unverified gateway capture.
     *
     * WHY THE FIX IS A SECOND HOOK AND NOT JUST A REFUSAL. `ReferralRewards::grant()` now refuses
     * an unsettled order, and that alone would have DELETED the referral reward for every COD
     * shopper in the product -- closure by removing functionality, which the owner's standing frame
     * forbids. So the reward moves to the event that means the money arrived, which is exactly
     * where `D-06` already put the merchant's own wallet credit: this method sits beside
     * `OrderFinancialService::syncFromOrder()` in the same `payment_status` branch.
     *
     * THE OBSERVER REALLY SEES EVERY TRANSITION, measured rather than assumed, because a mass
     * update fires no Eloquent event: every write of `payment_status` under `app/` is
     * `$order->payment_status = …` on a model, and `Order::where()->update()` and
     * `DB::table('orders')->update()` touch the column nowhere. The CLAIM is what this hook depends
     * on, and it is asserted rather than stated:
     * `ReferralCheckoutPaymentPredicateTest::test_no_builder_update_writes_the_order_payment_status`
     * -- with a detector that is itself driven against four builder shapes it must catch and four
     * it must not, because the first version of that census was line-keyed and blind to multi-line
     * payloads, i.e. to the very shape it hunted.
     *
     * **THE SITE COUNT THAT STOOD HERE IS GONE DELIBERATELY, AND IT WAS NOT ONE COPY** (`GAP-1147`).
     * This paragraph said *"a census of every `payment_status` write under `app/` returns 63 sites"*
     * and nothing asserted 63 -- and sweeping it found the same unchecked number in four more
     * places: `ReferralRewards`' `SETTLED_PAYMENT_STATUSES` docblock, two referral test file
     * docblocks, and §1 of `PHASE-05-J37-REVIEW-DISPOSITIONS.md`. Five live statements, none
     * checked by anything. CLAUDE.md §4 is explicit that a duplicated figure is only safe if
     * something checks it, and the eleven stale model-caching docblocks are what that rule was
     * written from; this family had simply not been swept yet.
     *
     * THE BUYER COMES FROM THE ORDER'S OWN `customer_id`, WITHIN THE ORDER'S OWN STORE, and never
     * from a session: this runs on a merchant's status change, a courier webhook and a console
     * command, where `auth('customers')` is null and the shopper who placed the order is the one
     * whose referral code matters. `customer_id = 0` is every unattributed order a store ever took
     * (`Customer::ownStoreOrders()`'s docblock records it), so it resolves nobody and rewards
     * nobody. `Customer` is in `scoped_models` but `StoreScope::resolveTenant()` reads the DEFAULT
     * guard, so the store is STATED here rather than left to a scope that resolves nothing on this
     * path -- and `withoutGlobalScope(StoreScope::class)` keeps `SoftDeletingScope`, so an archived
     * shopper is not a buyer.
     *
     * IT CANNOT FAIL THE SAVE. `grantFor()` swallows and reports everything, for the reason the
     * methods above record.
     */
    private function grantReferralRewardIfPaid(Order $order): void
    {
        if (! \App\Support\Referrals\ReferralRewards::paymentHasSettled(
            $order->getAttributes()['payment_status'] ?? null
        )) {
            return;
        }

        $storeId = (int) ($order->getAttributes()['store_id'] ?? 0);
        $customerId = (int) ($order->getAttributes()['customer_id'] ?? 0);

        if ($storeId <= 0 || $customerId <= 0) {
            return;
        }

        $buyer = \App\Models\Customer::withoutGlobalScope(\App\Scopes\StoreScope::class)
            ->where('store_id', $storeId)
            ->whereKey($customerId)
            ->first();

        if ($buyer === null) {
            return;
        }

        /*
         * AFTER THE COMMIT, because the limit is per shopper. The merchant app marks an order as paid inside a
         * transaction, and a transaction does not see what others saved after it began: two orders of one shopper,
         * marked as paid at the same moment, both found "nothing rewarded yet" and paid two commissions.
         */
        \Illuminate\Support\Facades\DB::afterCommit(
            fn () => \App\Support\Referrals\ReferralRewards::grantFor($order, $buyer)
        );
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
        if ($this->reverseOnAnApprovedReturn($order)) {
            return;
        }

        if ($this->reverseOnALineLevelReturn($order)) {
            return;
        }

        if (! $order->wasChanged('delivered_status')) {
            return;
        }

        $state = \App\Support\Orders\FulfilmentStateMachine::stateOf(
            $order->getAttributes()['delivered_status'] ?? null
        );

        if ($state === null || ! in_array($state, \App\Support\Orders\FulfilmentStateMachine::TERMINAL, true)) {
            return;
        }

        $cause = $state === \App\Support\Orders\FulfilmentStateMachine::STATE_CANCELLED
            ? 'cancelled'
            : 'returned';

        \App\Support\Referrals\ReferralRewards::reverseFor($order, $cause);

        /*
         * `MKT-006` — AND THE SHOPPER'S REWARD POINTS GO BACK WITH THE REFERRER'S COMMISSION.
         *
         * The requirement is «عكس المكافآت عند الإلغاء والاسترداد» — reverse rewardS, plural: the
         * referral commission above was one of two, and the reward points were the other. Same
         * trigger, same cause string, same order object, so the two limbs of one requirement cannot
         * come to disagree about which order was undone or why.
         *
         * NOT INSIDE THE REFERRAL CALL AND NOT BEHIND ITS RETURN VALUE: an order can carry points
         * with no referral and a referral with no points, and the substrates are independent
         * (`affiliate_transactions` against `reward_club_points`). It cannot throw and it cannot
         * double-debit — see {@see \App\Support\Loyalty\RewardPointReversal}.
         */
        \App\Support\Loyalty\RewardPointReversal::reverseFor($order, $cause);
    }

    /**
     * `CUST-005` — A REVIEW MUST NOT GO ON CLAIMING A PURCHASE THE SHOP ITSELF UNDID.
     * =============================================================================================
     *
     * `testimonials.verified_purchase` was written at review creation by two storefront doors and
     * **cleared by nothing**, which `PHASE-03-BLOCKED-DISPOSITIONS.md` records against `CUST-005`
     * in terms: *"the record is point-in-time with no reversal, so a later cancellation does not
     * withdraw the badge — named, not assumed safe"*. So a shopper bought, reviewed, cancelled, and
     * the review kept «شراء موثّق» for ever.
     *
     * WHY AN OBSERVER LIMB AND NOT A LINE IN EACH DOOR, which is the same argument this file
     * already makes for the referral reversal above. `delivered_status = 2` is written by
     * `Order::order_status_change()` — five doors share it, the vendored `LotteryPrizes` one
     * included, which cannot be edited at all — AND by direct writers that bypass it, which is why
     * `Api\DashboardController` carries its own `OrderEntitlementReversal` call. A control that
     * must be remembered at every branch is one that will be missed at one.
     *
     * IT READS THE SAME TERMINAL SET THE REVERSAL ABOVE DOES.
     * `FulfilmentStateMachine::TERMINAL` is `[cancelled, return]` = `[2, 3]`, which is
     * `VerifiedPurchase::WITHDRAWN_FULFILMENT_STATUSES` by the same two integers — the two
     * constants agree today and a disagreement would be a real question, so the state machine's is
     * used here (it is the vocabulary this file already speaks) and the predicate's own is what
     * actually decides the answer inside `VerifiedPurchase`.
     *
     * NO BOOLEAN AND NO EARLY RETURN FOR THE CALLER. Unlike the referral limbs, this one cannot
     * double-count: {@see \App\Support\Commerce\VerifiedPurchaseReversal} re-asks the predicate and
     * writes the answer, so running it twice on one save produces the same row and no second
     * effect. It therefore sits beside the referral call rather than inside its `if`/`return`
     * chain, where a `return` taken for the referral's reasons would have silently skipped it.
     *
     * THE LINE-LEVEL RETURN AND THE `return_status`-ONLY APPROVAL ARE DELIBERATELY NOT CAUSES
     * HERE; the reversal class's docblock carries the measurement and the argument.
     */
    private function withdrawVerifiedPurchaseIfSettled(Order $order): void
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

        \App\Support\Commerce\VerifiedPurchaseReversal::reassessForOrder($order);
    }

    /**
     * `MKT-006` — THE MERCHANT'S RETURN APPROVAL, WHICH THE `delivered_status` HOOK NEVER REACHED.
     * =============================================================================================
     *
     * THE DEFECT, found by an independent review. The method above requires
     * `wasChanged('delivered_status')`, and the docblock above it claimed *"`STATE_RETURN` is the
     * refund route"* -- true only of `Order::order_status_change()`'s `return` arm, which is the
     * one the tests drove. `OrderController::order_return_request()` is the merchant's actual
     * return approval: it restocks the lines through `restoreReturnedStock()` and writes
     * `return_price = final_price` and `return_status`, inside one transaction, and **never touches
     * `delivered_status`**. `FulfilmentStateMachine::TERMINAL`'s own docblock says exactly that --
     * *"`return_status` still moves 1 -> 2 (approved) or 1 -> 3 (rejected) through
     * `OrderController::order_return_request()`, which does not come through here"*. So a shopper
     * who returned goods and was refunded through the route merchants use kept their referrer's
     * commission.
     *
     * `return_status` AND NOT `return_price`, AND THE DIFFERENCE IS A WRONG REVERSAL.
     * `Order::performProductReturn()`'s docblock records that `order_return_request()` writes
     * `return_price = final_price` **on approve AND on reject**, without reducing `final_price`. So
     * keying on the money column would take a commission back for a return the merchant REFUSED,
     * while the shopper keeps the goods and the merchant keeps the money.
     * `ReferralReversalReachesTheRefundRoutesTest` asserts that premise rather than quoting it, and
     * drives the rejection as a control.
     *
     * `2` IS READ FROM THE PRODUCT'S OWN VOCABULARY, not restated: `Order`'s status-word chain is
     * `return_status == 1` "Return request processing", `== 2` "Return", `== 3` "Return cancelled",
     * so 2 is the approval and the other two move nothing.
     *
     * IT RETURNS A BOOLEAN SO THE CALLER CAN STOP. One save can move both columns, and the two
     * reversals would be the same reversal -- idempotent either way, but reporting a cancellation
     * where a return happened would put the wrong `reason` in the trail.
     */
    private function reverseOnAnApprovedReturn(Order $order): bool
    {
        if (! $order->wasChanged('return_status')) {
            return false;
        }

        if ((int) ($order->getAttributes()['return_status'] ?? 0) !== self::RETURN_APPROVED) {
            return false;
        }

        \App\Support\Referrals\ReferralRewards::reverseFor($order, 'returned');

        /* `MKT-006` — the reward points too; see the limb above for why it sits beside this call. */
        \App\Support\Loyalty\RewardPointReversal::reverseFor($order, 'returned');

        return true;
    }

    /**
     * `MKT-006` — THE **LINE-LEVEL** RETURN, WHICH IS THE ONE THAT MOVES THE MONEY.
     * =============================================================================================
     *
     * THE DEFECT, found by an independent review of the two hooks above. There were exactly three
     * reversal call sites in `app/` and every one keyed on a column `Order::product_return()` does
     * not write: `delivered_status`, `return_status`, `order_refunds.refund_status`.
     * `Order::performProductReturn()`'s final write is a transaction over `product_json`,
     * `return_price`, `final_price` and `save()` — `return_status` appears in it **zero** times and
     * `delivered_status` only as the `!= 1` precondition, measured with the tokeniser by
     * `ReferralReversalCoversTheLineReturnAndTheUnsettledPaymentTest`. So the goods went back on
     * the shelf, `orders.final_price` fell to as little as zero, and the full commission —
     * computed from the PRE-RETURN `final_price` recorded in `affiliate_transactions` — stayed on
     * the referrer's balance and was payable through the vendored payout screen.
     *
     * THE ASYMMETRY WAS WRITTEN DOWN IN THE REMEDIATION'S OWN TEXT, which is what makes it worth
     * recording rather than just fixing. `ReferralRewards::grant()`'s settled-order guard says of
     * `SettledOrderRule` that it *"covers both readings of 'returned' for free: `delivered_status`
     * in {2, 3} AND `return_price > 0`, the LINE-level return that leaves `delivered_status` at 1
     * and is the one that moves the money."* The GRANT covered both readings; the REVERSAL covered
     * one. This limb is the other, and it reads the same column the shared predicate does.
     *
     * REACHABLE BY THE OWNING SHOPPER with the token self-registration mints —
     * `POST api/{slug}/product-return`, whose `GAP-277` docblock records that the buyer's own
     * return journey is deliberately open there — and by a `Manage Order` holder and the operator
     * on the same route.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * TWO THINGS THIS LIMB REFUSES, AND EACH IS A DEFECT IT WOULD OTHERWISE CREATE
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * 1. **A SAVE THAT ALSO MOVED `return_status` IS NOT THIS LIMB'S.**
     *    `OrderController::order_return_request()` writes `return_price = final_price` on approve
     *    **AND on reject**, both in ONE save together with `return_status` — measured from the
     *    Eloquent event, not quoted. A limb keyed on `return_price` alone would therefore take a
     *    commission back for a return the merchant REFUSED, while the shopper keeps the goods and
     *    the merchant keeps the money. That is exactly the defect {@see self::reverseOnAnApprovedReturn()}
     *    exists to avoid, and its own docblock already names this column as the wrong key. Handing
     *    the whole approve/reject decision to the limb that owns it is the only form that keeps one
     *    answer: it returns `false` here rather than reversing, so an `order_status_change()`
     *    `return` arm — which moves `return_status` AND `delivered_status` in one save — still
     *    falls through to the `delivered_status` limb and reverses there, as it always has.
     *
     * 2. **THE TRANSITION INTO A RETURN, NOT ANY MOVEMENT OF THE COLUMN**, and the case that makes
     *    this load-bearing is the REFUSED return rather than a second real one. A rejection leaves
     *    a POSITIVE `return_price` with the commission correctly intact and no reversal behind it,
     *    so a LATER save that moved the column again — on a row in exactly that state — would take
     *    the commission back for a return the merchant declined, and `reverse()`'s own idempotence
     *    could not mask it because nothing had been reversed yet. Keying on the transition (the
     *    original was not a return, the new value is) closes that, and it is the same shape as the
     *    unpaid limb below for the same reason.
     *
     *    THE THIRD WRITER OF THE COLUMN IS WHY THIS IS NOT MERELY THEORETICAL, AND ITS REACH IS
     *    STATED NARROWLY RATHER THAN OVERSOLD. A census of `return_price` across `app/` with
     *    comments stripped finds three writers: this method's two siblings and
     *    `StoreCurrencyConversionService`, which rewrites `$order->return_price` for every order of
     *    a store when a merchant changes currency, with no `return_status` anywhere near the save.
     *    **Measured: that writer cannot reach the hazard today**, because its own query selects
     *    `payment_type = 'cod'` AND `delivered_status = 0`, and a line return requires
     *    `delivered_status == 1` — so every order it touches carries `return_price` 0.00 and
     *    converting zero changes nothing (`orders.return_price` is cast `float`, so `wasChanged`
     *    is false). It is named because it is the shape a future writer will have, not because it
     *    is a live trigger.
     *
     * `> 0` IS `SettledOrderRule`'s OWN READING and not a new one: a NEGATIVE `return_price` is not
     * a return (`GAP-261` records that such rows exist and that reading one as a return would
     * settle an order on the strength of a defect), and a line whose whole value a flat coupon
     * absorbs writes `0.00` through `performProductReturn()`'s own floor — which leaves
     * `final_price` unchanged, so nothing was returned in the sense that moves money. The two
     * answers agree because they read the same column the same way.
     *
     * `getRawOriginal()` AND NOT `getOriginal()`, for the reason {@see self::created()} records
     * having hit for real: Eloquent's accessor pipeline falls through to the RELATIONSHIP resolver
     * for a name that is not a loaded column and throws `LogicException`, which `??` cannot
     * suppress. The raw bag is `Arr::get` over the original attributes and has no such fallback.
     * Both readings are asserted to agree inside the observer, so the choice cannot silently become
     * load-bearing in the other direction.
     *
     * IT CANNOT FAIL THE RETURN. `reverseFor()` swallows and reports everything, and this runs
     * inside `Order::product_return()`'s own transaction — so the reversal's boundary is a
     * savepoint there, which is the nesting {@see \App\Support\Referrals\ReferralRewards::reverse()}
     * is written for.
     */
    private function reverseOnALineLevelReturn(Order $order): bool
    {
        if ($order->wasChanged('return_status')) {
            return false;
        }

        if (! $order->wasChanged('return_price')) {
            return false;
        }

        if (! $this->isAReturn($order->getAttributes()['return_price'] ?? null)) {
            return false;
        }

        if ($this->isAReturn($order->getRawOriginal('return_price'))) {
            return false;
        }

        \App\Support\Referrals\ReferralRewards::reverseFor($order, 'returned');

        /* `MKT-006` — the reward points too; see the limb above for why it sits beside this call. */
        \App\Support\Loyalty\RewardPointReversal::reverseFor($order, 'returned');

        return true;
    }

    /**
     * Does this `orders.return_price` value mean goods came back?
     *
     * ONE COPY, because the limb above asks it of two values and asking the same question two ways
     * is this codebase's own recorded defect class. The reading is `SettledOrderRule::isSettled()`'s
     * own second arm, which is why it is `is_numeric` AND `> 0` rather than a cast: a non-numeric
     * value is not a positive one, and a negative one is a `GAP-261` row rather than a return.
     *
     * @param  mixed  $returnPrice  the column as the attribute bag holds it — free of casts, so a
     *                              raw engine string reaches here unchanged
     */
    private function isAReturn($returnPrice): bool
    {
        return is_numeric($returnPrice) && (float) $returnPrice > 0;
    }

    /**
     * `MKT-006` — THE ORDER STOPPED BEING PAID, AND NOTHING TOOK THE COMMISSION BACK.
     * =============================================================================================
     *
     * THE DEFECT, found by an independent review of the `J37` remediation. `OrderFinancialService`
     * has BOTH arms — `markFinancialAsPaid()` and `markFinancialAsUnpaid()` — so the MERCHANT's own
     * wallet credit is walked back when an order stops being paid. The referral path had only the
     * first shape: {@see self::updated()} granted after `wasChanged('payment_status')` and nothing
     * reversed. `ReferralRewards::grant()`'s `$already` predicate means a re-`Paid` cannot
     * re-grant, so the asymmetry was one-way — **granted once, never taken back.**
     *
     * THIS IS THE COST OF MOVING THE EARN ONTO THE PAYMENT TRANSITION, not an inherited defect. The
     * old code granted at order creation, where there was no transition to reverse; `GAP-1140` put
     * the grant on the one event that means the money arrived and left the opposite event
     * unhandled.
     *
     * REACHABLE BY A `Manage Order` HOLDER OR THE OPERATOR, in two requests on the door merchants
     * already use: `OrderController::order_payment_status()` (and its admin-API twin
     * `Api\DashboardController::updateStatus()`), whose vocabulary is exactly `['Paid','Unpaid']`.
     * Mark a cash-on-delivery order Paid — the commission is credited; the cash turns out never to
     * have been collected, set it back to Unpaid — `markFinancialAsUnpaid()` walks the merchant's
     * credit back and the referrer keeps the money. The abusive reading is the same two requests
     * with a referrer account the actor controls: registration is open, `customers.email` is unique
     * per store only, and the self-referral check compares the BUYER ROW's own `affiliate_code`,
     * which is row identity rather than person identity.
     *
     * NOT REACHABLE BY THE ASSIGNED COURIER, measured rather than assumed, so the case is not
     * re-raised: `Api\DashboardController::statusChange()` writes `delivered_status` only, and
     * `updateStatus()` requires `$actor instanceof \App\Models\User` plus
     * `Gate::allows('updateStatus', $order)`.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * IT IS THE TRANSITION OUT OF SETTLED, AND BOTH ENDS READ THE SAME PREDICATE
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * `ReferralRewards::paymentHasSettled()` is the project's one answer to *"has the money for this
     * order arrived?"*, held in agreement with `OrderFinancialService::normalizePaymentStatus()` by
     * a test rather than by hope. Asking it of the ORIGINAL and of the NEW value is what makes this
     * a transition rather than a state: `Paid -> Completed` is two settled spellings and must move
     * nothing, and a `Pending -> Unpaid` correction on an order that never earned anything must
     * move nothing either. Keying on `wasChanged('payment_status')` alone would reverse on both.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * WHAT THIS DECIDES AND DOES NOT DECIDE — THE OWNER QUESTION `J382`
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * A `Paid -> Unpaid -> Paid` sequence now reverses and does **not** re-grant, because `$already`
     * keys on the `affiliate_transactions` row and `MKT-005`'s «سجل حركات» deliberately keeps a
     * reversed row rather than deleting it. So a merchant who corrects a mis-click costs the
     * referrer their commission permanently. That is a monetary policy the recovered plan does not
     * give — it names the mechanism and leaves every value open — and `J37` says *"Do not invent
     * monetary reward policies."*, so it is lodged as `J382` with the measurement rather than
     * decided here.
     *
     * **THE OTHER READING WAS BUILT AND REFUSED, AND THE REASON IS THE POINT.** Keying `$already` on
     * *"a grant exists that has not been reversed"* keeps that sequence paying and looks strictly
     * better — and it opens a NEW money-out door one case along: `SettledOrderRule` reads
     * `delivered_status` and `return_price`, and a REFUNDED order moves NEITHER (the settlement in
     * `OrderRefundController` writes `product_price` and `final_price`), so a refunded order later
     * marked Paid would re-grant a commission on money that had already gone back. Creating this
     * file's own defect class inside the fix for it is not a trade worth making, so the conservative
     * direction is taken: paying too rarely can be corrected by a decision, paying too often is
     * money already gone — the same asymmetry `J380` records one question along.
     *
     * IT RETURNS A BOOLEAN SO THE CALLER CAN STOP. The grant immediately below cannot fire on an
     * unsettled order anyway, so the stop is readability rather than a control — stated so nobody
     * later reads it as one.
     *
     * IT CANNOT FAIL THE SAVE. `reverseFor()` swallows and reports everything it throws.
     */
    private function reverseReferralRewardIfNoLongerPaid(Order $order): bool
    {
        /*
         * THE CLASS IS NAMED IN FULL AT EACH CALL AND NOT HELD IN A VARIABLE, which is not style.
         * `grep -rn 'ReferralRewards::' app/` is how the independent review enumerated the reversal
         * call sites in the first place — and a variable-class static call (`$rewards::reverseFor`)
         * is invisible to it, so the next reviewer counting the triggers would have found three
         * where there are five. A spelling that hides a money-path call site from the census that
         * exists to find them is the hazard CLAUDE.md records one level in.
         */
        if (! \App\Support\Referrals\ReferralRewards::paymentHasSettled($order->getRawOriginal('payment_status'))) {
            return false;
        }

        if (\App\Support\Referrals\ReferralRewards::paymentHasSettled($order->getAttributes()['payment_status'] ?? null)) {
            return false;
        }

        \App\Support\Referrals\ReferralRewards::reverseFor($order, 'unpaid');

        /* `MKT-006` — the reward points too; see the terminal-state limb for why it sits beside. */
        \App\Support\Loyalty\RewardPointReversal::reverseFor($order, 'unpaid');

        return true;
    }
}