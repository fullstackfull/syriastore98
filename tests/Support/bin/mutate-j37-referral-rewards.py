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

  `MKT-006` -- THE TWO DOORS THE FIRST REMEDIATION LEFT OPEN, AND THE REVERSAL'S OWN BOUNDARY
  20. the LINE-level return reverses nothing, which was the live defect: `product_return()` writes
      `return_price` and none of the three original triggers read it
  21. the line-level limb stops deferring to the approve/reject decision, so a REFUSED return takes
      the commission back while the shopper keeps the goods
  22. the line-level limb keys on any movement of the column rather than on the transition, so a
      later rewrite of `return_price` debits a referrer for a return the merchant REFUSED
  23. an order that stops being paid reverses nothing, which was the second live defect
  24. the unpaid limb keys on the column rather than on leaving the settled set, so `Paid ->
      Completed` debits a referrer whose referral completed perfectly
  25. the unpaid limb reverses whatever the order came from, so a `Pending -> Unpaid` correction
      runs a reversal on an order that never earned anything
  26. the unpaid limb is asked BEFORE the settled limb, so a cancellation is recorded as merely
      unpaid in the only place `J310` can be answered from
  27. the reversal's debit and its trail stop being one transaction
  28. the `Refunded` settlement becomes a BUILDER update, which fires no Eloquent event and kills
      the refund hook silently -- the premise that guards it used to be satisfied by the sibling
      `Cancel` write in the same file, so this mutation existing is itself the repair

-------------------------------------------------------------------------------------------------
SEVEN OF THE FIRST NINETEEN WERE PROVING NOTHING WHEN 20-27 WERE WRITTEN, measured on the
integration tip `79c331138` BEFORE this group was touched, and the whole lot is recorded because a
dead mutation reports the most dangerous possible result -- `mutate.py`'s own first paragraph says
so and counts it as a survivor, which is the only reason it was visible at all:

  4, 5, 11, 12, 15   stale ANCHORS: `ReferralRewards` moved under them after the group was written.
                     4/11/12 by `withoutGlobalScopes()` becoming
                     `withoutGlobalScope(StoreScope::class)` (the archived-shopper fix), 5 by
                     `$orderStoreId` being renamed `$buyerStoreId` when `grant()` started
                     re-reading the order row, 15 by the clamp moving from `$balance` to
                     `$entitlement` (`GAP-1141`). Every one is the `file:line` hazard CLAUDE.md
                     records, one level in: an anchor keyed on a SPELLING rather than on a line,
                     and a spelling rots too.
  17                 stale for a different reason, and the more interesting one: the `REVERSED` row
                     that an independent review ADDED to that branch landed BETWEEN the two halves
                     of the anchor. **A fix broke the mutation that guarded it**, which is the
                     removal case CLAUDE.md names ("a removal breaks a line-keyed inventory too")
                     arriving as an insertion.
  7, 11              dead FILTERS: both named `test_a_second_referred_order_by_the_same_buyer_is_
                     rewarded`, which `J380` renamed to `..._is_not_rewarded_again` when it
                     inverted the behaviour. A filter that matches no test is the second of
                     `mutate.py`'s three ways a run lies.

AND 7's SEMANTICS WERE OBSOLETE, not just its filter: asking "already rewarded" per BUYER is now
the SHIPPED posture (`J380` ships the frequency at one), so at the default the mutation expresses no
defect at all. It makes the guard STRICTER, which is why the same-order case cannot see it either;
the case that can is `test_the_owners_other_answers_are_reachable_by_configuration`, where a
frequency of two means a SECOND ORDER should pay and a per-buyer question refuses it.

8 SURVIVED WITH A LIVE ANCHOR and needed a new case rather than a new filter: at a frequency of one
the `$rewardedAlready` limb refuses a replay whether or not `$already` exists, so the two checks
could not disagree and the case that NAMED idempotence was measuring the frequency limb instead.
CLAUDE.md's trap list already names that shape -- *"a check that can never disagree with the one
before it is a trap, not depth: it cannot fail a test"* -- and a frequency of two separates them:
`test_the_same_order_is_rewarded_once_even_when_the_frequency_allows_a_second`.

