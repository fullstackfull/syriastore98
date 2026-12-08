#!/usr/bin/env python3
"""
`J39`-a/b/c/d plus `F1`-`F4`, `F7`, `F10` and `F11` — MUTATIONS FOR THE OWNER'S RULINGS OF
2026-11-30 AND FOR THE SECOND INDEPENDENT FINANCIAL REVIEW'S FINDINGS.

THIRTY-FIVE one-change mutations, 32 CAUGHT and 3 declared survivors, each applied alone, run, and
reverted byte-for-byte. They attack the claims this slice makes, because a control that cannot fail
is not a control -- and this slice exists BECAUSE a passing test sat over an unmet requirement for a
day. The mutation that matters most is (1): it restores the exact code that shipped, and if the new
cases do not redden on it then they are measuring the ceiling again rather than the figure.

THE COUNT IN THIS DOCSTRING WAS WRONG, AND SO WERE THE TWO IN THE COMPLETION DOCUMENT -- `F8` of
the second review. This said "Eleven one-change mutations" and the document said "fifteen ... 13
caught", against a script that then held SIXTEEN with two declared survivors. Nothing checked any
of the three. All of them are now asserted against this file by
`RefundSettlementCarriesTheTaxTest::test_the_documents_quote_the_real_mutation_count`, which is the
same rule commit `1b26ac5c2` was written to enforce for the case counts: a duplicated figure is
only safe if something checks it.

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

  `F1`  THE COUPON (12-15, 12b, 12c). (12) is the revert: the completion is gated on
                              `paid_ceiling_applied` again, which is TRUE for any couponed order, so
                              a 5.00 coupon loses 15.00 of the customer's tax. (12b) is the same
                              revert seen on the SCREEN, whose `includes_tax` flag carried the same
                              wrong signature. (13) drops the discriminator's coupon arm, so a
                              couponed order reads as inclusive. (14) makes the inclusive arm answer
                              `TAX_ON_TOP`, which refunds the shipping a merchant kept under the name
                              of tax. (15) asserts the premise that every branch populates the key.
  `F2`  THE CURRENCY (16).    the denomination check is removed, so a ledger row in USD bounds a
                              ceiling in SYP and a fully owed refund settles at an exchange rate.
  `F3`  THE ZERO BOUND (17-18). (17) is the revert: a bound of 0.00 from a non-nil source applies
                              nothing, so a `paid`/0.00 row beside a NULL total admits the whole
                              goods ceiling. (18) leaves the figure right and the SENTENCE wrong,
                              which is the GAP-316 half.
  `F4`  THE PERMANENT REFUSAL (19-20). (19) removes the arm, so a line return followed by a COD
                              collection makes the rest permanently unrefundable. (20) widens it to
                              every order, which is the `J39`-b gap coming back by another name.
  `F11` THE AUDIT ROW (21).   the ceiling is not cent-aligned, so the payout exceeds the ceiling its
                              own audit row records.

  `F10` THE UNREACHED EXIT (22-23). ADDED ON THE SECOND PASS, AND (22) IS THE ONE THAT CHANGED A
                              TEST. `F10` was dispositioned "not fixed, no reachable client figure"
                              -- a judgement about reachability that nothing checked. The case
                              written to check it drove four order shapes and (22) SURVIVED all
                              four, because every one of them was CLAMPED and so left
                              `boundedByWhatWasPaid()` through the clamp's exit: the case was
                              measuring the clamp, not the alignment. A tail-carrying component sum
                              BELOW the bound is the input that separates them, and the case now
                              asserts that such a shape was reached rather than trusting it.
                              (23) adds a SECOND application caller of `cappedRefundAmount()`,
                              which is the one thing that would reopen `F10`, and proves the census
                              is not vacuous.
  `F7`  THE STALE SENTENCE (24). the refusal at the end of the zero-amount branch names the ORDER
                              TOTAL as the bound again. `J39` replaced that ceiling with the
                              returned goods, so on a PARTIAL return the sentence quoted a figure
                              that is not the limit -- GAP-316 one branch further down.

TWO SURVIVORS, BOTH KEPT WITH THEIR ARGUMENT RATHER THAN DELETED -- deleting a mutation because it
survives is how a mutation report becomes a formality. Every one of the thirteen mutations added for
`F1`-`F4`/`F11`, and all three added for `F7`/`F10`, is CAUGHT.

AND FIVE OF THOSE TWELVE DID NOT APPLY ON THEIR FIRST RUN, which is the harness earning its keep and
worth recording rather than quietly fixing: four anchors were stale (the `F3` fix had split the
clamp's own condition, which mutation 10 anchors on) and the other five were written as Python
DOUBLE-quoted strings containing `\\$`, an invalid escape Python preserves verbatim -- exactly the
failure `mutate.py`'s own docstring records costing six meaningless runs on 2026-11-21. Four reported
`anchor appears 0 times -- NOT APPLIED`. **The fifth was WORSE: mutation 12's REPLACEMENT carried the
literal backslashes, so the mutated PHP did not parse and the run reported CAUGHT on a syntax error
rather than on the gate.** A mutation that reads CAUGHT for the wrong reason is the one failure a
mutation report cannot survive, and only reading each line of the report caught it.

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

  3. **A SURVIVOR AS OF `J49-A` (2026-12-03), AND IT WAS CAUGHT BEFORE THAT. THE CHANGE MADE THE
      MUTATION HARMLESS, WHICH IS A STRENGTHENING AND IS WHY IT IS DECLARED RATHER THAN
      RE-POINTED.** 3 deletes `$amount > 0` from the completion's condition, so a REFUSED request
      reaches the completion. Under the old code that added the order's WHOLE `$tax` to a zero
      amount and turned a refusal into a tax-sized payout -- the reason the mutation exists, and
      it was CAUGHT. The share cannot do that: `min($tax, round(0 * $tax / $taxableBase, 2))` is
      `min($tax, 0.0)`, i.e. **0.00**, so the completed figure is `min(0 + 0, $limit)` = 0.00, the
      `if ($taxAdded > 0)` log does not fire either, and nothing observable changes. The clause is
      now REDUNDANT FOR THE PAYOUT. It is KEPT anyway -- removing a guard because arithmetic
      happens to make it unnecessary is how the arithmetic's next change becomes a defect -- and
      the survivor is recorded here with that argument rather than hidden by re-pointing the
      mutation at something it no longer breaks. 2 and 2c still attack the same condition's other
      two clauses and are both CAUGHT, so the condition is not uncovered.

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

from mutate import Mutation, main  # noqa: E402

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
        'if ($amount > 0 && $wholeOrder && $tax > 0 && $chargeShape === self::CHARGE_TAX_ON_TOP',
        'if ($amount > 0 && $tax > 0 && $chargeShape === self::CHARGE_TAX_ON_TOP',
        FIGURE, 'test_the_completion_refuses_a_tax_arm_a_partial_entitlement_should_not_carry',
    ),
    Mutation(
        '2b THE SAME MUTATION through the DOOR, which cannot see it -- kept, not deleted',
        SERVICE,
        'if ($amount > 0 && $wholeOrder && $tax > 0 && $chargeShape === self::CHARGE_TAX_ON_TOP',
        'if ($amount > 0 && $tax > 0 && $chargeShape === self::CHARGE_TAX_ON_TOP',
        FIGURE, 'test_a_partial_return_acquires_no_tax',
    ),
    Mutation(
        '2c the completion ignores the CHARGE SHAPE, so an inclusive order refunds the kept shipping as tax',
        SERVICE,
        'if ($amount > 0 && $wholeOrder && $tax > 0 && $chargeShape === self::CHARGE_TAX_ON_TOP',
        'if ($amount > 0 && $wholeOrder && $tax > 0',
        FIGURE, 'test_an_inclusive_tax_order_is_not_completed_because_its_goods_already_carry_the_tax',
    ),
    Mutation(
        '3 a REFUSED request is completed, turning a refusal into a tax-sized payout',
        SERVICE,
        'if ($amount > 0 && $wholeOrder && $tax > 0 && $chargeShape === self::CHARGE_TAX_ON_TOP',
        'if ($wholeOrder && $tax > 0 && $chargeShape === self::CHARGE_TAX_ON_TOP',
        FIGURE, 'test_a_signed_request_is_still_refused_and_does_not_become_a_tax_refund',
    ),
    Mutation(
        '3b the completion is not bounded by the ceiling, so it can step over what was PAID',
        SERVICE,
        '$completed = min($amount + $applicable, $limit);',
        '$completed = $amount + $applicable;',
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
        # ANCHORED ON THE DESTRUCTURING AND THE METHOD NAME, NOT ON THE WHOLE STATEMENT. This read
        # the full call including its arguments and went DEAD when `J49`(B) changed the second one
        # from `$orderTotal` to `$recordedTotal` -- the most important mutation in this roster,
        # silently proving nothing from then on. The arguments are left outside the anchor so an
        # argument change cannot kill it again; the trailing `$this->amountActuallyPaid(` keeps the
        # original call's own arguments syntactically attached, so the file still parses and the
        # method's log line still fires -- only the BOUND is reverted, which is the mutation.
        '[$bound, $boundSource] = $this->amountActuallyPaid(',
        '[$bound, $boundSource] = [$orderTotal, self::BOUND_ORDER_TOTAL];\n'
        '        $this->amountActuallyPaid(',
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
        '10 the bound compares raw doubles again (a seventh of consistent orders fire)',
        SERVICE,
        'if ($this->cents($limit) > $this->cents($bound)) {',
        'if ($limit > $bound) {',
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

    # ---- F1, THE COUPON THAT LOST THE TAX --------------------------------------------------- #
    Mutation(
        '12 THE REVERT: the completion is gated on the CLAMP again, so a coupon loses the tax',
        SERVICE,
        'if ($amount > 0 && $wholeOrder && $tax > 0 && $chargeShape === self::CHARGE_TAX_ON_TOP',
        "if ($amount > 0 && $wholeOrder && $tax > 0 && ! (bool) ($entitlement['paid_ceiling_applied'] ?? false)",
        FIGURE, 'test_a_coupon_smaller_than_the_tax_no_longer_loses_the_difference',
    ),
    Mutation(
        '12b the SCREEN carried the same wrong signature, and the revert is visible there too',
        CONTROLLER,
        "'includes_tax' => $entitlement['tax'] > 0\n"
        "                        && $entitlement['whole_order_returned']\n"
        "                        && $entitlement['charge_shape'] === \\App\\Services\\RefundIntegrityService::CHARGE_TAX_ON_TOP\n"
        "                        && (float) ($entitlement['taxable_base'] ?? 0)\n"
        "                            >= (float) ($entitlement['tax'] ?? 0),",
        "'includes_tax' => $entitlement['tax'] > 0 && ! $entitlement['paid_ceiling_applied'],",
        FIGURE, 'test_the_screen_tells_a_couponed_merchant_the_tax_will_be_added',
    ),
    Mutation(
        '12c the revert, seen on the PART-PAID order whose shortfall F1 removed',
        SERVICE,
        'if ($amount > 0 && $wholeOrder && $tax > 0 && $chargeShape === self::CHARGE_TAX_ON_TOP',
        "if ($amount > 0 && $wholeOrder && $tax > 0 && ! (bool) ($entitlement['paid_ceiling_applied'] ?? false)",
        FIGURE, 'test_a_part_paid_order_is_now_completed_up_to_what_arrived',
    ),
    Mutation(
        '13 the discriminator drops its COUPON arm, so a couponed order reads as inclusive',
        SERVICE,
        "if ($excess === $coupon) {\n            return self::CHARGE_TAX_ON_TOP;\n        }",
        '/* mutation: the coupon does not explain the excess */',
        FIGURE, 'test_the_charge_shape_separates_inclusive_pricing_from_a_coupon',
    ),
    Mutation(
        '14 the discriminator calls an INCLUSIVE order tax-on-top, refunding the kept shipping',
        SERVICE,
        'return self::CHARGE_TAX_INSIDE_THE_LINES;',
        'return self::CHARGE_TAX_ON_TOP;',
        FIGURE, 'test_an_inclusive_tax_order_is_not_completed_because_its_goods_already_carry_the_tax',
    ),
    Mutation(
        '15 a branch stops populating the key, which withholds the tax silently',
        SERVICE,
        # THE KEY IS RENAMED RATHER THAN THE WHOLE ELEMENT DELETED, so the anchor stops at the key
        # and never names the call's arguments. This read the full element and went DEAD when
        # `GAP-1100` changed `$shipping` to `$shippingRecorded`. Renaming the key is the same
        # mutation as far as every reader is concerned -- `$entitlement['charge_shape'] ?? ''`
        # answers `''`, the completion is withheld, and the premise case sees the key missing.
        "'charge_shape' => $this->howTheTaxWasCharged(",
        "'charge_shape_removed_by_mutation' => $this->howTheTaxWasCharged(",
        TAX, 'test_every_entitlement_says_how_the_tax_was_charged',
    ),

    # ---- F2, THE CURRENCY-BLIND BOUND ------------------------------------------------------- #
    Mutation(
        '16 the denomination check goes, so a USD ledger row bounds an SYP ceiling',
        SERVICE,
        "if ($orderCurrency !== '' && $ledgerCurrency !== '' && $orderCurrency !== $ledgerCurrency) {",
        'if (false) {',
        FIGURE, 'test_a_converted_order_is_not_bounded_by_a_figure_in_the_old_currency',
    ),

    # ---- F3, THE BOUND THAT WAS NOT APPLIED AT ZERO ----------------------------------------- #
    Mutation(
        '17 THE REVERT: a bound of 0.00 applies nothing, so the goods ceiling stands unbounded',
        SERVICE,
        'return [0.0, self::BASIS_NO_RECORDED_AMOUNT, true];',
        'return [$limit, $basis, false];',
        FIGURE, 'test_no_branch_settles_more_than_the_order_records_as_paid',
    ),
    Mutation(
        '18 the figure is right and the SENTENCE blames the returned goods -- the GAP-316 half',
        SERVICE,
        'if ($this->cents($bound) <= 0) {',
        'if (false) {',
        FIGURE, 'test_the_door_names_the_missing_figure_rather_than_the_returned_goods',
    ),

    # ---- F4, THE PERMANENT REFUSAL ---------------------------------------------------------- #
    Mutation(
        '19 the arm goes, so a line return then a COD collection is permanently unrefundable',
        SERVICE,
        'if (in_array($this->orderPaymentState($order), self::LEDGER_STATES_THAT_RECORD_A_PAYMENT, true)) {',
        'if (false) {',
        FIGURE, 'test_a_line_return_then_a_cod_collection_does_not_make_the_rest_unrefundable',
    ),
    Mutation(
        '20 the arm ignores the ORDER\'s own status, which is the J39-b gap under another name',
        SERVICE,
        'if (in_array($this->orderPaymentState($order), self::LEDGER_STATES_THAT_RECORD_A_PAYMENT, true)) {',
        'if (true) {',
        FIGURE, 'test_f4_does_not_reopen_the_unpaid_order_the_bound_was_written_for',
    ),

    # ---- F11, THE AUDIT ROW THAT CONTRADICTED ITS OWN PAYOUT -------------------------------- #
    Mutation(
        '21 the ceiling is not cent-aligned, so the payout exceeds the limit its audit row names',
        SERVICE,
        'return [$this->centAligned($limit), $basis, false];',
        'return [$limit, $basis, false];',
        FIGURE, 'test_the_payout_never_exceeds_the_ceiling_its_own_audit_row_records',
    ),

    # ---- F7 AND F10, CLOSED ON THE SECOND PASS ---------------------------------------------- #
    Mutation(
        '22 F10: the UNCLAMPED exit stops aligning, which is the exit no earlier case reached',
        SERVICE,
        'return [$this->centAligned($limit), $basis, false];',
        'return [$limit, $basis, false];',
        FIGURE, 'test_f10_the_only_live_caller_of_the_cap_hands_it_a_cent_aligned_ceiling',
    ),
    Mutation(
        '23 F10: a SECOND application caller of the cap appears, which is what the census is for',
        CONTROLLER,
        "$amount = $capped['amount'];",
        "$amount = $capped['amount'];\n"
        "        $unusedF10Probe = app(\\App\\Services\\RefundIntegrityService::class)\n"
        "            ->cappedRefundAmount(1, 1, __METHOD__);",
        FIGURE, 'test_f10_the_only_live_caller_of_the_cap_hands_it_a_cent_aligned_ceiling',
    ),
    Mutation(
        '24 F7: the refusal names the ORDER TOTAL as the bound again, which J39 stopped it being',
        CONTROLLER,
        "'A refund amount must be a positive number, and no greater than the refundable amount shown for this order.',",
        "'A refund amount must be a positive number no greater than the order total.',",
        'tests/Feature/Commerce/RefundRefusalNamesTheCauseTest.php',
        'test_a_refusal_on_a_partial_return_does_not_name_the_order_total_as_the_bound',
    ),

    # ---- J49-A, THE TAX SHARE OF A PARTIAL PAYOUT (2026-12-03) ------------------------------ #
    # The owner ruled that a whole-order physical return does not authorise the order's entire
    # recorded tax on an arbitrary payout. These three attack that repair from its three sides:
    # the share itself, the cap that preserves the shipping-ticked figure, and the basis the share
    # is computed against. (J1) is the REVERT -- it restores exactly the code the ruling names.
    Mutation(
        'J1 THE REVERT: the whole recorded tax is added to any payout again, which is GAP-398',
        SERVICE,
        '$applicable = min($tax, round($amount * $tax / $taxableBase, 2));',
        '$applicable = $tax;',
        FIGURE, 'test_a_partial_payout_on_a_whole_order_return_receives_only_its_own_share_of_the_tax',
    ),
    Mutation(
        'J2 the cap on the recorded tax is dropped, so a payout covering untaxed shipping invents tax',
        SERVICE,
        '$applicable = min($tax, round($amount * $tax / $taxableBase, 2));',
        '$applicable = round($amount * $tax / $taxableBase, 2);',
        # RE-POINTED: this SURVIVED the ruling case, and the arithmetic says it had to -- the
        # ceiling clamps the uncapped share back to the capped figure on every payout the chain
        # can post. The case named here drives the one input that separates them; its docblock
        # carries the derivation.
        FIGURE, 'test_the_tax_share_is_capped_at_the_tax_the_order_actually_recorded',
    ),
    # (J4) IS `F1` OF THE THIRD INDEPENDENT FINANCIAL REVIEW, which found the owner's OWN named
    # regression still reachable through a coupon: `taxable_base` is `goods - coupon`, so a coupon
    # approaching the goods value drives the denominator to 0.01 and the share explodes. Reverting
    # the sanity test on the implied rate restores a measured 21.00 payout on a posted 1.00.
    Mutation(
        'J4 THE REVERT: the implied tax rate is no longer sanity-checked, so a coupon multiplies the tax',
        SERVICE,
        '&& $this->cents($taxableBase) >= $this->cents($tax)) {',
        '&& $taxableBase > 0) {',
        FIGURE, 'test_a_coupon_that_nearly_cancels_the_goods_withholds_the_tax_instead_of_multiplying_it',
    ),
    Mutation(
        'J3 the entitlement stops saying what the tax was charged on, so every completion withholds',
        SERVICE,
        "'taxable_base' => round(max(0.0, $orderTotal - $shippingRecorded - $tax), 2),",
        "'taxable_base' => 0.0,",
        FIGURE, 'test_a_partial_payout_on_a_whole_order_return_receives_only_its_own_share_of_the_tax',
    ),
]

if __name__ == '__main__':
    print(__doc__)
    sys.exit(main(MUTATIONS))
