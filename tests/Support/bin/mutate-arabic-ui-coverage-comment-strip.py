#!/usr/bin/env python3
"""
`ArabicUiCoverageTest`'s comment stripping -- is it load-bearing, and does the census still work?

The gate went RED on the integration branch because `components/ss/choice-group.blade.php`'s
`{{-- --}}` docblock explains the call form a caller must use -- `:hint="__('...')"` -- and this
census scraped the literal `...` out of that sentence and demanded an Arabic translation for an
ellipsis. A gate about translation keys, broken by prose about translation keys.

  M1  the Blade strip removed. Reproduces the red gate exactly.
  M2  the strip widened to eat the whole file -- the failure mode OF THE FIX rather than of the
      defect, and the one that would make this census pass for every surface for ever. Caught by
      the per-surface premise that was already there.

Both are expected to be CAUGHT. No application file is mutated: this is a mutation of a GATE, to
show the gate still measures what it claims after being repaired.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Merchant/ArabicUiCoverageTest.php'

MUTATIONS = [
    Mutation(
        name='M1 the Blade comment strip removed -- the red gate reproduced',
        path=TEST,
        old="                $source = (string) preg_replace('/\\{\\{--.*?--\\}\\}/s', '', $source);",
        new='                /* strip removed */',
        test_file=TEST,
        filter='test_every_phase_02_surface_string_has_an_arabic_translation',
    ),
    Mutation(
        name='M2 the strip widened to eat the whole file -- the failure mode of the fix',
        path=TEST,
        old="                $source = (string) preg_replace('/\\{\\{--.*?--\\}\\}/s', '', $source);",
        new="                $source = '';",
        test_file=TEST,
        filter='test_every_surface_is_scanned_and_yields_strings',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
