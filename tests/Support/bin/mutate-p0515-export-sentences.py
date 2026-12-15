#!/usr/bin/env python3
"""
P05-15 — MUTATIONS FOR THE SALES-FILE SENTENCES AND THE FLIPPED COMPARISON.

The fourth one is the reason this row was reopened: a sentence added to a SCREEN with no export
touched. The old assertion (file ⊂ screen) could not fail on it — the row records two commits that
did exactly that and stayed green — so that mutation is the proof the direction flip is real and not
a restatement.

Run from the repository root:  python3 tests/Support/bin/mutate-p0515-export-sentences.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

NOTE = 'app/Support/Reports/ReportFigureNote.php'
CONTROLLER = 'app/Http/Controllers/ReportController.php'
CATEGORY_VIEW = 'resources/views/reports/order_category_chart.blade.php'
SALES_TEST = 'tests/Feature/Reports/SalesExportCarriesEverySentenceOnItsScreenTest.php'
EXPORTS_TEST = 'tests/Feature/Reports/ReportExportsCarryTheScreensCaveatTest.php'

MUTATIONS = [
    Mutation(
        name='the sales files drop the six per-column definitions (the measured defect)',
        path=NOTE,
        old="        $meaning = array_merge(self::salesCardDefinitions(), [__('Payments received over this report\\'s period",
        new="        $meaning = array_merge([], [__('Payments received over this report\\'s period",
        test_file=SALES_TEST,
        filter='test_every_disclosure_on_the_card_is_in_both_sales_files',
    ),
    Mutation(
        name='a null ledger tile drops the definitions with it',
        path=NOTE,
        old="            return self::moneyRowFigures('', self::salesCardDefinitions());",
        new="            return self::moneyRowFigures();",
        test_file=SALES_TEST,
        filter='test_a_file_with_no_ledger_tile_still_states_what_each_money_column_is',
    ),
    Mutation(
        name="the `Orders` definition is dropped from the sales card's set",
        path=NOTE,
        old="            __('Orders') . ': ' . self::ordersPlaced(),\n",
        new="",
        test_file=SALES_TEST,
        filter='test_every_disclosure_on_the_card_is_in_both_sales_files',
    ),
    Mutation(
        name='the product export goes back to the money-only cell, dropping its count qualifier',
        path=CONTROLLER,
        old="        $return['figureNote'] = ReportFigureNote::productRowHint();",
        new="        $return['figureNote'] = ReportFigureNote::orderValueHint();",
        test_file=EXPORTS_TEST,
        filter='test_every_sentence_the_screen_renders_is_in_the_file',
    ),
    Mutation(
        # THE ONE THE OLD ASSERTION COULD NOT CATCH. A disclosure appears on a screen and no export
        # is touched -- the exact history P05-15(5) records. `file ⊂ screen` stays TRUE under this
        # mutation, because the screen only grew.
        name='a screen gains a sentence and no export is touched',
        path=CATEGORY_VIEW,
        old="                                   : \\App\\Support\\Reports\\ReportFigureNote::orderValueHint()\" />",
        new="                                   : \\App\\Support\\Reports\\ReportFigureNote::orderValueHint() . ' This category total leaves out orders with no category recorded against them.\" />",
        test_file=EXPORTS_TEST,
        filter='test_every_sentence_the_screen_renders_is_in_the_file',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
