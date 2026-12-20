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

ALL THREE ANCHORS WERE DEAD BY 2026-12-16 -- THE WHOLE BATTERY, WHICH IS THE SHARPEST FORM OF THE
HAZARD IT WAS WRITTEN ABOUT. Every arm here quotes a FIGURE, and a figure is the thing in this
repository most certain to move: `final_price` went 59 -> 64 in both quoting docblocks as later
slices changed the census, and the `bladeFiles` ceiling went 1375 -> 1466 across several merges.
So the battery that exists to prove a figure ratchet can fail had itself stopped landing a single
mutation, and nothing said so -- a full run would have printed three SURVIVED, which reads as
"three weak assertions" rather than "three anchors that never arrived". Re-pointed at the figures
as they stand; each `new` is still a STALE value, which is the claim, and none of the three
assertions changed. A battery keyed on figures must be re-pointed by whatever moves one.

AND THE RE-POINTED RUN TAUGHT A SEPARATE LESSON WORTH MORE THAN THE REPAIR: A MUTATION RUN OVER AN
ALREADY-RED CASE REPORTS **CAUGHT** FOR EVERY ARM. `run()` decides caught from the exit status, so
if the filtered case is failing before any mutation is applied, every mutation "passes" and the
battery prints ALL CAUGHT over a measurement that never happened. Measured here on 2026-12-16:
`ProductLineKeySpellingCensusTest::test_each_quoting_docblock_states_the_census_it_was_measured_
from()` was ALREADY RED at `64f98ed94` -- `product_id` stated 221 against a measured 222 and
`variant_id` 105 against 106, two figures another lane's merge moved -- and that assertion walks
`KEYS` in order, failing at `product_id` before it ever reads `final_price`. So the first run of the
two arms above printed CAUGHT while proving nothing at all. Re-run with those two figures corrected
locally (reverted afterwards, both files byte-identical): still ALL CAUGHT, and the assertion counts
rose 3 -> 5 and 3 -> 12, which is the evidence -- the case now gets FURTHER before the mutation stops
it. **A green baseline is a precondition of a mutation run, not a formality**, and this battery
cannot see that for itself. `mutate-p03-acc05-dispositions-ratchet.py` asserts its baseline before
mutating and prints `PRECONDITION FAILED`; rosters driven by `mutate.run()` do not.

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
        old='`final_price` = 64',
        new='`final_price` = 57',
        test_file=LINE_KEY_TEST,
        filter=LINE_KEY_CASE,
    ),
    Mutation(
        name='the accuracy test docblock states the stale `final_price`',
        path=ACCURACY,
        old='`final_price` = 64',
        new='`final_price` = 57',
        test_file=LINE_KEY_TEST,
        filter=LINE_KEY_CASE,
    ),
    Mutation(
        name='the Blade-file ceiling goes back to its stale value',
        path=UNESCAPED_TEST,
        old='assertSame(1467, count(Census::bladeFiles',
        new='assertSame(1466, count(Census::bladeFiles',
        test_file=UNESCAPED_TEST,
        filter=TOTALS_CASE,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
