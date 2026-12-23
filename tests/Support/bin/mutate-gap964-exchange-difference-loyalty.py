#!/usr/bin/env python3
r"""
`GAP-964` — MUTATIONS FOR "A SETTLED EXCHANGE REFUND DIFFERENCE TAKES BACK THE POINTS".

THE QUESTION THIS ROSTER ASKS. Nineteen cases passed on their first run against a limb written in
one sitting, which in this repository is a reason to distrust the instrument rather than to feel
good: half of them assert that something did NOT move, and that half is satisfied by a limb that
does nothing at all. This roster breaks the limb in nineteen specific ways and names, for each, the
case that must go red.

THREE OF THEM ARE THE SLICE'S OWN HISTORY, not inventions:

  * mutation 1 removes the seam entirely -- the state this code was in before `GAP-964`;
  * mutation 3 attaches the limb where the brief first said to -- `storeSettlement()`, which the
    lane that owns the file corrected in one read: that writer is shared with three NON-settled
    states, so a limb there fires on a refund no provider confirmed. The mutation IS that over-fire,
    written at the arm it would wrongly reach;
  * mutation 5 restores `reverseForOrder()`'s old idempotency -- a REFUSAL when any adjusting row
    exists for the order, which was correct until a partial adjustment became possible and would
    now strand the remainder of a fully refunded order's points on a balance.

MUTATED FILES. `app/Support/Loyalty/LoyaltyProgramme.php` is this lane's. `OrderExchange.php`
belongs to the fulfilment lane and holds exactly one statement of this slice; it is mutated rather
than mocked because the claim is about THAT file's behaviour, and the harness restores every file it
touches.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

EXCHANGE = 'app/Services/OrderExchange.php'
PROGRAMME = 'app/Support/Loyalty/LoyaltyProgramme.php'
ACCOUNT = 'resources/views/front_end/pages/account.blade.php'

GAP964 = 'tests/Feature/Marketing/ExchangeDifferenceLoyaltyReversalTest.php'
NEUTRALITY = 'tests/Feature/Marketing/ExchangeRewardNeutralityTest.php'
REFUND_CHAIN = 'tests/Feature/Marketing/LoyaltyReversalReachesTheRefundChainTest.php'

SEAM = """            \\App\\Support\\Loyalty\\LoyaltyProgramme::reverseForExchangeDifference(
                (int) $original->id,
                $exchangeId,
                $amount,
                (int) $storeId
            );"""

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # The seam: where it attaches, and that it attaches at all
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='1. the seam is removed entirely (the pre-GAP-964 state: a settled refund moves no points)',
        path=EXCHANGE,
        old=SEAM,
        new='',
        test_file=GAP964,
        filter='test_the_points_taken_back_are_the_rule_applied_to_the_settled_difference',
    ),
    Mutation(
        name='3. the limb fires on an UNCONFIRMED provider answer as well (the over-fire a shared-writer attachment gives)',
        path=EXCHANGE,
        old="""        return self::storeSettlement(
            $storeId,
            $exchangeId,
            $outcome->state === RefundOutcome::REJECTED
                ? self::SETTLEMENT_REFUND_REJECTED
                : self::SETTLEMENT_AWAITING_PROVIDER,
            $paymentType,
            null
        );""",
        new=SEAM + """

        return self::storeSettlement(
            $storeId,
            $exchangeId,
            $outcome->state === RefundOutcome::REJECTED
                ? self::SETTLEMENT_REFUND_REJECTED
                : self::SETTLEMENT_AWAITING_PROVIDER,
            $paymentType,
            null
        );""",
        test_file=GAP964,
        filter='test_only_a_genuine_provider_settlement_moves_the_points',
    ),
    Mutation(
        name='4. the limb is handed the order total instead of the settled difference',
        path=EXCHANGE,
        old=SEAM,
        new=SEAM.replace('$amount,', '(float) $original->final_price,'),
        test_file=GAP964,
        filter='test_the_points_taken_back_are_the_rule_applied_to_the_settled_difference',
    ),
    # ---------------------------------------------------------------------------------------------
    # Idempotency: the three claims one order may now carry
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='5. `reverseForOrder()` refuses outright when any adjusting row exists (its pre-GAP-964 idempotency)',
        path=PROGRAMME,
        old="                fn (): float => self::takeBack($storeId, $customerId, $orderId, self::headroomOn($storeId, $orderId), $reason)",
        new="                fn (): float => DB::table('loyalty_point_transactions')\n"
            "                    ->where('store_id', $storeId)\n"
            "                    ->where('order_id', $orderId)\n"
            "                    ->where('source', self::SOURCE)\n"
            "                    ->where('kind', LoyaltyLedger::ADJUST)\n"
            "                    ->exists()\n"
            "                    ? 0.0\n"
            "                    : self::takeBack($storeId, $customerId, $orderId, self::headroomOn($storeId, $orderId), $reason)",
        test_file=GAP964,
        filter='test_a_later_full_refund_takes_the_rest_and_not_nothing',
    ),
    Mutation(
        name='6. the exchange limb\'s idempotency is keyed on the ORDER rather than on the exchange',
        path=PROGRAMME,
        old="            return RetriedTransaction::forOrder($orderId, fn (): float => self::alreadyReversedForExchange($ownerStoreId, $orderId, $exchangeId)\n                ? 0.0",
        new="            return RetriedTransaction::forOrder($orderId, fn (): float => (self::headroomOn($ownerStoreId, $orderId) < LoyaltyLedger::EPSILON\n"
            "                || DB::table('loyalty_point_transactions')\n"
            "                    ->where('store_id', $ownerStoreId)\n"
            "                    ->where('order_id', $orderId)\n"
            "                    ->where('source', self::SOURCE)\n"
            "                    ->where('kind', LoyaltyLedger::ADJUST)\n"
            "                    ->exists())\n"
            "                ? 0.0",
        test_file=GAP964,
        filter='test_a_second_exchange_on_the_same_order_takes_its_own_points',
    ),
    Mutation(
        name='7. the idempotency check is removed, so a settlement recorded twice debits twice',
        path=PROGRAMME,
        old="            return RetriedTransaction::forOrder($orderId, fn (): float => self::alreadyReversedForExchange($ownerStoreId, $orderId, $exchangeId)\n                ? 0.0",
        new="            return RetriedTransaction::forOrder($orderId, fn (): float => false\n                ? 0.0",
        test_file=GAP964,
        filter='test_a_settlement_recorded_twice_moves_the_points_once',
    ),
    Mutation(
        name='8. the marker loses its terminating full stop, so exchange 1 is mistaken for exchange 12',
        path=PROGRAMME,
        old="        return 'Refund difference settled on exchange ' . $exchangeId . '.';",
        new="        return 'Refund difference settled on exchange ' . $exchangeId;",
        test_file=GAP964,
        filter='test_one_exchange_is_not_mistaken_for_another_whose_id_starts_the_same',
    ),
    # ---------------------------------------------------------------------------------------------
    # The figure, and its two bounds
    # ---------------------------------------------------------------------------------------------
    Mutation(
        # THIS ONE SURVIVED ON ITS FIRST RUN and the case had to be rebuilt: with only the order's
        # own 280 on the balance, `takeBack()`'s balance clamp reached the same answer as the grant
        # bound, so deleting the bound changed nothing observable. The case now earns on a SECOND
        # order first, which is the only shape that tells the two clamps apart.
        name='9. the figure is not bounded by what the order earned (a rate raised afterwards over-reverses)',
        path=PROGRAMME,
        old="                min($points, self::headroomOn($ownerStoreId, $orderId)),",
        new="                $points,",
        test_file=GAP964,
        filter='test_a_rate_raised_after_the_order_earned_cannot_take_back_more_than_it_earned',
    ),
    Mutation(
        name='10. the headroom ignores what has already been taken back',
        path=PROGRAMME,
        old="        return max(0.0, round($earned + $takenBack, 2));",
        new="        return max(0.0, round($earned, 2));",
        test_file=GAP964,
        filter='test_the_remainder_is_the_orders_own_grant_and_not_the_shoppers_balance',
    ),
    Mutation(
        name='11. the clamp at the balance is removed, so a spent balance is driven negative',
        path=PROGRAMME,
        old="        $take = min($owed, $before);",
        new="        $take = $owed;",
        test_file=GAP964,
        filter='test_a_shopper_who_already_spent_the_points_is_not_driven_negative',
    ),
    Mutation(
        name='12. the movement is written with the wrong sign, crediting a shopper for their own refund',
        path=PROGRAMME,
        old="            delta: -$take,",
        new="            delta: $take,",
        test_file=GAP964,
        filter='test_the_sign_of_the_stored_figure',
    ),
    Mutation(
        name='13. a sub-epsilon difference is let through, so a fifth of a cent moves points at a high rate',
        path=PROGRAMME,
        old="            if ($refunded < LoyaltyLedger::EPSILON) {\n                return 0.0;\n            }",
        new='',
        test_file=GAP964,
        filter='test_a_sub_epsilon_difference_moves_nothing',
    ),
    # ---------------------------------------------------------------------------------------------
    # Tenancy, and the catch
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='14. a disagreeing store claim is discarded rather than refused (the foreign-debit shape)',
        path=PROGRAMME,
        old="        if ($claimedStoreId !== null && $claimedStoreId > 0 && $claimedStoreId !== $ownerStoreId) {\n            return null;\n        }",
        new='',
        test_file=GAP964,
        filter='test_a_caller_cannot_choose_the_store_or_the_shopper',
    ),
    Mutation(
        name='15. the shopper becomes a parameter the caller may name',
        path=PROGRAMME,
        old="""    public static function reverseForExchangeDifference(
        int $orderId,
        int $exchangeId,
        float $refunded,
        ?int $storeId = null
    ): float {""",
        new="""    public static function reverseForExchangeDifference(
        int $orderId,
        int $exchangeId,
        float $refunded,
        ?int $storeId = null,
        ?int $customerId = null
    ): float {""",
        test_file=GAP964,
        filter='test_a_caller_cannot_choose_the_store_or_the_shopper',
        # A fifth parameter with a default changes no behaviour at all, which is why the case
        # asserts the SIGNATURE by reflection: the defect this guards against is a later caller
        # being offered a shopper to name, and it has to redden before such a caller exists.
    ),
    Mutation(
        name='16. an unwritten movement is reported as points taken back',
        path=PROGRAMME,
        old="        if ($movement === null) {\n            return 0.0;\n        }\n\n        return round($take, 2);",
        new="        return round($take, 2);",
        test_file=GAP964,
        filter='test_the_settlement_still_stands_when_the_ledger_write_fails',
    ),
    Mutation(
        name='17. the limb may throw into a settled refund (the catch is removed)',
        path=PROGRAMME,
        old="""        } catch (\\Throwable $e) {
            RetriedTransaction::rethrowIfLost($e);
            report($e);

            return 0.0;
        }
    }

    /**
     * THE MACHINE-WRITTEN MARKER THAT MAKES AN EXCHANGE ADJUSTMENT IDEMPOTENT AND NAMEABLE.""",
        new="""        } catch (\\Throwable $e) {
            throw $e;
        }
    }

    /**
     * THE MACHINE-WRITTEN MARKER THAT MAKES AN EXCHANGE ADJUSTMENT IDEMPOTENT AND NAMEABLE.""",
        test_file=GAP964,
        filter='test_the_settlement_still_stands_when_the_order_cannot_be_read',
    ),
    # ---------------------------------------------------------------------------------------------
    # The surfaces
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='18. the shopper\'s history calls an exchange adjustment a plain reversal again',
        path=ACCOUNT,
        old="                                                   @elseif (\\App\\Support\\Loyalty\\LoyaltyProgramme::isExchangeReversal($movement->reason))",
        new="                                                   @elseif (false)",
        test_file=GAP964,
        # IT SURVIVED AGAINST `test_the_shoppers_history_names_the_exchange`, which asks the
        # programme and the catalogues rather than the storefront -- so the case that drives the
        # real page was written instead of declaring the survivor. A predicate assertion is not a
        # rendered page.
        filter='test_the_shoppers_panel_renders_the_exchange_row',
    ),
    Mutation(
        name='19. the forbidden sentence appears only in a COMMENT on the merchant screen',
        path=PROGRAMME,
        old="    public const SOURCE = 'loyalty-programme';",
        new="    /* Refund difference settled on exchange  Adjusted for an exchange */\n    public const SOURCE = 'loyalty-programme';",
        test_file=GAP964,
        filter='test_the_merchant_screen_names_an_exchange_among_the_causes',
        # MUST SURVIVE: that case reads the Blade and the catalogues, not this file. A control on
        # the census trap `CLAUDE.md` records eight instances of -- if it were CAUGHT, the case
        # would be measuring prose about the feature rather than the feature.
        expected='survives',
    ),
    # ---------------------------------------------------------------------------------------------
    # Instrument controls: the premises the absences rest on
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='20. INSTRUMENT CONTROL: no points are earned, so every "the balance moved" figure is vacuous',
        path=PROGRAMME,
        old="        $points = $programme->pointsFor($orderTotal);",
        new="        $points = 0.0;",
        test_file=GAP964,
        filter='test_the_points_taken_back_are_the_rule_applied_to_the_settled_difference',
    ),
    Mutation(
        name='21. INSTRUMENT CONTROL: the refund rail never settles, so the limb is never asked',
        path=EXCHANGE,
        old="        if ($outcome->isGenuineSettlement()) {",
        new="        if (false) {",
        test_file=GAP964,
        filter='test_the_points_taken_back_are_the_rule_applied_to_the_settled_difference',
    ),
    Mutation(
        name='22. THE OTHER FILE\'S PREMISE: an unsettled exchange must still move nothing',
        path=PROGRAMME,
        old="            if ($refunded < LoyaltyLedger::EPSILON) {\n                return 0.0;\n            }",
        new="            $refunded = max($refunded, 1.0);",
        test_file=NEUTRALITY,
        filter='test_recording_an_exchange_moves_no_reward_at_all',
        # MUST SURVIVE. `ExchangeRewardNeutralityTest` still asserts that RECORDING an exchange
        # moves no reward, and that must stay true now that a settled one does: with no driver
        # registered the rail cannot settle, so the limb is never reached whatever it would do.
        # If this is CAUGHT, the two files disagree and the neutrality claim has been broken.
        expected='survives',
    ),
    Mutation(
        name='23. THE REFUND CHAIN STILL REVERSES IN FULL after the idempotency rewrite',
        path=PROGRAMME,
        old="        if ($owed < LoyaltyLedger::EPSILON) {\n            return 0.0;\n        }",
        new="        if ($owed < LoyaltyLedger::EPSILON || $owed > 0) {\n            return 0.0;\n        }",
        test_file=REFUND_CHAIN,
        filter='test_paying_out_a_refund_takes_back_the_points_that_order_earned',
        # The pre-existing refund limb runs through the SAME `takeBack()` now. This mutation breaks
        # the shared writer and the older file must say so -- the regression test for the refactor.
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
