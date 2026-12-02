#!/usr/bin/env python3
r"""
`MKT-005` / `MKT-006` / `J37` — MUTATIONS FOR THE REFERRAL REWARD AND ITS REVERSAL.

The owner refused an indefinite referral deferral and ordered the original scope built, with the
reward rules recovered from the plan first and no monetary policy invented. This group attacks the
result. Every mutation moves MONEY, which is why the group exists at all: the brief's standing rule
is to mutation-prove anything that computes a reward.

  THE REWARD RULE IS THE MERCHANT'S, AND THE SHIPPED STATE REWARDS NOBODY
   1. a missing `affiliate_settings` row is read as a rule, so a percentage arrives from nowhere
   2. `is_enable` is ignored, so a merchant who configured a rule and left it off has one
   3. a zero or negative percentage is accepted -- a credit of nothing, or a DEBIT for introducing
      a customer

  TENANCY -- the two cross-tenant defects this slice was written to close
   4. the referrer's store predicate is dropped, which is defect 1: a six-digit code belonging to
      another merchant's shopper is honoured and that other tenant's customer is credited
   5. the buyer's and the order's stores are no longer compared, so an order from another store
      credits this store's referrer
   6. the "already rewarded" question drops its store predicate

  THE ARITHMETIC AND THE IDEMPOTENCE
   7. "already rewarded" is asked per BUYER rather than per ORDER, which is defect 2: the second
      referred order a shopper places pays nothing
   8. the same order can be rewarded twice
   9. self-referral is permitted, which is defect 4
  10. the commission is a percentage of nothing -- `final_price` is not read
  11. the balance is written with a read-modify-write, which is defect 3. SEE THE NOTE BELOW: this
      one is about the CACHE, not about concurrency, because a test cannot race
  12. the money column is written with `DB::table()` instead of Eloquent, so a `Cachable` read
      serves the pre-write balance

  `MKT-006` -- THE REVERSAL
  13. the reversal is idempotent no longer, so a cancellation and a refund debit twice
  14. the reversal deletes the log row, so «سجل حركات» cannot say the commission existed
  15. the clamp is removed with the policy unset, so a balance goes negative with nothing
      authorising it
  16. the shortfall is not recorded, so the money the policy gap costs is forgiven in silence
  17. a missing referrer records nothing
  18. the observer reverses on EVERY status change, so shipping an order debits the referrer
  19. the observer reverses on nothing, so the mechanism is a safety net in the cupboard

ONE DECLARED SURVIVOR -- 11 -- AND THE MEASUREMENT IS THE USEFUL PART, because the first version of
this file predicted it would be caught and was wrong. The defect in the vendored writer is a LOST
UPDATE: `SET col = col + x` is one atomic statement and a read-modify-write is two, so two
concurrent confirmations of different orders can each read the same balance and the second write
discards the first. **A single-process PHPUnit test cannot produce that**, and the prediction that a
stale `Cachable` instance would make it visible sequentially is FALSE -- measured: the mutation
re-reads the customer and `save()` flushes, so two sequential credits give the right answer either
way. So `increment()` is still correct and still preferred, and the reason is stated as an argument
about atomicity rather than as a measurement. The harness checks the equivalence in both directions:
if it ever becomes catchable, the run FAILS and sends a reader to this paragraph.

TWO FURTHER SURVIVORS WERE REAL AND WERE CLOSED WITH A CASE EACH, and the second is worth reading:
  - 6 passed because every fixture had one store and globally unique order ids;
    `test_another_stores_log_row_does_not_block_this_reward` inserts another tenant's log row
    carrying the same `order_id`, which is the shape a predicate-less question really meets.
  - 13 passed because **the clamp masks the missing idempotence.** With the negative-balance policy
    unset, a second reversal finds a zero balance, recovers `min(25, 0) = 0` and returns `0.0` --
    so the return value AND the balance are both satisfied while the guard is gone. What a second
    pass does do is write a second trail entry and a bogus SHORTFALL for the whole commission, which
    would read as money the platform had failed to recover when it had. The case now asserts the
    TRAIL, and a companion case drives the policy-on path where the balance itself is the evidence.

A `!!` line means the run proved nothing (anchor missed, or the filter matched no test) and is
counted as a survivor, per `mutate.py`'s own three-ways-a-run-lies guard.

Run: `python3 tests/Support/bin/mutate-j37-referral-rewards.py` from the repository root.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

SVC = 'app/Support/Referrals/ReferralRewards.php'
OBS = 'app/Observers/OrderObserver.php'
TEST = 'tests/Feature/Marketing/ReferralRewardsTest.php'

MUTATIONS = [
    # ---- THE REWARD RULE --------------------------------------------------------------------
    Mutation(
        name='1. a missing settings row is read as a rule',
        path=SVC,
        old="""        if ($row === null) {
            return null;
        }

        $percentage = (float) ($row->percentage ?? 0);""",
        new="""        if ($row === null) {
            $row = (object) ['percentage' => 10, 'minimum_threshold_amount' => 0];
        }

        $percentage = (float) ($row->percentage ?? 0);""",
        test_file=TEST,
        filter='test_nothing_is_rewarded_until_a_merchant_configures_a_rule',
    ),
    Mutation(
        name='2. is_enable is ignored',
        path=SVC,
        old="            ->where('is_enable', 1)\n",
        new="",
        test_file=TEST,
        filter='test_a_disabled_rule_is_no_rule',
    ),
    Mutation(
        name='3. a zero or negative percentage is accepted',
        path=SVC,
        old='        if ($percentage <= 0) {\n            return null;\n        }',
        new='        if (false) {\n            return null;\n        }',
        test_file=TEST,
        filter='test_a_zero_or_negative_percentage_is_no_rule',
    ),

    # ---- TENANCY ----------------------------------------------------------------------------
    Mutation(
        name="4. the referrer's store predicate is dropped (defect 1)",
        path=SVC,
        old="        return Customer::withoutGlobalScopes()\n            ->where('store_id', $storeId)\n            ->where('affiliate_code', $code)",
        new="        return Customer::withoutGlobalScopes()\n            ->where('affiliate_code', $code)",
        test_file=TEST,
        filter='test_a_referrer_in_another_store_is_never_credited',
    ),
    Mutation(
        name="5. the buyer's and the order's stores are no longer compared",
        path=SVC,
        old='        if ($storeId <= 0 || $orderStoreId <= 0 || $storeId !== $orderStoreId) {',
        new='        if ($storeId <= 0) {',
        test_file=TEST,
        filter='test_an_order_from_another_store_rewards_nobody',
    ),
    Mutation(
        name='6. the already-rewarded question drops its store predicate',
        path=SVC,
        old="        $already = DB::table('affiliate_transactions')\n            ->where('store_id', $storeId)\n            ->where('order_id', $orderId)",
        new="        $already = DB::table('affiliate_transactions')\n            ->where('order_id', $orderId)",
        test_file=TEST,
        filter='test_another_stores_log_row_does_not_block_this_reward',
    ),

    # ---- ARITHMETIC AND IDEMPOTENCE ---------------------------------------------------------
    Mutation(
        name='7. already-rewarded is asked per BUYER (defect 2)',
        path=SVC,
        old="            ->where('order_id', $orderId)\n            ->exists();",
        new="            ->where('company_id', (int) $buyer->id)\n            ->exists();",
        test_file=TEST,
        filter='test_a_second_referred_order_by_the_same_buyer_is_rewarded',
    ),
    Mutation(
        name='8. the same order can be rewarded twice',
        path=SVC,
        old='        if ($already) {\n            return 0.0;\n        }',
        new='        if (false) {\n            return 0.0;\n        }',
        test_file=TEST,
        filter='test_the_same_order_is_rewarded_once',
    ),
    Mutation(
        name='9. self-referral is permitted (defect 4)',
        path=SVC,
        old='        if ($usedCode === (int) ($buyer->affiliate_code ?? self::NO_CODE)) {',
        new='        if (false) {',
        test_file=TEST,
        filter='test_a_shopper_cannot_refer_themselves',
    ),
    Mutation(
        name='10. the commission ignores the order total',
        path=SVC,
        old="        $amount = round(($finalPrice * $rule['percentage']) / 100, 2);",
        new="        $amount = round($rule['percentage'], 2);",
        test_file=TEST,
        filter='test_a_referred_order_credits_the_referrer',
    ),
    Mutation(
        name='11. the balance is a read-modify-write (DECLARED SURVIVOR -- see the note)',
        path=SVC,
        old="            Customer::withoutGlobalScopes()->whereKey($customerId)->increment('commission_amount', $delta);\n\n            return;",
        new="            $c = Customer::withoutGlobalScopes()->findOrFail($customerId);\n            $c->commission_amount = $c->commission_amount + $delta;\n            $c->save();\n\n            return;",
        test_file=TEST,
        filter='test_a_second_referred_order_by_the_same_buyer_is_rewarded',
        expected='survives',
    ),
    Mutation(
        name='12. the money column is written with DB::table()',
        path=SVC,
        old="            Customer::withoutGlobalScopes()->whereKey($customerId)->increment('commission_amount', $delta);",
        new="            DB::table('customers')->where('id', $customerId)->increment('commission_amount', $delta);",
        test_file=TEST,
        filter='test_an_eloquent_read_sees_the_credited_balance',
    ),

    # ---- MKT-006 ----------------------------------------------------------------------------
    Mutation(
        name='13. the reversal is no longer idempotent',
        path=SVC,
        old='        if ($reversed) {\n            return 0.0;\n        }',
        new='        if (false) {\n            return 0.0;\n        }',
        test_file=TEST,
        filter='test_a_cancellation_and_a_refund_reverse_once',
    ),
    Mutation(
        name='14. the reversal deletes the log row',
        path=SVC,
        old="        $granted = round(((float) $row->final_price * (float) $row->commission) / 100, 2);",
        new="        DB::table('affiliate_transactions')->where('id', $row->id)->delete();\n        $granted = round(((float) $row->final_price * (float) $row->commission) / 100, 2);",
        test_file=TEST,
        filter='test_the_reversal_does_not_delete_the_log_row',
    ),
    Mutation(
        name='15. the clamp is removed with the policy unset',
        path=SVC,
        old='        $recovered = self::negativeBalanceAllowed() ? $granted : min($granted, max(0.0, $balance));',
        new='        $recovered = $granted;',
        test_file=TEST,
        filter='test_a_reversal_larger_than_the_balance_clamps_and_records_the_shortfall',
    ),
    Mutation(
        name='16. the shortfall is not recorded',
        path=SVC,
        old='        if ($shortfall > 0) {',
        new='        if (false) {',
        test_file=TEST,
        filter='test_a_reversal_larger_than_the_balance_clamps_and_records_the_shortfall',
    ),
    Mutation(
        name='17. a missing referrer records nothing',
        path=SVC,
        old="""            self::trail(self::SHORTFALL, $orderId, [
                'store_id' => $storeId,
                'reason' => $reason,
                'granted' => $granted,
                'recovered' => 0.0,
                'shortfall' => $granted,
                'cause' => 'the referrer could not be found in this store',
            ]);

            return 0.0;""",
        new="            return 0.0;",
        test_file=TEST,
        filter='test_a_missing_referrer_records_the_whole_amount_as_a_shortfall',
    ),
    Mutation(
        name='18. the observer reverses on every status change',
        path=OBS,
        old="        if ($state === null || ! in_array($state, \\App\\Support\\Orders\\FulfilmentStateMachine::TERMINAL, true)) {\n            return;\n        }",
        new="        if (false) {\n            return;\n        }",
        test_file=TEST,
        filter='test_shipping_an_order_does_not_reverse_the_commission',
    ),
    Mutation(
        name='19. the observer reverses on nothing',
        path=OBS,
        old="        if (! $order->wasChanged('delivered_status')) {\n            return;\n        }",
        new="        if (true) {\n            return;\n        }",
        test_file=TEST,
        filter='test_cancelling_an_order_reverses_the_commission',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
