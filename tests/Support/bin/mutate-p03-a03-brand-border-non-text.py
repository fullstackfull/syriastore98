#!/usr/bin/env python3
"""
MUTATION PROOF for the `P03-A-03` NON-TEXT CONTRAST repair (WCAG 1.4.11), 2026-12-02.

TWO INDICATORS, THREE THEMES, ONE TOKEN. The product page identifies two states with a
brand-coloured border, and no axe rule measures either of them -- `color-contrast` reads text:

    .tab-button.active                                           2px bottom border, the tab strip
    .thumbnail-slider .swiper-slide-thumb-active .thumb-image    1px border, which gallery image

MEASURED IN A BROWSER over 64 rows (2 indicators x 4 themed stores x 2 locales x 4 appearance
states), 0 absent selectors, 0 premise failures, `APP_DEBUG=false`:

    before   gallery-thumb  stylique  #f8796c on #ffffff  2.64:1   8 of 64 rows, LIGHT arms only
             tab-strip      all three                              0 of 32   (repaired earlier)
    after    0 of 64 below 3:1, every arm 4.99-5.58:1

WHY EACH THEME IS REVERTED SEPARATELY. Only **stylique** was below the floor; techzonix (3.14:1) and
greentic (3.08:1) passed. A repair applied to part of a duplicated declaration is the failure mode
this component already produced -- `.tab-btn.active` repaired in M2-E and `.tab-button.active` ten
lines below it not -- so each theme gets its own data set rather than relying on the suite.

THE ANCHORS ARE THE SELECTORS, NOT THE DECLARATIONS, and that is deliberate: the two indicators in
`greentic/main-style.css` sit three lines apart and both now carry the identical
`border-color: var(--brand-ink-on-surface, var(--primary-color));` line, so a declaration anchor is
AMBIGUOUS between them. `mutate.py` would rewrite whichever came first and the run would still look
clean. Injecting a competing declaration at the head of the named rule is unambiguous and survives
re-indentation. (This is the same class of problem as the sibling ink battery's stale anchors, where
`REPAIRED` had included the border line and every mutation would have failed to APPLY.)

THE SET-AGREEMENT CASE IS MUTATED IN BOTH DIRECTIONS, because the reason the gallery thumbnail went
unmeasured is that one instrument knew about it and the other did not.

WHAT IS NOT MUTATED, because no unit test can see it: the RENDERED border. Only a browser can tell a
winning declaration from one that loses to Tailwind's `border-transparent` on source order.
Reproduce with:
    SS_P3_PORT=<yours> node docs/development/phase-3/tools/verify-non-text-contrast.cjs --detail

Run from the repository root:
    python3 tests/Support/bin/mutate-p03-a03-brand-border-non-text.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Ui/StorefrontBrandBorderNonTextContrastTest.php'
TOOL = 'docs/development/phase-3/tools/verify-non-text-contrast.cjs'

CSS = {
    'stylique': 'themes/stylique/assets/css/main-style.css',
    'greentic': 'themes/greentic/assets/css/main-style.css',
    'techzonix': 'themes/techzonix/assets/css/main-style.css',
}

FLOOR = 'test_the_indicators_border_clears_the_non_text_floor'
TOKEN = 'test_every_indicator_reads_the_deepened_brand_token'
SAME_SET = 'test_the_browser_instrument_measures_the_same_indicator_set'

# EACH REVERT IS JUDGED BY THE CASE THAT CAN ACTUALLY SEE IT, AND THAT ASYMMETRY IS THIS BATTERY'S
# MAIN FINDING. Run against `FLOOR` alone, the techzonix and greentic reverts **SURVIVED** on both
# indicators -- four survivors on a six-change repair. Those themes measured 3.14:1 and 3.08:1, so a
# revert to the raw brand colour stays ABOVE the 3:1 floor and the arithmetic is blind to it BY
# CONSTRUCTION, not by oversight. `TOKEN` was written in response to that run and catches all six.
#
# Pairing every revert with `TOKEN` would hide which case does the work; pairing them all with
# `FLOOR` reports false survivors. So stylique -- the only theme that was actually failing -- is
# checked against `FLOOR`, which proves the arithmetic really is the thing catching a sub-floor
# colour, and the two hardening themes are checked against `TOKEN`, which is the only case that can.
CATCHER = {
    'stylique': FLOOR,
    'techzonix': TOKEN,
    'greentic': TOKEN,
}

# selector => how it reads in a mutation name
INDICATORS = {
    '.thumbnail-slider .swiper-slide-thumb-active .thumb-image': 'gallery thumbnail (1px)',
    '.tab-button.active': 'tab strip (2px)',
}

# What each theme's gallery thumbnail measured BEFORE the repair, so a run's output records what a
# revert restores rather than only that something broke.
BEFORE = {
    'stylique': '2.64:1 light -- THE ONLY FAILING ARM; caught by the 3:1 ARITHMETIC',
    'techzonix': '3.14:1 dark -- it PASSED, so this is hardening; only the TOKEN case can catch it',
    'greentic': '3.08:1 dark -- PASSED by 0.08, the narrowest margin; TOKEN case only',
}

MUTATIONS = []

for selector, label in INDICATORS.items():
    for theme in ('stylique', 'techzonix', 'greentic'):
        MUTATIONS.append(Mutation(
            name=f'{theme} {label} back to the raw brand colour ({BEFORE[theme]})',
            path=CSS[theme],
            old=selector + ' {',
            new=selector + ' { border-color: var(--primary-color);',
            test_file=TEST,
            filter=CATCHER[theme],
        ))

MUTATIONS.append(Mutation(
    name='the browser instrument stops measuring the gallery thumbnail '
         '(leaving a source claim no browser checks)',
    path=TOOL,
    old="    active: '.thumbnail-slider .swiper-slide-thumb-active .thumb-image',",
    new="    active: '.thumbnail-slider .swiper-slide-thumb-active .thumb-image-REMOVED',",
    test_file=TEST,
    filter=SAME_SET,
))

MUTATIONS.append(Mutation(
    name='the browser instrument measures an indicator this file does not '
         '(leaving a browser figure with no source-level guard)',
    path=TOOL,
    old="const INDICATORS = [\n  {\n    name: 'tab-strip',",
    new="const INDICATORS = [\n  {\n    name: 'mutant',\n    active: '.mutant-indicator',\n"
        "    inactive: '.mutant-indicator-off',\n    side: 'top',\n  },\n  {\n    name: 'tab-strip',",
    test_file=TEST,
    filter=SAME_SET,
))

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
