#!/usr/bin/env python3
"""
MUTATION PROOF for the `GAP-378` scroll-wrapper fix (`P06-06`, 2026-12-01).

The whole repair is TWO declarations -- one word in a stylesheet and one class name in a view --
and either alone is inert for this screen, which is exactly the shape this project has shipped
twice as a "finished" repair that did nothing. So both are reverted separately, and so is each
property the fix must NOT have broken.

The decisive measurement is NOT here and cannot be: a `scrollWidth` needs a browser.
`tests/Support/bin/measure-operator-nav-responsive.cjs` is the instrument -- 8 findings before and
0 after, 64 of 64 cells, 0 premise failures, `APP_DEBUG` off -- and this script proves the source
ratchet that keeps the two declarations in place can actually see them go.

Run from the repository root:
    python3 tests/Support/bin/mutate-gap378-scroll-wrapper.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CSS = 'public/css/store-syria-ds.css'
VIEW = 'resources/views/platform/approvals.blade.php'
TEST = 'tests/Unit/Ui/ScrollWrapperIsAPositioningContextTest.php'

WRAP = """.ss-table-wrap {
    position: relative;
    width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
}"""

MUTATIONS = [
    Mutation(
        name='the positioning context is removed from the wrapper',
        path=CSS,
        old='.ss-table-wrap {\n    position: relative;\n',
        new='.ss-table-wrap {\n',
        test_file=TEST,
        filter='test_the_table_scroll_wrapper_is_a_positioning_context',
    ),
    Mutation(
        name='the wrapper stops scrolling, which also zeroes the figure and breaks the table',
        path=CSS,
        old=WRAP,
        new=WRAP.replace('overflow-x: auto;', 'overflow-x: visible;'),
        test_file=TEST,
        filter='test_the_wrapper_is_still_its_own_scroll_container',
    ),
    Mutation(
        name='the rejected alternative is applied instead',
        path=CSS,
        old=WRAP,
        new=WRAP.replace('position: relative;', 'contain: paint;'),
        test_file=TEST,
        filter='test_the_wrapper_is_not_fixed_with_paint_containment',
    ),
    Mutation(
        name='the fix is generalised onto Bootstraps wrapper, clipping 70 modules dropdowns',
        path=CSS,
        old=WRAP,
        new=WRAP + '\n.table-responsive {\n    position: relative;\n}',
        test_file=TEST,
        filter='test_the_fix_is_not_generalised_onto_bootstraps_wrapper',
    ),
    Mutation(
        name='the PENDING table goes back into Bootstraps wrapper',
        path=VIEW,
        old='<div class="ss-table-wrap">\n                    <table class="table ss-table mb-0">\n                        <caption class="visually-hidden">\n',
        new='<div class="table-responsive">\n                    <table class="table ss-table mb-0">\n                        <caption class="visually-hidden">\n',
        test_file=TEST,
        filter='test_the_approvals_screen_wraps_its_tables_in_the_design_systems_wrapper',
    ),
    Mutation(
        name='the DECIDED table goes back into Bootstraps wrapper',
        path=VIEW,
        old="<div class=\"ss-table-wrap\">\n                    <table class=\"table ss-table mb-0\">\n                        <caption class=\"visually-hidden\">{{ __('Recently decided dangerous action requests') }}</caption>",
        new="<div class=\"table-responsive\">\n                    <table class=\"table ss-table mb-0\">\n                        <caption class=\"visually-hidden\">{{ __('Recently decided dangerous action requests') }}</caption>",
        test_file=TEST,
        filter='test_the_approvals_screen_wraps_its_tables_in_the_design_systems_wrapper',
    ),
    Mutation(
        name='the measured escapee is renamed away, so the premise case reports it',
        path=VIEW,
        old='class="visually-hidden" for="reason-{{ $approval->id }}">',
        new='class="ss-was-visually-hidden" for="reason-{{ $approval->id }}">',
        test_file=TEST,
        filter='test_premise_the_screen_really_holds_a_visually_hidden_box_inside_a_table',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
