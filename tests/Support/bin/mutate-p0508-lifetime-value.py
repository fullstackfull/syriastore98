#!/usr/bin/env python3
"""
P05-08 — MUTATIONS FOR "WHICH FIGURE IS CUSTOMER LIFETIME VALUE".

The change under test adds no arithmetic: it names the collected figure as the lifetime-value one
and makes the sentence under `Order Value` point at it. So every mutation here removes or redirects
a SENTENCE, and what has to be caught is a surface going silent on the question -- which is the
failure mode `ANA-008` is about and the one a value-only test cannot see.

Run from the repository root:  python3 tests/Support/bin/mutate-p0508-lifetime-value.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TILES = 'app/Support/Customers/CustomerMoneyTiles.php'
TEST = 'tests/Feature/Customers/CustomerMoneySurfacesTest.php'

LIFETIME = (
    "            . __('This figure covers all time, so it is this customer\\'s lifetime value: "
    "what one customer is worth is answered by the payments they settled, not by the value of the "
    "orders they placed.');"
)

POINTER = (
    "            . __('A customer\\'s lifetime value is the :figure figure, which reads the "
    "financial record; this one does not.', [\n"
    "                'figure' => __('Payments collected'),\n"
    "            ]);"
)

MUTATIONS = [
    Mutation(
        name='the lifetime-value sentence is dropped from the collected figure',
        path=TILES,
        old=LIFETIME,
        new="            . '';",
        test_file=TEST,
        filter='test_the_collected_figure_is_named_as_the_lifetime_value_one',
    ),
    Mutation(
        name='the same, measured on the RENDERED timeline rather than on the producer',
        path=TILES,
        old=LIFETIME,
        new="            . '';",
        test_file=TEST,
        filter='test_the_timeline_prints_the_lifetime_value_sentence',
    ),
    Mutation(
        name='the collected TILE stops carrying the sentence the producer still returns',
        path=TILES,
        old="                self::lifetimeValueHint(),",
        new="                __('Money this customer actually handed over, from the financial record. Includes payments that were later cancelled or refunded, so it is a history of collection and not a balance.'),",
        test_file=TEST,
        filter='test_the_lifetime_value_sentence_reaches_the_collected_tile',
    ),
    Mutation(
        name='`Order Value` stops pointing at the figure that answers the question',
        path=TILES,
        old=POINTER,
        new="            . '';",
        test_file=TEST,
        filter='test_the_order_value_caveat_points_at_the_lifetime_value_figure',
    ),
    Mutation(
        name='the pointer names the wrong figure (Order Value sends the merchant to itself)',
        path=TILES,
        old="                'figure' => __('Payments collected'),",
        new="                'figure' => __('Order Value'),",
        test_file=TEST,
        filter='test_the_order_value_caveat_points_at_the_lifetime_value_figure',
    ),
    Mutation(
        name='the window is no longer stated, so the figure is a lifetime value of nothing in particular',
        path=TILES,
        old="This figure covers all time, so it is this customer\\'s lifetime value:",
        new="This figure is this customer\\'s lifetime value:",
        test_file=TEST,
        filter='test_the_collected_figure_is_named_as_the_lifetime_value_one',
    ),
    Mutation(
        name="`Order Value`'s own pre-existing caveat is lost while the new sentence stays",
        path=TILES,
        old="        return __('The value of this customer\\'s orders, before any payment is considered. Cancelled, refunded and unpaid orders are all counted in full, so this is not money received.')",
        new="        return __('The value of this customer\\'s orders.')",
        test_file=TEST,
        filter='test_total_spend_now_carries_the_line_saying_it_is_not_money_received',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
