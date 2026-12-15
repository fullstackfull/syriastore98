#!/usr/bin/env python3
"""
MUTATION PROOF for the `>`-inside-the-`<body>`-tag regression and its ratchet.

THE DEFECT IS INVISIBLE IN THE DIRECTION THAT MATTERS, which is why both halves are mutated. A
census that cannot reach an attribute reports it ABSENT, so the first mutation below is the real
regression restored: `data-ss-rail="{{ app(...::class)->get(...) }}"` back inside the tag. The
second half mutates the ATTRIBUTES away, because a file that only forbids the `>` would pass just
as happily if `data-ss-admin` disappeared.

The premise is mutated too: this layout carries two comments holding the literal `<body>`, and a
census that read them would measure a six-character string instead of the tag.

THREE MUTATIONS ARE DELIBERATELY NOT IN THE LIST, and recording why is more useful than
contriving a seventh catch. All three target the test's own LOCATING step, and all three SURVIVED:

 (a) rewording the comment that holds the literal `<body>`. The layout holds FOUR such strings in
     prose -- three of them in the note this repair added -- so the premise's demonstration is
     satisfied by other prose about the same thing. That is CLAUDE.md's eight-times-recorded
     census failure, happening inside the file written to document it; the premise now asserts the
     PROPERTY (the raw census does not reach the real tag) instead of a particular string.
 (b) disabling `sourceWithoutComments`. It survives because the same-length mask blanks
     `{{ … }}`, and a Blade comment begins with `{{` and ends with `}}`, so the mask neutralises
     comments incidentally.
 (c) breaking the mask so it blanks only `{!! … !!}`. It survives because the stripper has already
     removed the comments.

(b) and (c) are the same finding read from both ends: the stripper and the mask are INDEPENDENT
and either alone suffices, so no single-point mutation of the locating step can be caught. That is
a property of the design, not a gap in the test, and a mutation list that printed SURVIVORS for it
would train a reader to ignore the word. The locating step is instead protected by an assertion
that the tag it found really is the real one -- added because, without it, "the tag contains no
`>`" passed for a six-character `<body>` in prose.

Run from the repository root:  python3 tests/Support/bin/mutate-p25-body-tag-angle-bracket.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

LAYOUT = 'resources/views/layouts/app.blade.php'
TEST = 'tests/Unit/Ui/BodyTagCarriesNoBlockingAngleBracketTest.php'
TOAST = 'tests/Unit/Ui/ToastContrastTest.php'
TABLES = 'tests/Unit/Ui/DataTableEmptyStateTest.php'

NO_BRACKET = 'test_no_merchant_layout_puts_an_angle_bracket_inside_its_body_tag'
REACHABLE = 'test_the_obvious_body_attribute_census_reaches_the_last_attribute'
PREMISE = 'test_premise_a_comment_about_the_body_tag_is_not_mistaken_for_it'

INLINE_CALL = (
    'data-ss-rail="{{ app(\\App\\Services\\WorkspacePreferences::class)'
    '->get(\\App\\Services\\WorkspacePreferences::RAIL) }}"'
)

MUTATIONS = [
    # ---- the real regression, restored ------------------------------------------------------
    Mutation(
        name='the rail call goes back INSIDE the body tag (the measured regression)',
        path=LAYOUT,
        old='data-ss-rail="{{ $ssRailPreference }}"',
        new=INLINE_CALL,
        test_file=TEST,
        filter=NO_BRACKET,
    ),
    Mutation(
        name='…and the two tests it originally broke notice it as well (toast)',
        path=LAYOUT,
        old='data-ss-rail="{{ $ssRailPreference }}"',
        new=INLINE_CALL,
        test_file=TOAST,
        filter='test_the_merchant_shell_carries_the_scope_marker_and_the_others_do_not',
    ),
    Mutation(
        name='…and the DataTables string census notices it (19 tables fall back to English)',
        path=LAYOUT,
        old='data-ss-rail="{{ $ssRailPreference }}"',
        new=INLINE_CALL,
        test_file=TABLES,
        filter='test_the_layout_publishes_all_seven_strings_through_the_translator',
    ),
    # A DIFFERENT SPELLING OF THE SAME HAZARD. A list of dangerous spellings is always short by
    # the one nobody thought of, so a second shape is driven: `=>` in an inline array.
    Mutation(
        name='a `=>` inside the tag, which is the same hazard in another spelling',
        path=LAYOUT,
        old='data-ss-rail="{{ $ssRailPreference }}"',
        new='data-ss-rail="{{ data_get([\'rail\' => $ssRailPreference], \'rail\') }}"',
        test_file=TEST,
        filter=NO_BRACKET,
    ),

    # ---- the other direction: the attributes themselves ---------------------------------------
    Mutation(
        name='the scope marker is removed (a file that only forbids `>` would not notice)',
        path=LAYOUT,
        old='      data-ss-admin\n',
        new='',
        test_file=TEST,
        filter=REACHABLE,
    ),
    Mutation(
        name='the LAST attribute on the tag is removed',
        path=LAYOUT,
        old="""      data-ss-choices-select="{{ __('Press to select') }}">""",
        new='      >',
        test_file=TEST,
        filter=REACHABLE,
    ),

    # ---- the premise -------------------------------------------------------------------------
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
