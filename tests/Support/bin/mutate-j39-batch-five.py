#!/usr/bin/env python3
"""
`J39`-a/b/c/d — MUTATIONS FOR THE OWNER'S FOUR RULINGS OF 2026-11-30 (batch five).

Eleven one-change mutations, each applied alone, run, and reverted byte-for-byte. They attack the
claims this slice makes, because a control that cannot fail is not a control -- and this slice
exists BECAUSE a passing test sat over an unmet requirement for a day. The mutation that matters
most is (1): it restores the exact code that shipped, and if the new cases do not redden on it then
they are measuring the ceiling again rather than the figure.

GROUPED BY THE RULING THEY ATTACK.

  `J39`-a THE FIGURE (1-4, 2c, 3b). (3b) attacks the invariant case directly: with the `min()`
                              gone the completion steps over the bound, which is the one way this
                              change could pay out more than the customer paid. (2c) was added after self-review changed the implementation: with
                              the clamp ignored, an INCLUSIVE-tax order has the shipping the
                              merchant chose to keep refunded under the name of tax.
  `J39`-a THE FIGURE (1-4).   (1) is the revert: the controller caps the posted figure instead of
                              completing it, which is what shipped and what the review found. (2)
                              drops the whole-order predicate, so a PARTIAL return acquires tax --
                              refunding tax on goods the customer still has. (3) completes a
                              REFUSED request, which is the one way this change could invent money.
                              (4) takes the breakdown off the screen, so the merchant cannot see
                              the figure they are paying.
  `J39`-b THE BOUND (5-7).    (5) is the revert: the bound is `orders.final_price` again, so a
                              delivered, Unpaid, cod order admits its whole total. (6) bounds only
                              the computed ceiling and not the null-permissive fallback, which is
                              the shape a bound can be walked round. (7) refuses an order with NO
                              ledger row, which is the fail-closed reading the ruling's own second
                              clause forbids.
  `J39`-c THE RESIDUAL (8-9). (8) is the revert: the tax goes back into the recomputed total. (9)
                              widens it to the SHIPPING, which the decision's wording keeps.
  `J39`-d THE CLEANUPS (10-11). (10) compares raw doubles again. (11) reads the CAST attribute, so
                              `TAX_WITHHELD_UNREADABLE` is dead on the live path again.

TWO SURVIVORS, BOTH KEPT WITH THEIR ARGUMENT RATHER THAN DELETED -- deleting a mutation because it
survives is how a mutation report becomes a formality.

  2b. THE SAME CHANGE AS 2, DRIVEN THROUGH THE DOOR, AND IT SURVIVES. This is the finding of the
      first run and it changed the code under test: deleting `$wholeOrder` from the completion's
      condition passed `test_a_partial_return_acquires_no_tax`, because the CEILING already
      withholds the tax on a partial return -- `tax` is 0.00, so the two checks cannot disagree
      through the door and the guard was unobservable. CLAUDE.md's skill names that shape exactly
      ("a check that can never disagree with the one before it is a trap, not depth"). The answer
      was not to weaken the mutation but to ask what input makes them disagree and drive it:
      `settlementAmount()` is public and takes the entitlement as an ARRAY, so a partial
      entitlement carrying a tax figure separates them -- which is the shape that arrives the day
      anyone prorates tax across a partial return. 2 drives that seam and is CAUGHT; 2b stays to
      record that the door-level case cannot see it, so nobody mistakes the door test for coverage
      of the guard.

  11b. AN EXPECTED SURVIVOR, BY CONSTRUCTION. `test_an_unreadable_recorded_tax_is_withheld_rather_than_guessed`
      passes a `DB::table()` stdClass, for which the raw read and the cast attribute are the SAME
      value -- which is the whole finding behind 11. It is here as the control that proves the fix
      did not change the shape that was already covered; if it ever becomes CAUGHT, `recordedTax()`
      has started treating a plain object differently and that is worth knowing.

NOT MUTATED, AND WHY. The `catch (\\Throwable)` around the ledger read cannot be attacked under the
suite: `RefreshDatabase` always creates `store_order_financials`, so the branch is observable only
where the GATE F migration has not run, i.e. production. It is driven instead by §J of
`tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php`, whose `absent` fixture
removes the row, and by `test_an_order_with_no_financial_row_keeps_the_bound_that_shipped_before`,
which deletes it. The missing-TABLE arm is stated, not asserted, and this docstring is where that
is admitted rather than left to be discovered.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

SERVICE = 'app/Services/RefundIntegrityService.php'
CONTROLLER = 'app/Http/Controllers/OrderRefundController.php'
VIEW = 'resources/views/order/refund_details.blade.php'

FIGURE = 'tests/Feature/Commerce/RefundSettlementCarriesTheTaxTest.php'
BASIS = 'tests/Feature/Commerce/RefundCapBasisTest.php'
TAX = 'tests/Feature/Commerce/RefundTaxEntitlementTest.php'

MUTATIONS = [
    # ---- J39-a, THE FIGURE ------------------------------------------------------------------ #
    Mutation(
        '1 THE REVERT: the posted figure is capped, not completed (exactly what shipped)',
        CONTROLLER,
        "$capped = $refundIntegrity->settlementAmount(\n"
        "            $request->refund_amount,\n"
        "            $entitlement,\n"
        "            __METHOD__\n"
        "        );",
        "$capped = $refundIntegrity->cappedRefundAmount(\n"
        "            $request->refund_amount,\n"
        "            $entitlement['limit'],\n"
        "            __METHOD__\n"
        "        );",
        FIGURE, 'test_the_figure_the_screen_posts_comes_back_with_the_tax_included',
    ),
    Mutation(
        '1b and the inverted control in the older file sees the same revert',
        CONTROLLER,
        "$capped = $refundIntegrity->settlementAmount(\n"
        "            $request->refund_amount,\n"
        "            $entitlement,\n"
        "            __METHOD__\n"
        "        );",
        "$capped = $refundIntegrity->cappedRefundAmount(\n"
        "            $request->refund_amount,\n"
        "            $entitlement['limit'],\n"
        "            __METHOD__\n"
        "        );",
        BASIS, 'test_a_legitimate_full_order_refund_including_shipping_still_completes',
    ),
    Mutation(
        '2 the completion ignores the whole-order predicate, driven at the SEAM',
        SERVICE,
        'if ($amount > 0 && $wholeOrder && $tax > 0 && ! $bounded) {',
        'if ($amount > 0 && $tax > 0 && ! $bounded) {',
        FIGURE, 'test_the_completion_refuses_a_tax_arm_a_partial_entitlement_should_not_carry',
    ),
    Mutation(
        '2b THE SAME MUTATION through the DOOR, which cannot see it -- kept, not deleted',
        SERVICE,
        'if ($amount > 0 && $wholeOrder && $tax > 0 && ! $bounded) {',
        'if ($amount > 0 && $tax > 0 && ! $bounded) {',
        FIGURE, 'test_a_partial_return_acquires_no_tax',
    ),
    Mutation(
        '2c the completion ignores the CLAMP, so an inclusive order refunds the kept shipping as tax',
        SERVICE,
        'if ($amount > 0 && $wholeOrder && $tax > 0 && ! $bounded) {',
        'if ($amount > 0 && $wholeOrder && $tax > 0) {',
        FIGURE, 'test_an_inclusive_tax_order_is_not_completed_because_its_goods_already_carry_the_tax',
    ),
    Mutation(
        '3 a REFUSED request is completed, turning a refusal into a tax-sized payout',
        SERVICE,
        'if ($amount > 0 && $wholeOrder && $tax > 0 && ! $bounded) {',
        'if ($wholeOrder && $tax > 0 && ! $bounded) {',
        FIGURE, 'test_a_signed_request_is_still_refused_and_does_not_become_a_tax_refund',
    ),
    Mutation(
        '3b the completion is not bounded by the ceiling, so it can step over what was PAID',
        SERVICE,
        '$completed = min($amount + $tax, $limit);',
        '$completed = $amount + $tax;',
        FIGURE, 'test_no_branch_settles_more_than_the_order_records_as_paid',
    ),
    Mutation(
        '4 the merchant cannot see what they are paying: the breakdown leaves the screen',
        VIEW,
        '@if(! empty($refundEntitlement))',
        '@if(false && ! empty($refundEntitlement))',
        FIGURE, 'test_the_refund_screen_shows_the_tax_it_will_pay_out_in_english',
    ),

    # ---- J39-b, THE BOUND ------------------------------------------------------------------- #
    Mutation(
        '5 THE REVERT: the bound is the order total again, so an UNPAID order admits it all',
        SERVICE,
        '[$bound, $boundSource] = $this->amountActuallyPaid($order, $orderTotal, $site);',
        '[$bound, $boundSource] = [$orderTotal, self::BOUND_ORDER_TOTAL];',
        FIGURE, 'test_a_delivered_but_unpaid_cod_order_can_no_longer_be_refunded',
    ),
    Mutation(
        '6 only the COMPUTED ceiling is bounded, so the fallback walks round the bound',
        SERVICE,
        "[$fallback['limit'], $fallback['basis'], $fallback['paid_ceiling_applied']] = $this->boundedByWhatWasPaid(\n"
        "            $fallback['limit'],\n"
        "            $fallback['basis'],\n"
        "            $bound,\n"
        "            $boundSource,\n"
        "            $order,\n"
        "            $site,\n"
        "            ['goods' => 0.0, 'shipping' => 0.0, 'tax' => 0.0, 'order_total' => $orderTotal]\n"
        "        );",
        '/* mutation: the fallback is not bounded by what was paid */',
        FIGURE, 'test_the_order_total_fallback_is_bounded_by_what_was_paid_as_well',
    ),
    Mutation(
        '7 an order with NO ledger row is refused, which the ruling forbids in terms',
        SERVICE,
        "            return [$orderTotal, self::BOUND_ORDER_TOTAL];\n"
        "        }\n"
        "\n"
        "        $row = $rows->first();",
        "            return [0.0, self::BOUND_NOTHING_PAID];\n"
        "        }\n"
        "\n"
        "        $row = $rows->first();",
        FIGURE, 'test_an_order_with_no_financial_row_keeps_the_bound_that_shipped_before',
    ),

    # ---- J39-c, THE RESIDUAL ---------------------------------------------------------------- #
    Mutation(
        '8 THE REVERT: the tax goes back into a fully refunded order\'s total',
        CONTROLLER,
        "$taxInTheTotal = ($entitlement['whole_order_returned'] ?? false)\n"
        "                            ? 0.0\n"
        "                            : (float) $order->tax_price;",
        '$taxInTheTotal = (float) $order->tax_price;',
        FIGURE, 'test_a_full_refund_no_longer_leaves_the_tax_in_the_order_total',
    ),
    Mutation(
        '9 widened to the SHIPPING, which this decision deliberately leaves alone',
        CONTROLLER,
        "$grandTotal = ($lineTotal + (float) $order->delivery_price + $taxInTheTotal)\n"
        "                            - (float) $order->coupon_price;",
        "$grandTotal = ($lineTotal + $taxInTheTotal)\n"
        "                            - (float) $order->coupon_price;",
        FIGURE, 'test_the_shipping_half_of_the_residual_is_left_exactly_as_it_was',
    ),

    # ---- J39-d, THE CLEANUPS ---------------------------------------------------------------- #
    Mutation(
        '10 the bound compares raw doubles again (14.40% of consistent orders fire)',
        SERVICE,
        'if ($bound > 0 && $this->cents($limit) > $this->cents($bound)) {',
        'if ($bound > 0 && $limit > $bound) {',
        FIGURE, 'test_the_bound_does_not_fire_on_a_binary_representation_difference',
    ),
    Mutation(
        '11 the tax is read through the CAST again, so the unreadable branch is dead',
        SERVICE,
        '$recorded = $this->recordedTax($order);',
        '$recorded = $order->tax_price ?? null;',
        FIGURE, 'test_an_unreadable_recorded_tax_is_withheld_through_the_live_caller',
    ),
    Mutation(
        '11b THE SAME MUTATION against the older file\'s stdClass case -- an EXPECTED survivor',
        SERVICE,
        '$recorded = $this->recordedTax($order);',
        '$recorded = $order->tax_price ?? null;',
        TAX, 'test_an_unreadable_recorded_tax_is_withheld_rather_than_guessed',
    ),
]

if __name__ == '__main__':
    print(__doc__)
    sys.exit(run(MUTATIONS))
