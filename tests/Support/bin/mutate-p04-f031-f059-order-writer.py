#!/usr/bin/env python3
"""
P4-F031 / P4-F059 -- are both fixes load-bearing, and does the suite refuse the WRONG ones?

Failing-first was 6 of 12 red, three cases per finding. The mutations add the wrong fixes:

  M1  the operator refusal removed. P4-F031.
  M2  the refusal keyed on BEING an operator rather than on having chosen no store -- the fix that
      satisfies M1's case and breaks Owner Decision 7's second clause, which requires a SELECTED
      operator to keep working.
  M3  the refusal moved INSIDE the transaction, after the stock loop. The order is rolled back, so
      the row-count case still passes -- but the decrement has already been logged and the
      evidence written. Caught by the stock case, which is why that case is separate.
  M4  the P4-F059 gate inverted to `!= 1`, so tracked products stop being checked and untracked
      ones start. Catches a fix that reads the condition backwards.
  M5  the P4-F059 gate removed. The finding.
  M6  the availability flag dropped instead of the gate -- `requireAvailability: false` for
      everything, which "fixes" the untracked case by letting a TRACKED product oversell. This is
      the dangerous wrong fix and the one a careless reading produces. IT FIRST SURVIVED, against
      the `not_allow` fixture: `mustNotOversell()` applies the same predicate anyway, so that case
      was passing for a second reason. It is now driven against a BACKORDER-ALLOWED product, where
      `requireAvailability` is the only thing refusing.

All six are expected to be CAUGHT.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CTRL = 'app/Http/Controllers/OrderController.php'
TEST = 'tests/Feature/Commerce/ManualOrderStoreResolutionTest.php'

OPERATOR_GATE = """    if ($ssCaller !== null
        && \\App\\Policies\\UserPolicy::isOperator($ssCaller)
        && empty($ssCaller->current_store)) {

        return redirect()->back()->with(
            'error',
            __('Select a store before creating an order.')
        );
    }"""

MUTATIONS = [
    Mutation(
        name='M1 the operator refusal removed',
        path=CTRL,
        old=OPERATOR_GATE,
        new='    /* removed */',
        test_file=TEST,
        filter='test_an_operator_who_chose_no_store_cannot_create_an_order',
    ),
    Mutation(
        name='M2 the refusal keyed on BEING an operator rather than on having chosen no store',
        path=CTRL,
        old='        && empty($ssCaller->current_store)) {',
        new='        && true) {',
        test_file=TEST,
        filter='test_an_operator_who_selected_a_store_can_still_create_an_order',
    ),
    Mutation(
        name='M3 the refusal moved inside the transaction, after the stock loop',
        path=CTRL,
        old=OPERATOR_GATE,
        new="""    if (false) {
        return redirect()->back()->with('error', __('Select a store before creating an order.'));
    }""",
        test_file=TEST,
        filter='test_an_operator_who_chose_no_store_does_not_decrement_store_ones_stock',
    ),
    Mutation(
        name='M4 the P4-F059 gate inverted',
        path=CTRL,
        old='                if ($product->track_stock == 1) {\n                    $productDecrement = $this->stockService()->decrementProductStock(',
        new='                if ($product->track_stock != 1) {\n                    $productDecrement = $this->stockService()->decrementProductStock(',
        test_file=TEST,
        filter='test_a_tracked_product_still_has_its_stock_decremented',
    ),
    Mutation(
        name='M5 the P4-F059 gate removed',
        path=CTRL,
        old='                if ($product->track_stock == 1) {\n                    $productDecrement = $this->stockService()->decrementProductStock(',
        new='                if (true) {\n                    $productDecrement = $this->stockService()->decrementProductStock(',
        test_file=TEST,
        filter='test_an_untracked_product_can_be_ordered_from_the_manual_screen',
    ),
    Mutation(
        name='M6 the availability flag dropped instead of the gate -- a TRACKED product may oversell',
        path=CTRL,
        old="""                if ($product->track_stock == 1) {
                    $productDecrement = $this->stockService()->decrementProductStock(
                        $product,
                        $qty,
                        false,
                        true
                    );""",
        new="""                if (true) {
                    $productDecrement = $this->stockService()->decrementProductStock(
                        $product,
                        $qty,
                        false,
                        false
                    );""",
        test_file=TEST,
        filter='test_a_shortfall_is_still_refused_when_the_product_allows_backorder',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
