#!/usr/bin/env python3
r"""
`MKT-005` — MUTATIONS FOR THE FIRST-PARTY LOYALTY PROGRAMME.

`mutate-mkt005-ledger.py` guards the LOG -- its vocabulary, its append-only rule, its refusals.
This roster guards the AUTHORITY that was missing above it: the earn rate, the one-authority
invariant, the reversal clamp, the redemption's transaction and the coupon that carries the
merchant's maximum-share rule.

EVERY MUTATION HERE IS A MONEY MUTATION. Points become a discount code, so each of these would
either give a shopper money the merchant did not agree to or take money a shopper had earned. That
is the standard this file is written to: not "does the test notice", but "would the test notice the
specific way this could go wrong in production".
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

SVC = 'app/Support/Loyalty/LoyaltyProgramme.php'
OBS = 'app/Observers/OrderObserver.php'
CTRL = 'app/Http/Controllers/LoyaltyProgrammeController.php'
ACCOUNT = 'app/Http/Controllers/AccountProfileController.php'
PANEL = 'resources/views/front_end/pages/account.blade.php'

SERVICE = 'tests/Feature/Marketing/LoyaltyProgrammeTest.php'
ORDERS = 'tests/Feature/Marketing/LoyaltyEarnOnOrderTest.php'
SCREEN = 'tests/Feature/Marketing/LoyaltyScreenTest.php'
JOURNEY = 'tests/Feature/Marketing/LoyaltyShopperJourneyTest.php'

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # The one-authority invariant -- the design decision of the slice
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='1. the programme runs beside the vendored balance (two writers over one balance)',
        path=SVC,
        old="        return LoyaltyLedger::available() && ! LoyaltyBalance::available();",
        new="        return LoyaltyLedger::available();",
        test_file=SERVICE,
        filter='test_the_programme_stands_down_where_the_vendored_balance_exists',
    ),
    Mutation(
        name='2. and the merchant can switch it on beside the add-on',
        path=CTRL,
        old="        if ($request->input('enabled') === '1' && LoyaltyBalance::available()) {",
        new="        if (false) {",
        test_file=SCREEN,
        filter='test_the_programme_cannot_be_switched_on_while_the_vendored_add_on_is_installed',
    ),
    Mutation(
        name="3. the balance sums every writer's rows, not this programme's",
        path=SVC,
        old="""            ->where('customer_id', $customerId)
            ->where('source', self::SOURCE)
            ->sum('points_delta');""",
        new="""            ->where('customer_id', $customerId)
            ->sum('points_delta');""",
        test_file=SERVICE,
        filter='test_the_vendored_observers_rows_are_not_counted_as_this_programmes',
    ),

    # ---------------------------------------------------------------------------------------------
    # The rules
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='4. the programme pays without the merchant switching it on',
        path=SVC,
        old="""        return $this->enabled
            && $this->storeId > 0""",
        new="""        return true
            && $this->storeId > 0""",
        test_file=SERVICE,
        filter='test_the_shipped_state_rewards_nobody',
    ),
    Mutation(
        name='5. a programme worth nothing still invites shoppers to collect',
        path=SVC,
        old="            && $this->pointValue > 0\n            && self::substrateAvailable();",
        new="            && self::substrateAvailable();",
        test_file=SERVICE,
        filter='test_a_programme_that_earns_nothing_or_is_worth_nothing_rewards_nobody',
    ),
    Mutation(
        name='6. a hostile settings row is trusted on read',
        path=SVC,
        old="        return max($min, min($max, (float) $value));",
        new="        return (float) $value;",
        test_file=SERVICE,
        filter='test_a_setting_written_outside_the_form_is_clamped_on_read',
    ),
    Mutation(
        name='7. an out-of-range rule is accepted by the form',
        path=CTRL,
        old="            'point_value' => 'required|numeric|min:0|max:' . LoyaltyProgramme::MAX_POINT_VALUE,",
        new="            'point_value' => 'nullable',",
        test_file=SCREEN,
        filter='test_an_out_of_range_rule_is_refused_and_nothing_is_written',
    ),
    Mutation(
        name='8. a programme can be on and reward nothing',
        path=CTRL,
        old="            if ($request->input('enabled') !== '1') {\n                return;\n            }",
        new="            if (true) {\n                return;\n            }",
        test_file=SCREEN,
        filter='test_an_out_of_range_rule_is_refused_and_nothing_is_written',
    ),
    Mutation(
        name="9. the rules are written for a posted store_id",
        path=CTRL,
        old="        LoyaltyProgramme::saveFor(\n            $resolved,",
        new="        LoyaltyProgramme::saveFor(\n            (int) $request->input('store_id', $resolved),",
        test_file=SCREEN,
        filter='test_a_posted_store_id_does_not_choose_the_store',
    ),

    # ---------------------------------------------------------------------------------------------
    # Earning
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='10. earning is not idempotent, so a rewritten status pays again',
        path=SVC,
        old="            if (self::alreadyEarned($storeId, $orderId)) {\n                return 0.0;\n            }",
        new="            if (false) {\n                return 0.0;\n            }",
        test_file=SERVICE,
        filter='test_one_order_earns_exactly_once_however_often_it_is_rewritten',
    ),
    Mutation(
        name="11. the idempotency check forgets the store, so one store's order blocks another's",
        path=SVC,
        old="""        return DB::table('loyalty_point_transactions')
            ->where('store_id', $storeId)
            ->where('order_id', $orderId)
            ->where('source', self::SOURCE)
            ->where('kind', LoyaltyLedger::EARN)
            ->exists();""",
        new="""        return DB::table('loyalty_point_transactions')
            ->where('order_id', $orderId)
            ->where('source', self::SOURCE)
            ->where('kind', LoyaltyLedger::EARN)
            ->exists();""",
        test_file=SERVICE,
        filter='test_one_stores_points_are_not_another_stores',
        # DECLARED SURVIVOR. The cross-store case earns on DIFFERENT order ids, because that is what
        # a shared `orders` table actually produces -- ids are unique platform-wide. So dropping the
        # store from the idempotency check changes nothing any case can observe, and writing a case
        # that reused one order id across two stores would be testing a state the product cannot
        # reach. The predicate stays because the NEXT reader of this class should not have to
        # rediscover that argument, and the declaration is the record of it.
        expected='survives',
    ),
    Mutation(
        name='12. an order earns on the price before discount',
        path=OBS,
        old="            (float) ($attributes['final_price'] ?? 0),\n        );\n    }\n\n    /**\n     * `MKT-005` — THE PAYMENT CAME UNDONE",
        new="            (float) ($attributes['product_price'] ?? 0),\n        );\n    }\n\n    /**\n     * `MKT-005` — THE PAYMENT CAME UNDONE",
        test_file=ORDERS,
        filter='test_points_are_earned_on_what_the_shopper_paid_and_not_on_the_price_before_discount',
    ),
    Mutation(
        name='13. an unpaid order earns points',
        path=OBS,
        old="""    private function earnLoyaltyPointsIfPaid(Order $order): void
    {
        if (! \\App\\Support\\Referrals\\ReferralRewards::paymentHasSettled(
            $order->getAttributes()['payment_status'] ?? null
        )) {
            return;
        }""",
        new="""    private function earnLoyaltyPointsIfPaid(Order $order): void
    {
        if (false) {
            return;
        }""",
        test_file=ORDERS,
        # The obvious case -- `test_an_order_that_settles_earns_points` -- SURVIVES this, and the
        # reason is worth carrying: the earn limb runs only from `updated()` and only on a CHANGED
        # `payment_status`, so that case's "zero before settling" assertion is taken before the limb
        # has run at all. Only a real change to a NON-settling spelling tells the predicate from its
        # absence.
        filter='test_a_payment_status_change_that_is_not_a_settlement_earns_nothing',
    ),
    Mutation(
        name='14. a points failure takes the order write down with it',
        path=SVC,
        old="""        } catch (\\Throwable $e) {
            report($e);

            return 0.0;
        }
    }

    /**
     * HAS THIS ORDER ALREADY EARNED? Policy decision 3.""",
        new="""        } catch (\\Throwable $e) {
            throw $e;
        }
    }

    /**
     * HAS THIS ORDER ALREADY EARNED? Policy decision 3.""",
        test_file=ORDERS,
        filter='test_a_failing_points_write_cannot_fail_an_order',
    ),

    # ---------------------------------------------------------------------------------------------
    # Taking them back
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='15. the reversal is not clamped, so a shopper goes negative',
        path=SVC,
        old="            $take = min($earned, $before);",
        new="            $take = $earned;",
        test_file=SERVICE,
        filter='test_a_reversal_is_clamped_at_the_balance_and_records_the_shortfall',
    ),
    Mutation(
        name='16. a reversal can happen twice, so points are taken twice for one order',
        path=SVC,
        old="            if ($alreadyReversed <= -LoyaltyLedger::EPSILON) {\n                return 0.0;\n            }",
        new="            if (false) {\n                return 0.0;\n            }",
        test_file=SERVICE,
        filter='test_a_reversal_happens_once',
    ),
    Mutation(
        name='17. a cancelled order keeps its points',
        path=OBS,
        old="        if ($state === null || ! in_array($state, \\App\\Support\\Orders\\FulfilmentStateMachine::TERMINAL, true)) {\n            return;\n        }\n\n        $attributes = $order->getAttributes();",
        new="        if (true) {\n            return;\n        }\n\n        $attributes = $order->getAttributes();",
        test_file=ORDERS,
        filter='test_a_cancelled_or_returned_order_loses_its_points',
    ),
    Mutation(
        name='18. an ordinary delivery takes a shopper\'s points away',
        path=OBS,
        old="        if ($state === null || ! in_array($state, \\App\\Support\\Orders\\FulfilmentStateMachine::TERMINAL, true)) {\n            return;\n        }\n\n        $attributes = $order->getAttributes();",
        new="        if ($state === null) {\n            return;\n        }\n\n        $attributes = $order->getAttributes();",
        test_file=ORDERS,
        filter='test_a_merchant_moving_an_order_forward_does_not_take_points_back',
    ),

    # ---------------------------------------------------------------------------------------------
    # Redeeming -- the money the shopper walks away with
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="19. the merchant's floor is ignored",
        path=SVC,
        old="        if ($balance + LoyaltyLedger::EPSILON < $this->minRedeemPoints) {",
        new="        if (false) {",
        test_file=SERVICE,
        filter='test_a_balance_below_the_merchants_floor_cannot_be_redeemed',
    ),
    Mutation(
        name='20. the maximum-share rule is rounded down, so the share is exceeded',
        path=SVC,
        old="                    'minimum_spend' => (int) ceil(($value * 100) / max(1, $this->maxOrderSharePercent)),",
        new="                    'minimum_spend' => (int) (($value * 100) / max(1, $this->maxOrderSharePercent)),",
        test_file=SERVICE,
        filter='test_the_minimum_basket_is_rounded_up_so_the_share_can_never_be_exceeded',
    ),
    Mutation(
        name='21. the coupon is reusable, so one redemption discounts every order',
        path=SVC,
        old="                    'coupon_limit' => 1,\n                    'coupon_limit_user' => 1,",
        new="                    'coupon_limit' => 0,\n                    'coupon_limit_user' => 0,",
        test_file=SERVICE,
        filter='test_redeeming_debits_the_whole_balance_and_issues_one_coupon',
    ),
    Mutation(
        name='22. the balance is not re-read inside the transaction, so two clicks spend it twice',
        path=SVC,
        old="                if (abs($balance - $points) >= LoyaltyLedger::EPSILON) {\n                    return null;\n                }",
        new="                if (false) {\n                    return null;\n                }",
        test_file=SERVICE,
        filter='test_redeeming_twice_in_a_row_spends_the_balance_once',
        # DECLARED SURVIVOR, and the honest reason rather than a stronger-looking fixture.
        #
        # This re-read is the CONCURRENCY guard: two requests that both pass `quoteFor()` before
        # either writes its REDEEM row. A single-process test cannot produce that interleaving --
        # the second `redeemFor()` call re-asks for a quote, the first redemption's row has already
        # taken the derived balance to zero, and the refusal happens above the transaction. So the
        # case that proves the product-visible property (two clicks spend the balance once) passes
        # with or without the guard, and no fixture reachable from outside the method changes that.
        #
        # Reaching it would mean driving the private path with a stale quote, which tests the
        # mutation rather than the product. The guard stays because the window is real under a web
        # server running two workers, and this declaration is the record of why its absence is
        # invisible here. Two things do cover the surrounding behaviour: mutation 21 (the whole
        # redemption outside a transaction) is CAUGHT, and the balance is DERIVED from the ledger
        # rather than stored, so even a lost race cannot leave a negative balance behind.
        expected='survives',
    ),
    Mutation(
        name='23. the code is predictable, so a bearer instrument is enumerable',
        path=SVC,
        old="                $code .= self::CODE_ALPHABET[random_int(0, $alphabetSize - 1)];",
        new="                $code .= self::CODE_ALPHABET[$i % $alphabetSize];",
        test_file=SERVICE,
        filter='test_a_redemption_code_is_long_random_and_from_a_readable_alphabet',
    ),
    Mutation(
        name='24. the redemption does not record the code it became',
        path=SVC,
        old="                    reason: 'Redeemed for coupon ' . $code,",
        new="                    reason: 'Redeemed',",
        test_file=SERVICE,
        filter='test_the_redemption_is_recorded_as_a_redemption_and_names_its_code',
    ),

    # ---------------------------------------------------------------------------------------------
    # The shopper's doors
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='25. the spend door trusts a presence test instead of the store-bound shopper',
        path=ACCOUNT,
        old="""        $store = getStore($request->route('storeSlug'));
        $customer = $this->shopper($store);

        if (! $customer) {
            return redirect()->back()->with('error', __('kindly please login  and explore our website'));
        }

        $programme = \\App\\Support\\Loyalty\\LoyaltyProgramme::forStore((int) $store->id);""",
        new="""        $store = getStore($request->route('storeSlug'));
        $customer = auth('customers')->user();

        if (! $customer) {
            return redirect()->back()->with('error', __('kindly please login  and explore our website'));
        }

        $programme = \\App\\Support\\Loyalty\\LoyaltyProgramme::forStore((int) $store->id);""",
        test_file=JOURNEY,
        filter='test_a_shopper_of_another_store_cannot_spend_this_stores_points',
    ),
    Mutation(
        name='26. the entitlement is inherited from the rendered button rather than re-asked',
        path=ACCOUNT,
        old="        if (! $quote['can_redeem']) {\n            return redirect()->back()->with('error', $quote['reason'] === 'below_minimum'",
        new="        if (false) {\n            return redirect()->back()->with('error', $quote['reason'] === 'below_minimum'",
        test_file=JOURNEY,
        filter='test_a_shopper_below_the_floor_who_posts_anyway_is_refused_with_the_number',
    ),
    Mutation(
        name='27. the panel renders for a programme that pays nobody',
        path=PANEL,
        old="                    @if ($loyaltyProgramme->rewardsAnything())",
        new="                    @if (true)",
        test_file=JOURNEY,
        filter='test_no_panel_where_the_store_has_no_programme',
    ),
    Mutation(
        name="28. the shopper's history leaves their own row",
        path=SVC,
        old="""        return LoyaltyPointTransaction::query()
            ->where('store_id', $storeId)
            ->where('customer_id', $customerId)
            ->where('source', self::SOURCE)
            ->orderByDesc('id')""",
        new="""        return LoyaltyPointTransaction::query()
            ->where('store_id', $storeId)
            ->where('source', self::SOURCE)
            ->orderByDesc('id')""",
        test_file=JOURNEY,
        filter='test_one_shoppers_panel_never_shows_another_shoppers_points',
    ),

    # ---------------------------------------------------------------------------------------------
    # The merchant's figures
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="29. the summary reads every store's ledger",
        path=SVC,
        old="""        $base = static fn (): \\Illuminate\\Database\\Query\\Builder => DB::table('loyalty_point_transactions')
            ->where('store_id', $storeId)
            ->where('source', self::SOURCE);""",
        new="""        $base = static fn (): \\Illuminate\\Database\\Query\\Builder => DB::table('loyalty_point_transactions')
            ->where('source', self::SOURCE);""",
        test_file=SERVICE,
        filter='test_the_summary_adds_up_and_belongs_to_one_store',
    ),
    Mutation(
        name='30. the outstanding total ignores what was spent and taken back',
        path=SVC,
        old="""        $summary['outstanding'] = max(0.0, round(
            $summary['earned'] - $summary['redeemed'] - $summary['reversed'],
            2
        ));""",
        new="""        $summary['outstanding'] = max(0.0, round($summary['earned'], 2));""",
        test_file=SERVICE,
        filter='test_the_summary_adds_up_and_belongs_to_one_store',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
