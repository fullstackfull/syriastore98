#!/usr/bin/env python3
"""
P01-C5 / P01-E4 / P01-G5 — RE-ASSESSING THE ACCEPTANCE CRITERION THAT STILL READS **FAIL**.

`PHASE-01-FINAL-DECISION-REPORT.md` marks C5 FAIL and names TWO mechanisms, not one:

    "`OrderRefundController::restorationPlan()` applies its read-side bound **only** in the
     `$counted = true` pass; when no counted line fits, the `$counted = false` pass places the entry
     on any line of the same product with no bound at all — and that state is ordinary (a product on
     two lines). `unitsLostByProduct()` returns `null`, i.e. no clamp, in the same shape."

E4 is PARTIAL "for the reason given at C5" and G5 is FAIL "C5 / E4", so all three rest on these two
mechanisms. `P01-C5`'s own `Actual behaviour` says *"I did not re-read `restorationPlan()` in this
pass"* — so the row is stale by inspection, and this script is the part that makes re-reading it
evidence instead of an opinion.

BOTH MECHANISMS ARE CLOSED IN THE SOURCE, and these mutations restore each defect exactly as the
report describes it and require the suite to say so:

  * `restorationPlan()` now computes `$hasCounter` and iterates `[true]` when any line of the
    product carries a counter, so the unbounded legacy pass is reachable ONLY when NO line of that
    product has one. The mutation puts `[true, false]` back unconditionally.
  * `unitsLostByProduct()` now treats an existing counter as authoritative — the sum over the
    counted lines bounds the product and legacy siblings contribute nothing. The mutation restores
    "any legacy line makes the product unknown", which is the `null`-no-clamp shape.

A DISCHARGE WITHOUT THIS IS A LABEL CHANGE. The tests named below already existed and already
passed; what was missing is proof that they FAIL against the defect the report recorded. That is the
difference between re-assessing the criterion and agreeing with it.

Run from the repository root:
  python3 tests/Support/bin/mutate-p01-c5-restoration-bound.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/OrderRefundController.php'
BY_PRODUCT = 'tests/Feature/Security/RefundRestoreByProductTest.php'
NET_ZERO = 'tests/Feature/Security/ReturnRestoresExactlyWhatWasTakenTest.php'

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # Mechanism 1 — restorationPlan()'s unbounded legacy pass, restored verbatim.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='restorationPlan(): the legacy pass is unbounded again (the exact C5 FAIL mechanism)',
        path=CONTROLLER,
        old='            foreach ($hasCounter ? [true] : [true, false] as $counted) {',
        new='            foreach ([true, false] as $counted) {',
        test_file=BY_PRODUCT,
        filter='test_an_oversized_record_cannot_escape_the_counter_onto_a_legacy_sibling_line',
    ),
    Mutation(
        name='restorationPlan(): the counted bound itself is dropped',
        path=CONTROLLER,
        old="                    if ($counted && $units > (int) $line['refunded_qty']) {",
        new='                    if (false) {',
        test_file=BY_PRODUCT,
        filter='test_a_record_larger_than_what_the_line_lost_is_refused_and_changes_nothing',
    ),
    Mutation(
        name='restorationPlan(): an entry that fits nowhere is placed instead of refused',
        path=CONTROLLER,
        old='            if (! $placed) {\n                return null;\n            }',
        new='            if (false) {\n                return null;\n            }',
        test_file=BY_PRODUCT,
        filter='test_a_record_naming_a_product_that_is_not_on_the_order_is_refused_and_changes_nothing',
    ),

    # ---------------------------------------------------------------------------------------------
    # Mechanism 2 — unitsLostByProduct() returning null, i.e. no clamp, for the same shape.
    # ---------------------------------------------------------------------------------------------
    # NOTE — THIS MUTATION WAS WRONG TWICE, AND THE SECOND REASON IS A PHP TRAP WORTH RECORDING.
    #
    # FORM 1 added `else { unset($counted[$key]); }` inside the line loop. The fixture's legacy line
    # is at index 0 and the counted line at index 1, so the counted line re-added the key and the
    # clamp was never removed: an ORDER-DEPENDENT edit that changed nothing for this fixture.
    #
    # FORM 2 recomputed legacy-ness in the final loop but compared `(string) $probe['product_id']`
    # against `$key` with `===`. **`array_keys()` returns INT 1 for the key `"1"`** — PHP coerces
    # numeric string array keys to integers — so the comparison was `"1" === 1`, always false, and
    # `$anyLegacy` could never become true. Measured, not guessed: a temporary `Log::warning` inside
    # the mutated method read `{"key":1,"anyLegacy":false,"counted":1}` while the fixture's line 0
    # plainly carries no `refunded_qty`. The production line this replaces is unaffected because it
    # uses `array_key_exists($key, $counted)`, which coerces both sides the same way.
    #
    # Both forms reported SURVIVED, i.e. "the test cannot see the defect", when the truth was "the
    # edit did not introduce the defect". A mutation that does not change behaviour is the first way
    # CLAUDE.md says a mutation run lies, and it lies in the direction that invents a test gap.
    # Restoring the defect faithfully means making the product unknown whenever ANY line of it is
    # legacy, whatever the order, which is what the original code did.
    Mutation(
        name='unitsLostByProduct(): a legacy sibling makes the product unknown again (no clamp)',
        path=CONTROLLER,
        old="            $lost[$key] = array_key_exists($key, $counted) ? $counted[$key] : null;",
        new="            $anyLegacy = false;\n"
            "            foreach (is_array($lines) ? $lines : [] as $probe) {\n"
            "                if (is_array($probe) && (string) ($probe['product_id'] ?? '') === (string) $key\n"
            "                    && ! array_key_exists('refunded_qty', $probe)) {\n"
            "                    $anyLegacy = true;\n"
            "                }\n"
            "            }\n"
            "            $lost[$key] = (! $anyLegacy && array_key_exists($key, $counted)) ? $counted[$key] : null;",
        test_file=BY_PRODUCT,
        filter='test_restock_cannot_escape_the_counter_when_a_sibling_line_is_legacy',
    ),
    Mutation(
        name='unitsLostByProduct(): the clamp is removed for every product',
        path=CONTROLLER,
        old="            $lost[$key] = array_key_exists($key, $counted) ? $counted[$key] : null;",
        new='            $lost[$key] = null;',
        test_file=BY_PRODUCT,
        filter='test_restock_cannot_give_back_more_than_the_line_lost',
    ),

    # ---------------------------------------------------------------------------------------------
    # The criterion's own words — "restore EXACTLY what the order took … per-line, and only within
    # the owning store" — measured end to end rather than at the two mechanisms.
    # ---------------------------------------------------------------------------------------------
    # NOTE — THE FIRST FORM OF THIS MUTATION SURVIVED, AND AGAIN THE MUTATION WAS WRONG. It
    # loosened the counted bound (`+ 1000`), but the counted line is still the ONLY counted line of
    # that product, so placement could not move: the mutation was unable to change behaviour for
    # this fixture rather than the test being unable to see it. What this case really pins is the
    # counted-versus-legacy DISCRIMINATOR, so that is what is mutated — dropping it lets the entry
    # land on the first line of the product, which is the wrong variant.
    Mutation(
        name='the per-line identity goes, so a return lands on the wrong line of the same product',
        path=CONTROLLER,
        old="                        || array_key_exists('refunded_qty', $line) !== $counted) {",
        new='                        || false) {',
        test_file=BY_PRODUCT,
        filter='test_two_lines_of_one_product_are_told_apart_by_which_of_them_lost_units',
    ),
    # NOTE — THE FIRST FORM OF THIS MUTATION SURVIVED BECAUSE IT WAS AIMED AT THE WRONG DOOR.
    # It was filtered on `ReturnRestoresExactlyWhatWasTakenTest::
    # test_a_merchant_admin_shaped_line_is_refused_and_nothing_moves`, which drives the order-RETURN
    # path -- `restorationPlan()` is not on it at all, so no edit to this method could ever be seen.
    # Re-aimed at a case that really drives the refund door's entry validation.
    Mutation(
        name='restorationPlan(): an unusable recorded quantity is accepted instead of refused',
        path=CONTROLLER,
        old="            if ($productId === null || ! is_scalar($productId) || ! is_numeric($units) || (float) $units != (int) $units || (int) $units <= 0) {",
        new='            if (false) {',
        test_file=BY_PRODUCT,
        filter='test_a_negative_or_unusable_recorded_quantity_cannot_shrink_the_order',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
