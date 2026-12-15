#!/usr/bin/env python3
"""
MUTATION PROOF for `ANA-006(c)` -- the variant `cost_price` write path (2026-12-13).

WHY THIS ROSTER EXISTS AND NOT JUST A REVERT. Reverting the whole change turns four of the twelve
cases in `ProductCostPriceUpdateTest` red, which proves the four that assert a cost is WRITTEN. It
proves nothing about the three that assert the write's SHAPE -- the presence guard, the create
coalesce and the `numeric` rule -- because those three pass before the change as well: before it,
nothing was written at all, so "the cost did not change" was true for the wrong reason.

AND ONE OF THEM REALLY WAS PASSING FOR THE WRONG REASON, WHICH IS THE WHOLE ARGUMENT FOR RUNNING
THIS. Mutation 2 below replaces the presence guard with an unconditional
`$product->cost_price = $request->cost_price;`. On the first run it SURVIVED. Measured cause: with
no cost in the payload the unconditional write puts NULL into a `decimal(15,2) NOT NULL` column,
the request answers **HTTP 500**, and because nothing is written the stored cost is still 40 -- the
value the case asserts. The case was strengthened to assert that the save SUCCEEDED (200, and the
rest of the payload landed) before reading the cost, and the mutation is now caught. A reverted
guard that leaves the figure intact BY BREAKING THE WHOLE SAVE is the exact shape this project's
stricter TDD rule exists to find.

THE BLADE HALF IS MUTATED SEPARATELY AND PER TEMPLATE. `create.blade.php` and `edit.blade.php` are
two thousand-line templates with the same field in them, and this phase has already produced three
defects that existed on one and not the other. A fix applied to one reads as done.

EDIT'S ON-LOAD BLOCK IS ITS OWN MUTATION, because an existing variant product opens with the switch
ALREADY on: the `change` handler never fires, so a fix in the handler alone leaves every merchant
who opens an existing variant product looking at the pre-fix screen.

Run from the repository root:  python3 tests/Support/bin/mutate-ana006c-variant-cost.py
`--check` asks the two static questions (anchor live, filter names a real method) without running
anything; `Tests\\Unit\\Ui\\VariantCostFieldStaysVisibleTest` calls it, so a change that kills an
anchor is reported by the suite instead of silently making this file measure nothing.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

CONTROLLER = 'app/Http/Controllers/ProductController.php'
CREATE = 'resources/views/product/create.blade.php'
EDIT = 'resources/views/product/edit.blade.php'

WRITE_TEST = 'tests/Feature/Commerce/ProductCostPriceUpdateTest.php'
UI_TEST = 'tests/Unit/Ui/VariantCostFieldStaysVisibleTest.php'

MUTATIONS = [
    # ---- the write path ----------------------------------------------------------------------
    Mutation(
        name='the update rule loses `numeric` (a non-numeric cost reaches the column)',
        path=CONTROLLER,
        old="                    'cost_price' => 'nullable|numeric|min:0',\n                ];",
        new="                    'cost_price' => 'nullable',\n                ];",
        test_file=WRITE_TEST,
        filter='test_a_variant_products_non_numeric_cost_is_refused_and_changes_nothing',
    ),
    Mutation(
        name='the update write becomes unconditional (0 over a recorded cost -- the one that survived first)',
        path=CONTROLLER,
        old=("                if ($request->cost_price !== null && $request->cost_price !== '') {\n"
             "                    $product->cost_price = $request->cost_price;\n"
             "                }"),
        new='                $product->cost_price = $request->cost_price;',
        test_file=WRITE_TEST,
        filter='test_an_absent_cost_leaves_a_variant_products_recorded_cost_alone',
    ),
    Mutation(
        name='the create write loses its coalesce (NULL into a NOT NULL column)',
        path=CONTROLLER,
        old=("                        $product->cost_price = ($request->cost_price === null || $request->cost_price === '')\n"
             "                            ? 0\n"
             "                            : $request->cost_price;"),
        new='                        $product->cost_price = $request->cost_price;',
        test_file=WRITE_TEST,
        filter='test_a_variant_product_can_be_created_with_no_cost_at_all',
    ),
    Mutation(
        name='the update rule gains `lte:price` (every real variant cost refused -- the defect in a rule costume)',
        path=CONTROLLER,
        old="                    'cost_price' => 'nullable|numeric|min:0',\n                ];",
        new="                    'cost_price' => 'nullable|numeric|min:0|lte:price',\n                ];",
        test_file=WRITE_TEST,
        filter='test_a_variant_products_cost_above_the_parent_rows_zero_price_is_still_accepted',
    ),

    # ---- the template half, one template at a time ---------------------------------------------
    Mutation(
        name='create.blade.php puts the cost field back in the hidden weight column',
        path=CREATE,
        old='<div class="col-md-6 col-12 product-cost">',
        new='<div class="col-md-6 col-12 product-weight">',
        test_file=UI_TEST,
        filter='test_the_cost_column_is_not_hidden_with_the_weight_column',
    ),
    Mutation(
        name='edit.blade.php puts it back (a fix live on one of a pair reads as done)',
        path=EDIT,
        old='<div class="col-md-6 col-12 product-cost">',
        new='<div class="col-md-6 col-12 product-weight">',
        test_file=UI_TEST,
        filter='test_the_cost_column_is_not_hidden_with_the_weight_column',
    ),
    Mutation(
        name="edit.blade.php's ON-LOAD block stops dropping the required attribute",
        path=EDIT,
        old=("                $('.cost-price-required').hide();\n"
             "                $('#cost_price').removeAttr('required');\n"
             "            }"),
        new='            }',
        test_file=UI_TEST,
        filter='test_the_edit_screen_handles_a_product_that_is_already_a_variant_product',
    ),
    Mutation(
        name='nothing restores the marker when variant mode is switched off (create)',
        path=CREATE,
        old="      $('.cost-price-required').show();                 // ANA-006(c)",
        new='',
        test_file=UI_TEST,
        filter='test_turning_the_switch_off_puts_both_back',
    ),
    Mutation(
        name='the help text promises the simple branch rules again (edit)',
        path=EDIT,
        old='What the item costs you, and never shown to customers.',
        new='What the item costs you. Required, cannot exceed the price, and never shown to customers.',
        test_file=UI_TEST,
        filter='test_the_help_text_does_not_promise_the_simple_branch_rules',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