5 SURVIVED FOR THE SAME REASON, ON A CROSS-TENANT MONEY PATH, and had never once been measured
because its anchor was stale from the day the group was written. `referrerFor()` states the store,
so in a fixture where only ONE store holds the code the two checks cannot disagree: dropping the
buyer/order comparison still resolved no referrer and the grant still returned 0.00. The shape that
separates them is a referrer holding the SAME SIX DIGITS in BOTH stores -- which needs no privilege,
since there is no unique index on `affiliate_code` and the vendored backfill rolls
`rand(100000, 999999)` with only a cross-tenant EXISTENCE check -- and
`test_an_order_from_another_store_rewards_nobody` now drives it.

A SECOND DECLARED SURVIVOR ARRIVED WITH 20-27 -- 25 -- AND THE MEASUREMENT IS AGAIN THE USEFUL PART.
Removing the unpaid limb's ORIGINAL-was-settled test makes it fire on every save that leaves
`payment_status` unsettled, and nothing observable changes: `reverse()` refuses an order with no
`affiliate_transactions` row, and refuses one that already carries a `REVERSED` trail row, so every
reachable state the mutation adds is one of those two. The guard is therefore a SHORT-CIRCUIT and
not a control, said out loud rather than implied -- it is kept because it makes the limb a
TRANSITION, symmetric with the line-level return limb beside it and with `OrderFinancialService`'s
own two arms, and because without it every unrelated unsettled save on the platform runs three
queries it does not need. If it ever becomes catchable the run FAILS and sends a reader here.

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

**AND THE SAME THING NEARLY HAPPENED AGAIN WHILE 20-27 WERE BEING WRITTEN, WHICH IS WHY A STATIC
CHECK IS WORTH RUNNING BEFORE THE GROUP IS.** The unpaid limb was first written with the class held
in a variable (`$rewards::paymentHasSettled(...)`); that was changed to the fully-qualified call
because a variable-class static is invisible to `grep -rn 'ReferralRewards::' app/`, which is how
the reversal call sites were enumerated in the first place. The fix silently staled mutations 24 and
25 -- a change breaking the mutations that guard it, for the third time in this one group. Caught by
walking every `old` anchor and asserting it occurs EXACTLY ONCE, and every `filter` against a real
`function <name>` in its test file, BEFORE paying for a run. Two lines of Python; do it after any
edit to the files this group attacks.

Run: `python3 tests/Support/bin/mutate-j37-referral-rewards.py` from the repository root.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

SVC = 'app/Support/Referrals/ReferralRewards.php'
OBS = 'app/Observers/OrderObserver.php'
TEST = 'tests/Feature/Marketing/ReferralRewardsTest.php'
DOORS = 'tests/Feature/Marketing/ReferralReversalCoversTheLineReturnAndTheUnsettledPaymentTest.php'
CHECKOUT = 'tests/Feature/Marketing/ReferralCheckoutPaymentPredicateTest.php'
REFUND = 'tests/Feature/Marketing/ReferralReversalReachesTheRefundRoutesTest.php'

