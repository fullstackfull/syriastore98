#!/usr/bin/env python3
"""
MUTATION PROOF for the `a.alert-link` dark-mode repair (finding (b) of the D-25 shared-chrome run, 2026-11-30).

THE REPAIR IS ONE `:not(.alert-link)` IN EACH OF TWO TWIN SHEETS, which is the smallest change
this project can make and therefore the easiest to get wrong in a way nothing notices. So each
twin is reverted SEPARATELY -- a repair applied to one of a duplicated pair is live in one
direction only, which is the shape CLAUDE.md records for the four copies of the storefront layout
and which this lane has now hit twice.

The two PREMISES the repair rests on are mutated too, because the exclusion is not a repair on its
own: it hands the link to the vendored theme's `.alert-info .alert-link { color: #1e6166 }`, and if
that rule or the light `--bs-alert-bg` ever moves, the exclusion becomes a removal. Both vendored
sheets are mutated, because the LIGHT one and the DARK one each carry their own copy.

WHAT IS NOT MUTATED, AND WHY IT CANNOT BE: the browser measurements -- 2.657:1 before, 6.156:1
after, and the three candidate undo arms of which two are INERT -- live in
`measure-alert-link-cascade.cjs`, which needs a running server and so cannot be a unit test. The
test below asserts the SOURCE conditions those measurements justify; the numbers themselves are
reproducible by one command and are recorded in the test's own docblock and in both sheets.

Run from the repository root:  python3 tests/Support/bin/mutate-alert-link-ink.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Ui/AlertLinkInkFollowsTheAlertTest.php'
LTR = 'public/css/custom.css'
RTL = 'public/css/rtl-custom.css'
VENDORED = 'public/assets/css/style.css'
VENDORED_DARK = 'public/assets/css/style-dark.css'

EXCLUDES = 'test_the_dark_anchor_arm_excludes_the_alert_link_in_both_twins'
TWINS = 'test_both_twins_carry_the_identical_arm'
PREMISE = 'test_premise_the_vendored_theme_supplies_the_alert_link_ink_in_both_sheets'
LIST = 'test_the_exclusion_list_is_exactly_the_six_measured_members'

ARM = ('html[data-ss-theme="dark"] body .dash-content a:not(.btn):not(.ss-btn)'
       ':not(.nav-link):not(.page-link):not(.list-group-item.active)')

MUTATIONS = [
    # ---- each twin reverted on its own --------------------------------------------------------
    Mutation(
        name='the LTR twin loses the exclusion (dark LTR back to 2.657:1)',
        path=LTR,
        old=ARM + ':not(.alert-link) {',
        new=ARM + ' {',
        test_file=TEST,
        filter=EXCLUDES,
    ),
    Mutation(
        name='the RTL twin loses it (live in one direction only -- the shape that hides)',
        path=RTL,
        old=ARM + ':not(.alert-link) {',
        new=ARM + ' {',
        test_file=TEST,
        filter=EXCLUDES,
    ),
    Mutation(
        name='the twins drift apart: the RTL arm gains a seventh exclusion the LTR one lacks',
        path=RTL,
        old=ARM + ':not(.alert-link) {',
        new=ARM + ':not(.alert-link):not(.dropdown-item) {',
        test_file=TEST,
        filter=TWINS,
    ),
    Mutation(
        name='a seventh exclusion arrives unexamined in BOTH twins',
        path=LTR,
        old=ARM + ':not(.alert-link) {',
        new=ARM + ':not(.alert-link):not(.dropdown-item) {',
        test_file=TEST,
        filter=LIST,
    ),
    # The ORDER of the list matters to the assertion, and that is deliberate: a reordered list is
    # a rewritten rule, and a reader comparing the two twins character for character should see
    # the same string. This proves the assertion notices.
    Mutation(
        name='the exclusion list is reordered (the twins must read identically)',
        path=LTR,
        old=ARM + ':not(.alert-link) {',
        new=('html[data-ss-theme="dark"] body .dash-content a:not(.alert-link):not(.btn)'
             ':not(.ss-btn):not(.nav-link):not(.page-link):not(.list-group-item.active) {'),
        test_file=TEST,
        filter=LIST,
    ),

    # ---- the premises the exclusion hands the link to -----------------------------------------
    Mutation(
        name='the vendored LIGHT sheet changes the alert-link ink (6.156:1 no longer the fallback)',
        path=VENDORED,
        old='.alert-info .alert-link {\n    color: #1e6166;\n}',
        new='.alert-info .alert-link {\n    color: #4a9aa1;\n}',
        test_file=TEST,
        filter=PREMISE,
    ),
    Mutation(
        name='the vendored DARK sheet changes it (the sheet that actually paints the dark page)',
        path=VENDORED_DARK,
        old='.alert-info .alert-link {\n    color: #1e6166;\n}',
        new='.alert-info .alert-link {\n    color: #4a9aa1;\n}',
        test_file=TEST,
        filter=PREMISE,
    ),
    Mutation(
        name='the alert ground stops being light in dark (which would invert the whole finding)',
        path=VENDORED_DARK,
        old='.alert-info {\n    --bs-alert-color: #257980;\n    --bs-alert-bg: #d8f4f7;',
        new='.alert-info {\n    --bs-alert-color: #257980;\n    --bs-alert-bg: #1b2a2c;',
        test_file=TEST,
        filter=PREMISE,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
