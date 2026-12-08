<?php

namespace App\Observers;

use App\Http\Controllers\OrderRefundController;
use App\Models\OrderRefund;
use App\Support\Referrals\ReferralRewards;

/**
 * `MKT-006` / `J37` — «عكس المكافآت عند الإلغاء والاسترداد». THE REFUND CHAIN'S HALF.
 * =================================================================================================
 *
 * WHY THIS OBSERVER EXISTS AT ALL. `OrderObserver` reverses a referral commission when an order
 * becomes settled, and it could only see the columns on `orders`. An independent review measured
 * what the refund chain actually writes, and the answer is: not those.
 *
 * `delivered_status` occurs **ZERO** times in `OrderRefundController`, measured with comments
 * stripped by the tokenizer. The chain reached from the storefront's
 * `AccountProfileController::order_refund_request` moves `order_refunds.refund_status` through
 * `Processing -> Accept -> Refunded` and, on the `Refunded` transition, writes
 * `$order->final_price = max(0.0, $grandTotal)` -- it never assigns a fulfilment state. So the
 * reversal hooked on `delivered_status` could not fire for a refund that had actually been paid
 * out, and the shopper's referrer kept the commission. The review called this half *"probable, not
 * exhaustively verified"*; `ReferralReversalReachesTheRefundRoutesTest` asserts the zero in both
 * directions, so the claim cannot decay into prose.
 *
 * WHY AN OBSERVER AND NOT A LINE IN THE CONTROLLER, and this is not only a style preference. Two
 * reasons, in order of weight:
 *
 *   1. `RefundAmonut()` is ~700 lines with a restoration plan, stock gates, inspection verdicts and
 *      several write branches, and the same `refund_status` write also happens in
 *      `updateRefundStatus()`. A control that must be remembered at every branch is one that will
 *      be missed at one -- the argument `OrderObserver::bindPendingGatewayClaim()` already makes
 *      for the same reason.
 *   2. `OrderRefundController` and `RefundIntegrityService` are held by another workstream. A
 *      first-party observer on a first-party model touches neither file.
 *
 * `STATE_REFUNDED` IS THE ONLY STATE THAT MOVES MONEY, so it is the only one that may move a
 * commission. The controller's own `LEGAL_TRANSITIONS` makes it terminal; `Accept` means the
 * merchant agreed and has not paid, `Cancel` means they refused, `Processing` is the request as
 * raised. The constant is read FROM that controller rather than restated, so the two cannot drift.
 *
 * THE MODEL WRITE IS WHAT MAKES THIS REACHABLE. The controller writes
 * `$order_refund->update(['refund_status' => $targetStatus])`, a MODEL update, which fires the
 * Eloquent event this observer is registered for. A builder update would fire nothing and the
 * control would be silently dead, so that too is asserted as a premise rather than assumed.
 *
 * IT CANNOT FAIL THE REFUND. `reverseForOrderId()` swallows and reports everything it throws, for
 * the reason `OrderObserver`'s three methods all record: this runs inside a refund settlement, and
 * letting reward bookkeeping roll back a shopper's refund would be a far worse outcome than a
 * commission that stayed on a balance.
 *
 * IT IS A NO-OP FOR EVERY STORE THAT HAS NOT SWITCHED A REFERRAL PROGRAMME ON.
 * `affiliate_settings.is_enable` defaults to `0`, so no commission has ever been granted anywhere
 * in this deployment and `reverseForOrderId()` returns at its first two guards. What changes is
 * what happens to a commission granted AFTER a merchant configures a rule.
 *
 * WHAT IS DELIBERATELY NOT DECIDED HERE. A PARTIAL refund reverses the commission IN FULL, because
 * the referral log records one commission per order and `MKT-006` says *reverse rewards on
 * cancellation and refund* with no proportion anywhere in it. A pro-rata rule is a monetary policy
 * the recovered plan does not give and `J37` forbids inventing one, so it is lodged as the owner
 * question `J381` with the measurement beside it rather than chosen here. Full reversal is the
 * direction that asserts nothing against the platform, and it is what the `delivered_status = 3`
 * route has always done, so this is consistent with the existing rule rather than a new one.
 */