MUTATIONS = [
    # ---- THE REWARD RULE --------------------------------------------------------------------
    # THE ANCHOR IS THE REFUSAL AND NOTHING ELSE, AND IT WAS NOT ALWAYS.
    #
    # It used to carry the `$percentage = ...` assignment two lines below as well, for no reason
    # except that it was adjacent. `GAP-962` then rewrote that line -- `(float) (...)` became
    # `round((float) (...), self::RATE_SCALE)`, a money-precision fix with nothing to do with this
    # refusal -- and the anchor silently went to `x0`. This mutation, the one that asks whether a
    # merchant who configured NO reward rule gets a 10% one invented for them, printed
    # "anchor appears 0 times -- NOT APPLIED, proves nothing" and was counted as a survivor.
    #
    # Nothing in the suite says so: `mutate.py`'s own docblock records this as the fifth way a run
    # lies, and no test runs `--check` over this roster. It was found by running the roster.
    #
    # So the anchor is now the three lines the mutation is ABOUT. An unrelated edit anywhere else
    # in `rewardRule()` cannot kill it, which is the same rule as citing a method rather than a
    # line number.
    Mutation(
        name='1. a missing settings row is read as a rule',
        path=SVC,
        old="""        if ($row === null) {
            return null;
        }""",
        new="""        if ($row === null) {
            $row = (object) ['percentage' => 10, 'minimum_threshold_amount' => 0];
        }""",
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
        old="        return Customer::withoutGlobalScope(StoreScope::class)\n            ->where('store_id', $storeId)\n            ->where('affiliate_code', $code)",
        new="        return Customer::withoutGlobalScope(StoreScope::class)\n            ->where('affiliate_code', $code)",
        test_file=TEST,
        filter='test_a_referrer_in_another_store_is_never_credited',
    ),
    Mutation(
        name="5. the buyer's and the order's stores are no longer compared",
        path=SVC,
        old='        if ($storeId <= 0 || $buyerStoreId <= 0 || $storeId !== $buyerStoreId) {',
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
        filter='test_the_owners_other_answers_are_reachable_by_configuration',
    ),
    Mutation(
        name='8. the same order can be rewarded twice',
        path=SVC,
        old='        if ($already) {\n            return 0.0;\n        }',
        new='        if (false) {\n            return 0.0;\n        }',
        test_file=TEST,
        filter='test_the_same_order_is_rewarded_once_even_when_the_frequency_allows_a_second',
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
        old="        $amount = self::commissionOn($finalPrice, (float) $rule['percentage']);",
        new="        $amount = round((float) $rule['percentage'], 2);",
        test_file=TEST,
        filter='test_a_referred_order_credits_the_referrer',
    ),
    Mutation(
        name='11. the balance is a read-modify-write (DECLARED SURVIVOR -- see the note)',
        path=SVC,
        old="            Customer::withoutGlobalScope(StoreScope::class)->whereKey($customerId)->increment('commission_amount', $delta);\n\n            return;",
        new="            $c = Customer::withoutGlobalScopes()->findOrFail($customerId);\n            $c->commission_amount = $c->commission_amount + $delta;\n            $c->save();\n\n            return;",
        test_file=TEST,
        filter='test_a_referred_order_credits_the_referrer',
        expected='survives',
    ),
    Mutation(
        name='12. the money column is written with DB::table()',
        path=SVC,
        old="            Customer::withoutGlobalScope(StoreScope::class)->whereKey($customerId)->increment('commission_amount', $delta);",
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
        old="        $granted = self::commissionOn((float) $row->final_price, (float) $row->commission);",
        new="        DB::table('affiliate_transactions')->where('id', $row->id)->delete();\n        $granted = self::commissionOn((float) $row->final_price, (float) $row->commission);",
        test_file=TEST,
        filter='test_the_reversal_does_not_delete_the_log_row',
    ),
    Mutation(
        name='15. the clamp is removed with the policy unset',
        path=SVC,
        old='        $recovered = self::negativeBalanceAllowed() ? $granted : min($granted, max(0.0, $entitlement));',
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
        old="""                self::trail(self::SHORTFALL, $orderId, [
                    'store_id' => $storeId,
                    'reason' => $reason,
                    'granted' => $granted,
                    'recovered' => 0.0,
                    'shortfall' => $granted,
                    'cause' => 'the referrer could not be found in this store',
                ]);""",
        new="",
        test_file=TEST,
        filter='test_a_missing_referrer_records_the_whole_amount_as_a_shortfall',
    ),
    Mutation(
        name='18. the observer reverses on every status change',
        path=OBS,
        old="        if ($state === null || ! in_array($state, \\App\\Support\\Orders\\FulfilmentStateMachine::TERMINAL, true)) {\n            return;\n        }\n\n        $cause =",
        new="        $cause =",
        test_file=TEST,
        filter='test_shipping_an_order_does_not_reverse_the_commission',
    ),
    Mutation(
        name='19. the observer reverses on nothing',
        path=OBS,
        old="        if ($this->reverseOnALineLevelReturn($order)) {\n            return;\n        }\n\n        if (! $order->wasChanged('delivered_status')) {",
        new="        if ($this->reverseOnALineLevelReturn($order)) {\n            return;\n        }\n\n        if (true) {",
        test_file=TEST,
        filter='test_cancelling_an_order_reverses_the_commission',
    ),

    # ---- THE TWO DOORS THE REMEDIATION LEFT OPEN, AND THE REVERSAL'S OWN BOUNDARY -----------
    Mutation(
        name='20. the LINE-level return reverses nothing (the fourth column)',
        path=OBS,
        old="        if ($this->reverseOnALineLevelReturn($order)) {\n            return;\n        }\n\n",
        new="",
        test_file=DOORS,
        filter='test_a_line_level_return_through_the_storefront_door_reverses_the_commission',
    ),
    Mutation(
        name='21. the line-level limb no longer defers to the approve/reject decision',
        path=OBS,
        old="        if ($order->wasChanged('return_status')) {\n            return false;\n        }\n\n        if (! $order->wasChanged('return_price')) {",
        new="        if (! $order->wasChanged('return_price')) {",
        test_file=DOORS,
        filter='test_a_rejected_return_request_still_reverses_nothing',
    ),
    Mutation(
        name='22. the line-level limb keys on any movement rather than on the transition',
        path=OBS,
        old="        if ($this->isAReturn($order->getRawOriginal('return_price'))) {\n            return false;\n        }",
        new="        if (false) {\n            return false;\n        }",
        test_file=DOORS,
        filter='test_a_later_rewrite_of_the_return_price_does_not_reverse_a_refused_return',
    ),
    Mutation(
        name='23. an order that stops being paid reverses nothing',
        path=OBS,
        old="        if ($this->reverseReferralRewardIfNoLongerPaid($order)) {\n            $this->reverseLoyaltyPointsIfNoLongerPaid($order);\n\n            return;\n        }\n\n",
        new="",
        test_file=DOORS,
        filter='test_unsettling_a_paid_order_through_the_panel_door_reverses_the_commission',
    ),
    Mutation(
        name='24. the unpaid limb keys on the column rather than on leaving the settled set',
        path=OBS,
        old="        if (\\App\\Support\\Referrals\\ReferralRewards::paymentHasSettled($order->getAttributes()['payment_status'] ?? null)) {\n            return false;\n        }",
        new="        if (false) {\n            return false;\n        }",
        test_file=DOORS,
        filter='test_moving_between_two_settled_spellings_reverses_nothing_and_does_not_re_grant',
    ),
    Mutation(
        name='25. the unpaid limb reverses whatever the order came from (DECLARED SURVIVOR)',
        path=OBS,
        old="        if (! \\App\\Support\\Referrals\\ReferralRewards::paymentHasSettled($order->getRawOriginal('payment_status'))) {\n            return false;\n        }",
        new="        if (false) {\n            return false;\n        }",
        test_file=DOORS,
        filter='test_settling_unsettling_and_re_settling_reverses_once_and_does_not_re_grant',
        expected='survives',
    ),
    Mutation(
        name='26. the unpaid limb runs before the settled limb, so a cancellation is mislabelled',
        path=OBS,
        old="        if ($this->reverseOnAnApprovedReturn($order)) {\n            return;\n        }",
        new="        if ($this->reverseReferralRewardIfNoLongerPaid($order)) {\n            return;\n        }\n\n        if ($this->reverseOnAnApprovedReturn($order)) {\n            return;\n        }",
        test_file=DOORS,
        filter='test_a_cancellation_that_also_unsettles_the_payment_reverses_once_as_a_cancellation',
    ),
    Mutation(
        name="27. the reversal's debit and its trail are no longer one transaction",
        path=SVC,
        old="        DB::transaction(function () use (\n            $referrer, $orderId, $storeId, $reason, $granted, $recovered, $shortfall, $balance, $paidOut, $entitlement\n        ): void {",
        new="        (function () use (\n            $referrer, $orderId, $storeId, $reason, $granted, $recovered, $shortfall, $balance, $paidOut, $entitlement\n        ): void {",
        test_file=DOORS,
        filter='test_the_reversal_debit_and_its_trail_are_inside_one_transaction',
    ),
    Mutation(
        name='28. the Refunded settlement becomes a builder update, so the refund hook goes dead',
        path='app/Http/Controllers/OrderRefundController.php',
        old="                $order_refund->update([\n                    'refund_status' => $targetStatus,\n                    'refund_amount' => $amount\n                ]);",
        new="                \\App\\Models\\OrderRefund::query()->whereKey($order_refund->id)->update([\n                    'refund_status' => $targetStatus,\n                    'refund_amount' => $amount\n                ]);",
        test_file=REFUND,
        filter='test_the_premise_the_refund_controller_writes_the_status_through_the_model',
    ),
]

if __name__ == '__main__':
    # `main`, not `run`: it accepts `--check`, which asks the two questions `run()` asks at
    # run time without running anything. Calling `run` directly made `--check` silently
    # execute the whole roster, which is how a dead anchor in this file stayed unseen.
    sys.exit(main(MUTATIONS))
