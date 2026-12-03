#!/usr/bin/env python3
r"""
MUTATION PROOF for the two census FIGURES corrected on 2026-12-03, and specifically for the hazard
a figure correction introduces: the note explaining the correction can become the thing the parser
reads.

`ProductLineKeySpellingCensusTest` parses its six figures out of two docblocks with
`/`(key)` = (\d+)/` over the WHITESPACE-FLATTENED source, and assigns into `$stated[$key]` as it
goes -- so the LAST match in the file wins. Both corrections added a prose note beside the figure
they corrected. A note that happened to write `` `final_price` = 57 `` while explaining the move
from 57 would therefore have become the parsed value, and the test would have gone green against
the OLD number with the new one sitting one line above it. Writing "57 -> 59" rather than
"`final_price` = 57" is what avoids it, and these mutations are what prove the parser is reading
the canonical statement rather than the note.

EACH QUOTING FILE IS MUTATED SEPARATELY, because the test compares both docblocks against the
CENSUS and not against each other -- two copies agreeing with one another is exactly how a
duplicated figure survives, as that file's own docblock says. A single mutation would prove one
copy is checked and say nothing about the other.

The third is `UnescapedOutputCensusTest`'s Blade-file count, mutated back to its stale value. That
one needs no parser argument; it is here so the two corrections of the day are proved by the same
instrument rather than one being taken on trust.

Run from the repository root:
  python3 tests/Support/bin/mutate-g1-census-figure-ratchets.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

READER = 'app/Support/TopSellersByRevenue.php'
ACCURACY = 'tests/Feature/Merchant/TopSellersRevenueAccuracyTest.php'
LINE_KEY_TEST = 'tests/Unit/Metrics/ProductLineKeySpellingCensusTest.php'
UNESCAPED_TEST = 'tests/Unit/Security/UnescapedOutputCensusTest.php'

LINE_KEY_CASE = 'test_each_quoting_docblock_states_the_census_it_was_measured_from'
TOTALS_CASE = 'test_the_totals_this_file_states_are_the_measured_ones'

MUTATIONS = [
    Mutation(
        name="the reader's own docblock states the stale `final_price`",
        path=READER,
        old='`final_price` = 59',
        new='`final_price` = 57',
        test_file=LINE_KEY_TEST,
        filter=LINE_KEY_CASE,
    ),
    Mutation(
        name='the accuracy test docblock states the stale `final_price`',
        path=ACCURACY,
        old='`final_price` = 59',
        new='`final_price` = 57',
        test_file=LINE_KEY_TEST,
        filter=LINE_KEY_CASE,
    ),
    Mutation(
        name='the Blade-file ceiling goes back to its stale value',
        path=UNESCAPED_TEST,
        old='assertSame(1375, count(Census::bladeFiles',
        new='assertSame(1374, count(Census::bladeFiles',
        test_file=UNESCAPED_TEST,
        filter=TOTALS_CASE,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
