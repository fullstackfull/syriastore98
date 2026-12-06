#!/usr/bin/env python3
"""
`MKT-006` / `D-L-MKT-006-1` / `D-L-MKT-006-2` -- DOES THE SUITE NOTICE?

«عكس المكافآت عند الإلغاء والاسترداد». The requirement's referral half shipped earlier; this is the
reward-point half, and every decision it took is mutated here.

TWO ENTRIES ARE WORTH MORE THAN THE REST. **3** removes the CLAMP, which is the decision §3d said
option A could not ship without: a shopper who already spent the points goes negative, and the
balance every spend path prices from is then a figure no screen is built to show. **4** keeps the
clamp and drops the SHORTFALL row, which is the half that makes clamping honest -- the leak becomes
an absence instead of a number, which is the whole objection to clamping.

**9 AND 10 ARE THE WIRING**, and they exist because a reversal service nothing calls reverses
nothing for any shopper. Each removes one trigger, and the two cannot cover for each other: a
refund settles with no fulfilment state moving.
"""
import sys, pathlib
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

SERVICE = 'app/Support/Loyalty/RewardPointReversal.php'
ORDER_OBSERVER = 'app/Observers/OrderObserver.php'
REFUND_OBSERVER = 'app/Observers/OrderRefundObserver.php'
POINT_OBSERVER = 'app/Observers/CustomerLoyaltyPointObserver.php'
TEST = 'tests/Feature/Loyalty/RewardPointReversalTest.php'

MUTATIONS = [
    Mutation(
        name='1. nothing is debited -- the defect MKT-006 names, restored',
        path=SERVICE,
        old="            $customer->setAttribute(LoyaltyBalance::COLUMN, $after);\n            $customer->save();",
        new="            $after = $before;",
        test_file=TEST,
        filter='test_a_cancelled_order_takes_its_reward_points_back',
    ),
    Mutation(
        name='2. the amount is invented rather than read from the award log',
        path=SERVICE,
        old="$awarded[$customerId] = ($awarded[$customerId] ?? 0.0) + (float) ($row->points ?? 0);",
        new="$awarded[$customerId] = ($awarded[$customerId] ?? 0.0) + 1.0;",
        test_file=TEST,
        filter='test_a_cancelled_order_takes_its_reward_points_back',
    ),
    Mutation(
        name='3. THE CLAMP IS REMOVED -- the shopper goes negative',
        path=SERVICE,
        old="$recovered = round(min($points, max($before, 0.0)), 2);",
        new="$recovered = round($points, 2);",
        test_file=TEST,
        filter='test_a_shopper_who_already_spent_the_points_is_clamped_at_zero_and_the_shortfall_is_recorded',
    ),
    Mutation(
        name='4. the clamp stays and the SHORTFALL row goes -- the leak becomes an absence',
        path=SERVICE,
        old="        if ($forgiven >= LoyaltyLedger::EPSILON) {\n            self::trail(self::SHORTFALL, $orderId, [",
        new="        if (false) {\n            self::trail(self::SHORTFALL, $orderId, [",
        test_file=TEST,
        filter='test_a_shopper_who_already_spent_the_points_is_clamped_at_zero_and_the_shortfall_is_recorded',
    ),
    Mutation(
        name='5. idempotence is dropped -- a cancellation then a refund debits twice',
        path=SERVICE,
        old="        if ($reversed) {\n            return 0.0;\n        }",
        new="        if (false) {\n            return 0.0;\n        }",
        test_file=TEST,
        filter='test_a_cancellation_and_a_refund_reverse_once',
    ),
    Mutation(
        name="6. the caller's store claim is trusted instead of compared",
        path=SERVICE,
        old="        if ($claimedStoreId !== 0 && $claimedStoreId !== $storeId) {\n            return 0.0;\n        }",
        new="        if (false) {\n            return 0.0;\n        }",
        test_file=TEST,
        filter='test_a_claim_naming_another_store_reverses_nothing',
    ),
    Mutation(
        name='7. a marker is written for a reversal that reversed nothing',
        path=SERVICE,
        old="        if ($details === []) {\n            /*",
        new="        if (false) {\n            /*",
        test_file=TEST,
        filter='test_an_order_with_no_award_leaves_the_balance_alone_and_writes_no_marker',
    ),
    Mutation(
        name='8. the ledger row stops naming the cause',
        path=POINT_OBSERVER,
        old="            reason: $note['reason'] ?? null,",
        new="            reason: null,",
        test_file=TEST,
        filter='test_the_ledger_row_says_why_the_balance_fell',
    ),
    Mutation(
        name='9. THE CANCELLATION TRIGGER IS UNWIRED',
        path=ORDER_OBSERVER,
        old="        \\App\\Support\\Loyalty\\RewardPointReversal::reverseFor($order, $cause);",
        new="        /* unwired by mutation */",
        test_file=TEST,
        filter='test_moving_an_order_to_cancelled_reverses_through_the_observer',
    ),
    Mutation(
        name='10. THE REFUND TRIGGER IS UNWIRED',
        path=REFUND_OBSERVER,
        old="        \\App\\Support\\Loyalty\\RewardPointReversal::reverseForOrderId(\n            $orderId,\n            'refunded',\n            $storeId > 0 ? $storeId : null\n        );",
        new="        /* unwired by mutation */",
        test_file=TEST,
        filter='test_a_settled_refund_reverses_through_its_own_observer',
    ),
    Mutation(
        name='11. the substrate check is dropped -- a store without the module',
        path=SERVICE,
        old="        return Schema::hasTable('reward_club_points') && LoyaltyBalance::available();",
        new="        return true;",
        test_file=TEST,
        filter='test_without_the_substrate_it_refuses_quietly_rather_than_throwing',
    ),
    Mutation(
        name='12. the reversal is filed as a redemption -- "times points were spent" rises on a cancellation',
        path=SERVICE,
        old='                kind: LoyaltyLedger::REVERSE,',
        new='                kind: LoyaltyLedger::REDEEM,',
        test_file=TEST,
        filter='test_a_reversal_is_reported_as_a_reversal_and_not_as_a_spend',
    ),
    Mutation(
        name='13. the seventh figure stops counting, so a movement is unaccounted for',
        path='app/Support/Metrics/LoyaltyPointActivity.php',
        old="        $reversals = $this->logged($scope, $window)->where('kind', LoyaltyLedger::REVERSE)->count();",
        new='        $reversals = 0;',
        test_file=TEST,
        filter='test_a_reversal_is_reported_as_a_reversal_and_not_as_a_spend',
    ),
    Mutation(
        name='14. the sign check on the kind hint is dropped -- a writer can claim an award',
        path=POINT_OBSERVER,
        old='            if ($increase === ($delta > 0)) {',
        new='            if (true) {',
        test_file=TEST,
        filter='test_a_kind_hint_that_disagrees_with_the_movement_is_discarded',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