class OrderRefundObserver
{
    public function updated(OrderRefund $refund): void
    {
        if (! $refund->wasChanged('refund_status')) {
            return;
        }

        $attributes = $refund->getAttributes();

        if ((string) ($attributes['refund_status'] ?? '') !== OrderRefundController::STATE_REFUNDED) {
            return;
        }

        $orderId = (int) ($attributes['order_id'] ?? 0);

        if ($orderId <= 0) {
            return;
        }

        /*
         * THE REFUND ROW'S OWN STORE IS PASSED SO THE REVERSAL CAN REFUSE A DISAGREEMENT.
         *
         * `order_refunds.order_id` CARRIES A FOREIGN KEY AND THAT IS NOT THE SAME CHECK. This
         * comment said the column was *"a bare integer with no foreign key"*; the type is right and
         * the constraint claim was wrong, measured off `sqlite_master` in this suite --
         * `foreign key("order_id") references "orders"("id") on delete cascade`, with `PRAGMA
         * foreign_keys` at `1`. **It changes nothing here**, which is the point worth keeping: the
         * constraint guarantees the order EXISTS and says nothing about WHICH STORE owns it, so a
         * refund row filed under one store naming another store's real order satisfies it
         * completely. (It is also measured on SQLite and unverified on production MySQL, where
         * `CLAUDE.md`'s standing rule is that the migrations are not the schema.)
         *
         * `OrderRefund` is in `scoped_models` while `StoreScope::resolveTenant()` reads the DEFAULT
         * guard -- so on a
         * merchant panel request a tenant resolves, but on a console path or a storefront one it
         * does not and `null_tenant => 'open'` adds no predicate at all. A refund row filed under
         * one store that names another store's order would otherwise aim this reversal at that
         * other tenant's referrer. `reverseForOrderId()` re-reads the order's own store and
         * refuses when the two disagree, which is the rule applied rather than assumed.
         *
         * `getAttributes()` AND NOT `$refund->store_id`: Eloquent's accessor falls through to the
         * RELATIONSHIP resolver for a name that is not a loaded column and throws
         * `LogicException`, which `??` does not suppress -- the hazard `OrderObserver::created()`
         * records having hit for real inside its own catch block.
         *
         * A ROW WITH NO STORE PASSES `null` RATHER THAN BEING REFUSED, and that is a degradation
         * path rather than dead code -- measured rather than assumed. `order_refunds.store_id` is
         * `nullable()` in its migration, and the ONE writer in `app/`
         * (`AccountProfileController::order_refund_request`) always sets it -- so a null means a row
         * written before that line existed, or by a vendored writer. For such a row the reversal
         * takes the store from the `orders` row alone, which is the original guarantee: correct,
         * just without the extra cross-check. REFUSING instead would leave an old order's
         * commission on a balance for ever, which is a worse answer than a reversal with one fewer
         * check -- and the write that reaches here is store-scoped at its own door anyway
         * (`OrderRefundController::findRefundInCurrentStore()`).
         */
        $storeId = (int) ($attributes['store_id'] ?? 0);

        ReferralRewards::reverseForOrderId($orderId, 'refunded', $storeId > 0 ? $storeId : null);

        /*
         * `MKT-006` — THE REWARD POINTS, ON THE SAME REFUND AND FROM THE SAME TWO LOCAL VALUES.
         *
         * «عكس المكافآت عند الإلغاء والاسترداد» names cancellation AND refund, and a refund settles
         * without any fulfilment state moving — this observer's own docblock measures
         * `delivered_status` as occurring ZERO times in `OrderRefundController` — so the limbs on
         * `OrderObserver` cannot see it. Read off `$orderId` and `$storeId` exactly as the referral
         * reversal and the badge withdrawal are, so all three answer about one order and one store.
         *
         * `null` for a row with no store is the documented degradation above, not an oversight: the
         * reversal then takes the store from the `orders` row alone, which is correct with one
         * fewer cross-check. It cannot fail the refund.
         */
        \App\Support\Loyalty\RewardPointReversal::reverseForOrderId(
            $orderId,
            'refunded',
            $storeId > 0 ? $storeId : null
        );

        /*
         * `CUST-005` — AND THE REVIEW'S VERIFIED-PURCHASE BADGE GOES WITH THE MONEY.
         *
         * `testimonials.verified_purchase` was written once at review creation and cleared by
         * nothing, so a refunded purchase went on being advertised as verified for ever
         * (`PHASE-03-BLOCKED-DISPOSITIONS.md`: *"point-in-time with no reversal … named, not
         * assumed safe"*).
         *
         * IT BELONGS HERE RATHER THAN ON `delivered_status`, AND THIS OBSERVER'S OWN DOCBLOCK IS
         * THE EVIDENCE: `delivered_status` occurs **zero** times in `OrderRefundController`,
         * measured with the tokeniser. A refund settles without any fulfilment state moving, so
         * the limb on `OrderObserver` cannot see it.
         *
         * SAME GUARDS, SAME REASONS, read off the same local variables so the two reversals cannot
         * come to disagree about which order or which store this refund is: `STATE_REFUNDED` only
         * (the one state that moves money), the order id from the row, and the row's own store
         * passed for the cross-check — `null` when it has none, which is the documented
         * degradation above and not an oversight.
         *
         * IT CANNOT FAIL THE REFUND: `reassessForOrderId()` catches and reports everything, for
         * the reason this class's docblock already gives for `reverseForOrderId()`.
         */
        \App\Support\Commerce\VerifiedPurchaseReversal::reassessForOrderId(
            $orderId,
            $storeId > 0 ? $storeId : null
        );

        /*
         * `MKT-006` / `MKT-005` — AND THE LOYALTY POINTS GO WITH THE MONEY TOO.
         *
         * THE THIRD LIMB, AND THE ONE THE EXISTING REVERSALS WERE STRUCTURALLY BLIND TO.
         * `OrderObserver` reverses first-party loyalty points in two places and both read a column
         * on `orders`: `reverseLoyaltyPointsIfNoLongerFulfilled()` gates on
         * `wasChanged('delivered_status')`, and `reverseLoyaltyPointsIfNoLongerPaid()` runs in the
         * limb that reads `payment_status`. **The refund chain writes NEITHER** -- both occur ZERO
         * times in `OrderRefundController`, measured with comments stripped by the tokeniser, the
         * same measurement this class's docblock already records for `delivered_status` and which
         * `LoyaltyReversalReachesTheRefundChainTest` asserts for both columns in two independent
         * ways (over the source, and over the `orders` row after a real settlement).
         *
         * So a shopper refunded in full kept the points that order earned and could spend them on
         * the next order: the merchant paid the money back and paid the reward as well. That is the
         * same defect in points that the referral reversal above closed in money, which is
         * `OrderObserver::reverseLoyaltyPointsIfNoLongerFulfilled()`'s own argument for existing.
         *
         * SAME GUARDS, SAME LOCALS, SAME REASONS as the two reversals above: `STATE_REFUNDED` only,
         * the order id read once from the refund row, and the row's own store passed for the
         * cross-check -- `null` when it has none, which is the documented degradation above. The
         * three cannot come to disagree about which order or which store a refund is because they
         * read the same two variables.
         *
         * THE SHOPPER IS NOT PASSED. `reverseForOrderId()` derives the store AND the customer from
         * the `orders` row, so this observer cannot aim a debit at a balance by naming it; the
         * method's own docblock carries the reason, and the review finding behind it.
         *
         * IN FULL FOR A PARTIAL REFUND, for the reason this class's docblock already gives for the
         * commission: `MKT-006` carries no proportion, `J37` forbids inventing a monetary one, and
         * pro-rata is lodged as the owner question `J381`. Points are one ledger entry per order
         * exactly as a commission is one log row per order, so the same answer applies -- and the
         * two programmes disagreeing about what one refund means would be worse than either answer.
         *
         * IT CANNOT FAIL THE REFUND: `reverseForOrderId()` catches and reports everything, and the
         * reversal it delegates to clamps at the balance so a shopper who has already spent the
         * points is not driven into a debt nothing can collect.
         */
        \App\Support\Loyalty\LoyaltyProgramme::reverseForOrderId(
            $orderId,
            'This order was refunded',
            $storeId > 0 ? $storeId : null
        );
    }
}
