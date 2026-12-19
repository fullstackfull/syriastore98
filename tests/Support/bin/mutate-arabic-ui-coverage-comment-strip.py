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

# THE STRIP MOVED OUT OF THE TEST AND THIS BATTERY DID NOT FOLLOW IT, SO BOTH ARMS -- THE WHOLE
# BATTERY -- MATCHED ZERO TIMES. The extraction was lifted into `Tests\Support\
# ExtractsTranslationKeys` when `PanelSurfaceTranslationCensusTest` became a second reader of it,
# and the `preg_replace('/\{\{--.*?--\}\}/s', ...)` line both mutations quoted went with it --
# comment stripping now happens one layer further down still, inside
# `StripsSourceComments::sourceWithoutComments()`. Re-pointed 2026-12-16 at the one line that
# decides whether this census reads comments at all. Both claims are unchanged: M1 still
# reproduces the red gate by letting prose back into the scan, M2 still removes everything.
#
# NOT `StripsSourceComments` ITSELF, deliberately: that trait is used across the suite, so a
# mutation there would redden far more than the case under test and would prove nothing about
# THIS census. The call site is the narrowest text that carries the claim.
# RE-POINTED AGAIN 2026-12-16, AND BY AN ADDITION RATHER THAN A MOVE, WHICH IS THE HALF NOBODY
# EXPECTS. `GAP-642` widened this trait with `everyTranslatableCallIn()` for a whole-tree census,
# and that method opens with the IDENTICAL line -- so the anchor stopped occurring exactly once and
# both arms of this battery changed zero bytes while `run()` reported SURVIVED.
# `MutationHarnessAnchorsResolveTest` caught it; nothing in the diff that broke it was a harness.
# The anchor now carries the `preg_match_all(` that follows it in `translationKeysIn()` ALONE, so it
# names the strip this census actually depends on and a third reader of the trait cannot collide
# with it. The claims are unchanged.
EXTRACTOR = 'tests/Support/ExtractsTranslationKeys.php'
STRIP = (
    '        $source = $this->sourceWithoutComments($absolutePath);\n'
    '\n'
    '        preg_match_all('
)
STRIP_RAW = "        $source = (string) file_get_contents($absolutePath);\n\n        preg_match_all("
STRIP_EMPTY = "        $source = '';\n\n        preg_match_all("

MUTATIONS = [
    Mutation(
        name='M1 the Blade comment strip removed -- the red gate reproduced',
        path=EXTRACTOR,
        old=STRIP,
        new=STRIP_RAW,
        test_file=TEST,
        filter='test_every_phase_02_surface_string_has_an_arabic_translation',
    ),
    Mutation(
        name='M2 the strip widened to eat the whole file -- the failure mode of the fix',
        path=EXTRACTOR,
        old=STRIP,
        new=STRIP_EMPTY,
        test_file=TEST,
        filter='test_every_surface_is_scanned_and_yields_strings',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
