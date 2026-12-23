#!/usr/bin/env python3
r"""
`MKT-006` — MUTATIONS FOR "THE POINTS GO BACK WHEN THE REFUND SETTLES".

THE QUESTION THIS ROSTER ASKS. `OrderRefundObserver` already reversed the referral commission and
re-assessed the verified-purchase badge when a refund settles. It did NOT reverse first-party
loyalty points, and the two limbs that do live on `OrderObserver` and read columns on `orders`:
`reverseLoyaltyPointsIfNoLongerFulfilled()` gates on `delivered_status`, and
`reverseLoyaltyPointsIfNoLongerPaid()` on `payment_status`. `OrderRefundController` writes NEITHER
-- both are ZERO occurrences, tokeniser-measured. So a shopper refunded in full kept the points and
could spend them on the next order.

TWO FILES CARRY THE NEW RULE, and they fail differently:

  * `app/Support/Loyalty/LoyaltyProgramme.php`   `reverseForOrderId()`: WHOSE points, in WHICH store
  * `app/Observers/OrderRefundObserver.php`      the REACH: which refund state fires it at all

WHY A ROSTER. The reversal arithmetic was already pinned by `LoyaltyProgrammeTest`, so a change that
only ADDS a caller is the shape CLAUDE.md records as passing for the wrong reason: the existing
suites were green before the limb existed and green after it, because none of them drove a refund.
The roster breaks each half on purpose and watches a named case go red.

THE TENANCY HALF IS MUTATED SEPARATELY FROM THE ARITHMETIC, because a reversal that debits the right
amount from the wrong tenant's shopper is a worse defect than one that debits nothing -- and the
re-read-but-do-not-refuse shape is the exact defect an independent review found on the referral path
(`ReferralRewards::reverse()` records it), so it is mutated here rather than assumed closed.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

PROGRAMME = 'app/Support/Loyalty/LoyaltyProgramme.php'
OBSERVER = 'app/Observers/OrderRefundObserver.php'
VIEW = 'resources/views/marketing/loyalty/index.blade.php'

CHAIN = 'tests/Feature/Marketing/LoyaltyReversalReachesTheRefundChainTest.php'

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # The reach: does a settled refund fire it at all
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='1. the limb is withdrawn entirely: a settled refund leaves the points alone',
        path=OBSERVER,
        old="        \\App\\Support\\Loyalty\\LoyaltyProgramme::reverseForOrderId(\n"
            "            $orderId,\n"
            "            'This order was refunded',\n"
            "            $storeId > 0 ? $storeId : null\n"
            "        );",
        new="        // limb removed",
        test_file=CHAIN,
        # THE HEADLINE CASE. If this survived, the whole slice would be unmeasured.
        filter='test_paying_out_a_refund_takes_back_the_points_that_order_earned',
    ),
    Mutation(
        name='2. EVERY refund state fires it, so an agreed-but-unpaid refund takes the points',
        path=OBSERVER,
        old="        if ((string) ($attributes['refund_status'] ?? '') !== OrderRefundController::STATE_REFUNDED) {\n"
            "            return;\n"
            "        }",
        new="        if (false) {\n            return;\n        }",
        test_file=CHAIN,
        filter='test_a_refund_that_is_not_paid_out_leaves_the_points_alone',
    ),
    Mutation(
        name='3. the refund row\'s store is not passed, so a foreign row reaches this tenant',
        path=OBSERVER,
        old="            'This order was refunded',\n            $storeId > 0 ? $storeId : null",
        new="            'This order was refunded',\n            null",
        test_file=CHAIN,
        filter='test_a_refund_row_naming_another_tenants_order_takes_nothing_here',
    ),
    Mutation(
        name='4. the order id is re-read instead of shared, so the three limbs can name different orders',
        path=OBSERVER,
        old="        \\App\\Support\\Loyalty\\LoyaltyProgramme::reverseForOrderId(\n            $orderId,",
        new="        \\App\\Support\\Loyalty\\LoyaltyProgramme::reverseForOrderId(\n"
            "            (int) ($refund->getAttributes()['order_id'] ?? 0),",
        test_file=CHAIN,
        filter='test_the_three_reversals_cannot_disagree_about_which_order_or_store_a_refund_is',
    ),
    Mutation(
        name='5. the reason no longer says a refund caused it',
        path=OBSERVER,
        old="            'This order was refunded',",
        new="            'Adjustment',",
        test_file=CHAIN,
        filter='test_paying_out_a_refund_takes_back_the_points_that_order_earned',
    ),
    # ---------------------------------------------------------------------------------------------
    # Whose points, in which store
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='6. a store the caller STATES is discarded rather than refused',
        path=PROGRAMME,
        old="        if ($claimedStoreId !== null && $claimedStoreId > 0 && $claimedStoreId !== $ownerStoreId) {\n"
            "            return null;\n"
            "        }",
        new="        // claim discarded",
        test_file=CHAIN,
        filter='test_a_refund_row_naming_another_tenants_order_takes_nothing_here',
    ),
    Mutation(
        name='7. the store the CALLER named is used in place of the order\'s own',
        path=PROGRAMME,
        old="            return self::reverseForOrder($ownerStoreId, $customerId, $orderId, $reason);",
        new="            return self::reverseForOrder($storeId ?? $ownerStoreId, $customerId, $orderId, $reason);",
        test_file=CHAIN,
        filter='test_the_shopper_whose_points_are_taken_back_cannot_be_chosen_by_the_caller',
    ),
    Mutation(
        name='8. a caller that asserts NO store is refused, so an old refund row never reverses',
        path=PROGRAMME,
        old="        if ($claimedStoreId !== null && $claimedStoreId > 0 && $claimedStoreId !== $ownerStoreId) {",
        new="        if ($claimedStoreId === null || $claimedStoreId !== $ownerStoreId) {",
        test_file=CHAIN,
        filter='test_a_refund_row_with_no_store_still_reverses_from_the_orders_own_store',
    ),
    # 9 IS GONE, AND ITS ABSENCE IS THE FINDING. It removed `reverseForOrderId()`'s own
    # `$ownerStoreId <= 0 || $customerId <= 0` guard and SURVIVED the guest-order case, because
    # `reverseForOrder()` refuses the same three degenerate values at its own first guard. Two
    # guards that make each other untestable are not twice as safe, so the duplicate was DELETED
    # rather than given a test that could only ever drive one of them; the method's docblock
    # carries the measurement. The guest-order case stays -- it is a product claim -- and the guard
    # that answers it now has exactly one owner.
    Mutation(
        name='10. a second settlement reverses again, driving the shopper negative',
        path=PROGRAMME,
        old="        return max(0.0, round($earned + $takenBack, 2));",
        new="        return max(0.0, round($earned, 2));",
        test_file=CHAIN,
        filter='test_paying_out_a_refund_twice_takes_the_points_back_once',
    ),
    Mutation(
        name='11. the reversal is not clamped, so spent points become a debt',
        path=PROGRAMME,
        old="        $take = min($owed, $before);",
        new="        $take = $owed;",
        test_file=CHAIN,
        filter='test_the_reversal_is_clamped_at_what_the_shopper_still_has',
    ),
    Mutation(
        name='12. the ORDER READ\'s failure is propagated, so an unreadable order rolls back the refund',
        path=PROGRAMME,
        old="            return self::reverseForOrder($ownerStoreId, $customerId, $orderId, $reason);\n"
            "        } catch (\\Throwable $e) {",
        new="            return self::reverseForOrder($ownerStoreId, $customerId, $orderId, $reason);\n"
            "        } catch (\\Nothing\\AtAll $e) {",
        test_file=CHAIN,
        # RE-POINTED, AND THE FIRST POINTING IS THE FINDING. Aimed at
        # `test_the_refund_still_settles_when_the_ledger_write_fails` this SURVIVED: that case
        # breaks the ledger table, and `reverseForOrder()`'s OWN catch holds the failure before
        # `reverseForOrderId()`'s ever sees it. Two catches need two cases, so the suite gained one
        # that breaks the column the ORDER READ asks for -- a failure that happens before the
        # delegation, which only this catch can hold.
        filter='test_the_refund_still_settles_when_the_order_cannot_be_read',
    ),
    Mutation(
        name="12b. the ledger's OWN catch is disarmed, so a broken write rolls back the refund",
        path='app/Support/Loyalty/LoyaltyLedger.php',
        old="        } catch (\\Throwable $e) {\n            \\App\\Support\\Database\\RetriedTransaction::rethrowIfLost($e);\n",
        new="        } catch (\\Nothing\\AtAll $e) {\n            \\App\\Support\\Database\\RetriedTransaction::rethrowIfLost($e);\n",
        test_file=CHAIN,
        # THE THIRD CATCH, AND THE ONE THAT ACTUALLY HOLDS A FAILED WRITE. `LoyaltyLedger::observe()`
        # exists to be the caller that never throws, so the ledger case is held THERE -- not by
        # `reverseForOrder()`'s catch and not by `reverseForOrderId()`'s. Both of those were aimed
        # at this case first and SURVIVED it, which is how the third catch was found; each now has a
        # case only it can hold. `reverseForOrder()`'s own middle catch covers its balance and sum
        # reads, which `LoyaltyProgrammeTest` already drives, so it is not mutated from here.
        filter='test_the_refund_still_settles_when_the_ledger_write_fails',
        # DECLARED SURVIVOR, AND THE DECLARATION IS THE FINDING RATHER THAN AN EXCUSE. A FAILED
        # LEDGER WRITE IS HELD TWICE: `observe()` catches it, and if it did not,
        # `reverseForOrder()`'s catch would. So neither is individually necessary for this driver
        # and NEITHER CAN BE MEASURED ALONE -- 12b and 12c are the two halves of that measurement,
        # and both survive. Disarming BOTH is caught; the harness mutates one site per entry, so
        # that is stated here rather than shown.
        #
        # THE DUPLICATION IS PRE-EXISTING AND IS NOT COLLAPSED BY THIS SLICE. `observe()` is the
        # ledger's own "never throw" door with several callers, and `reverseForOrder()`'s catch
        # covers its balance and sum reads as well as the write. Removing either to satisfy a
        # roster would be a safety change made for a measurement, in a slice about refunds. What
        # this slice owes is that ITS OWN catch is not a third copy, and mutation 12 shows it is
        # not: it has a case only it can hold.
        expected='survives',
    ),
    Mutation(
        name="12c. `reverseForOrder()`'s catch is disarmed, the other half of the same pair",
        path=PROGRAMME,
        old="self::headroomOn($storeId, $orderId), $reason)\n            );\n        } catch (\\Throwable $e) {",
        new="self::headroomOn($storeId, $orderId), $reason)\n            );\n        } catch (\\Nothing\\AtAll $e) {",
        test_file=CHAIN,
        filter='test_the_refund_still_settles_when_the_ledger_write_fails',
        # SURVIVES FOR THE MIRROR REASON: `observe()` holds the write failure first. Kept as a
        # permanent control so the pair cannot quietly become a single guard without a roster run
        # saying so -- if this ever reads CAUGHT, `observe()` has stopped catching and somebody
        # should know.
        expected='survives',
    ),
    # ---------------------------------------------------------------------------------------------
    # What the merchant is told
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='13. the screen no longer names a refund among the causes',
        path=VIEW,
        old="'Points are taken back automatically if the order they came from is cancelled, returned, refunded, stops being paid for, or has part of it exchanged",
        new="'Points are taken back automatically if the order they came from is cancelled, returned, stops being paid for, or has part of it exchanged",
        test_file=CHAIN,
        filter='test_the_loyalty_screen_names_a_refund_among_the_causes',
    ),
    Mutation(
        name="14. the reversed-points figure's own caption drops the refund",
        path=VIEW,
        old="'Points taken back after a cancellation, a return, a refund, an exchange or an unpaid order: :points.'",
        new="'Points taken back after a cancellation, a return, an exchange or an unpaid order: :points.'",
        test_file=CHAIN,
        filter='test_the_loyalty_screen_names_a_refund_among_the_causes',
    ),
    Mutation(
        name='15. the premise that the refund chain is blind to both columns can itself fail',
        path='app/Http/Controllers/OrderRefundController.php',
        old="    public const STATE_PROCESSING = 'Processing';",
        new="    public const STATE_PROCESSING = 'Processing'; // delivered_status payment_status",
        test_file=CHAIN,
        filter='test_premise_the_refund_chain_moves_neither_fulfilment_nor_payment_state',
        # A CONTROL ON THE INSTRUMENT, NOT ON THE PRODUCT: the premise is a census over
        # comment-stripped source, and a census that reads comments would be satisfied -- or broken
        # -- by prose. This mutation puts both column names in a COMMENT in that controller. It must
        # SURVIVE, because the names are not code; if it is CAUGHT, the premise is reading comments
        # and CLAUDE.md's eight instances of that trap have a ninth.
        expected='survives',
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
