#!/usr/bin/env python3
"""
MUTATION PROOF for `P2.5-E-03` / D-42.3's closure record — the "display only" boundary.

A test that passes the first time it is run is the one to be suspicious of, and all five of these
did. Each mutation below is a way the boundary could be crossed without anyone noticing, and the
list is deliberately weighted towards the SAFE-SET assertions: a whitelist that lets an unthought-of
property through is the census failure CLAUDE.md records, so the mutations add properties rather
than remove them.

BOTH HALVES OF THE NAMED THRESHOLD CORRECTION are mutated, because that is the point of the
assertion: the ledger records the money half as the fix, and a test checking only that half would
pass through an order count silently acquiring decimals -- the same class of silent
re-interpretation the correction removed.

Run from the repository root:  python3 tests/Support/bin/mutate-p25-e03-money-display-boundary.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Ui/MoneyDisplayOnlyBoundaryTest.php'
DS = 'public/css/store-syria-ds.css'
FILTER = 'app/Support/Customers/CustomerListFilter.php'
FINANCE = 'resources/views/finance/index.blade.php'
ADOPTION = 'tests/Unit/Ui/FinanceMoneyFiguresTest.php'

DECLARE = 'test_the_money_classes_declare_nothing_that_could_change_a_number'
NO_PHP = 'test_no_application_code_names_a_money_display_class'
PERSIST = 'test_the_finance_money_views_persist_nothing'
THRESHOLD = 'test_the_named_threshold_correction_is_still_exactly_two_sided'
PREMISE = 'test_premise_the_two_money_test_classes_this_record_cites_exist'

MUTATIONS = [
    # ---- the safe set: a money class acquiring something that is not presentation ------------
    Mutation(
        name='a money class starts hiding content (`display: none` is not a faithful representation)',
        path=DS,
        old='.ss-money { font-variant-numeric: tabular-nums; }',
        new='.ss-money { font-variant-numeric: tabular-nums; display: none; }',
        test_file=TEST,
        filter=DECLARE,
    ),
    Mutation(
        name='a money class starts REPLACING the figure through `content`',
        path=DS,
        old='.ss-money--debit  { color: var(--ss-danger-fg); }',
        new='.ss-money--debit  { color: var(--ss-danger-fg); content: "0.00"; }',
        test_file=TEST,
        filter=DECLARE,
    ),
    Mutation(
        name='a fourth money class arrives unexamined',
        path=DS,
        old='.ss-money--debit  { color: var(--ss-danger-fg); }',
        new='.ss-money--debit  { color: var(--ss-danger-fg); }\n.ss-money--rounded { color: var(--ss-fg); }',
        test_file=TEST,
        filter=DECLARE,
    ),
    Mutation(
        name='`.ss-money` loses tabular figures, so a column of money stops lining up',
        path=DS,
        old='.ss-money { font-variant-numeric: tabular-nums; }',
        new='.ss-money { color: var(--ss-fg); }',
        test_file=TEST,
        filter=DECLARE,
    ),

    # ---- application code branching on a DISPLAY class ---------------------------------------
    Mutation(
        name='application code branches on a money display class',
        path=FILTER,
        old="        $threshold = $field === 'No. of Orders' ? (int) $value : (float) $value;",
        new="        $tone = 'ss-money--credit';\n"
            "        $threshold = $field === 'No. of Orders' ? (int) $value : (float) $value;",
        test_file=TEST,
        filter=NO_PHP,
    ),

    # ---- a money view persisting --------------------------------------------------------------
    Mutation(
        name='a finance money view persists',
        path=FINANCE,
        # A UNIQUE ANCHOR. `<div class="card-body">` occurs SIX times in that view and mutate.py
        # refuses a non-unique anchor rather than silently changing the first -- its recorded
        # failure #1, which fired on the first draft of this list.
        old="@section('content')",
        new="@section('content')\n    @php $transactions->first()?->save(); @endphp",
        test_file=TEST,
        filter=PERSIST,
    ),

    # ---- the named correction, BOTH halves ----------------------------------------------------
    Mutation(
        name='the MONEY half reverts: "Equal 300.50" silently answers "Equal 300" again',
        path=FILTER,
        old="$threshold = $field === 'No. of Orders' ? (int) $value : (float) $value;",
        new="$threshold = (int) $value;",
        test_file=TEST,
        filter=THRESHOLD,
    ),
    Mutation(
        name='the COUNT half breaks: a whole-number question acquires decimals',
        path=FILTER,
        old="$threshold = $field === 'No. of Orders' ? (int) $value : (float) $value;",
        new="$threshold = (float) $value;",
        test_file=TEST,
        filter=THRESHOLD,
    ),
    Mutation(
        name='the boundary statement is removed from the one site that reinterprets a money value',
        path=FILTER,
        old='IT DOES NOT CHANGE THE MONEY',
        new='It is unchanged',
        test_file=TEST,
        filter=THRESHOLD,
    ),

    # ---- the premise --------------------------------------------------------------------------
    Mutation(
        name='the adoption census stops naming one of the three finance screens',
        path=ADOPTION,
        # Also a unique anchor: the bare slug appears twice (the file list and a message).
        old="        'resources/views/finance/unreconciled-captures.blade.php',",
        new="        'resources/views/finance/some-other-screen.blade.php',",
        test_file=TEST,
        filter=PREMISE,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
