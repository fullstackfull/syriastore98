#!/usr/bin/env python3
"""
`P02-I3` / `P02-I6` residual — PROVE `StackedTableScreenGuidanceTest` AND THE RENDER LEG BITE.

Six ways this slice could be satisfied while leaving the defect, each measured here:

  1. A HAND-WRITTEN EMPTY BRANCH COMES BACK. The component is what carries the icon, the
     paragraph-not-heading title and the next step; a `<p>` or a `<td>` with a sentence in it is
     the state this slice removed.

  2. THE MESSAGE GOES BACK INTO A HEADING. This is the half no screenshot shows:
     `<h6>No Data found</h6>` enters the document outline of a reports screen and a screen
     reader's heading list. It photographs identically to a paragraph.

  3. THE SENTENCE BECOMES A LITERAL. It renders English under `lang="ar"` while every structural
     assertion passes, and `ArabicUiCoverageTest` cannot see it either, because that census reads
     `__()` keys.

  4. AN ARABIC VALUE IS THE ENGLISH STRING. A key present in `ar.json` whose value is its own key
     satisfies every existence check and renders English on the page. The premise case and the
     Arabic render leg both have to refuse it.

  5. THE RATCHET NARROWS AGAIN. The nine untranslated strings survived because
     `ArabicUiCoverageTest::SURFACES` did not glob `delivery-syria/`. Removing the glob must fail
     THIS file, because the widening is the part that stops the tenth string.

  6. AND THE WIDENING MUST ACTUALLY MEASURE SOMETHING. Dropping a translation back out of
     `ar.json` has to redden the widened ratchet itself, not only this file's key list — otherwise
     the three new globs are decoration.

    python3 tests/Support/bin/mutate-p02i3-stacked-screen-guidance.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main   # noqa: E402

TEST = 'tests/Unit/Ui/StackedTableScreenGuidanceTest.php'
RENDER = 'tests/Feature/Merchant/MerchantResidualTablesRenderTest.php'
RATCHET = 'tests/Unit/Merchant/ArabicUiCoverageTest.php'

ANALYTICS = 'resources/views/analytics/index.blade.php'
THEME = 'resources/views/theme_analytic.blade.php'
AR = 'resources/lang/ar.json'

MUTATIONS = [
    Mutation(
        # Re-pointed 2026-12-16: `premium-cards` wrapped this screen's content in
        # `.ss-card__body`, which indented the block by four spaces. The mutated PROPERTY is
        # unchanged; only the anchor's whitespace moved. Caught by
        # `MutationHarnessAnchorsResolveTest` at integration, on its first merge.
        name='1. the analytics empty branch goes back to a bare paragraph',
        path=ANALYTICS,
        old='''<x-ss.empty
                        :title="__('You have no scheduled exports.')"
                        :body="__('Use the form below to have this report e-mailed to you on a schedule.')"
                        icon="calendar-time" />''',
        new="""<p>{{ __('You have no scheduled exports.') }}</p>""",
        test_file=TEST,
        filter='test_the_screens_empty_branch_is_on_the_design_systems_component',
    ),
    Mutation(
        name='2. the theme-analytics message goes back into a heading',
        path=THEME,
        old='''<x-ss.empty
                                                :title="__('No Data found')"''',
        new='''<h6 class="text-center">{{ __('No Data found') }}</h6>
                                            <x-ss.empty
                                                :title="__('No Data found')"''',
        test_file=TEST,
        filter='test_no_screen_renders_an_empty_state_message_as_a_heading',
    ),
    Mutation(
        name='3. the next-step sentence becomes a literal, so Arabic renders English',
        path=ANALYTICS,
        old=''':body="__('Use the form below to have this report e-mailed to you on a schedule.')"''',
        new=''':body="'Use the form below to have this report e-mailed to you on a schedule.'"''',
        test_file=TEST,
        filter='test_every_empty_state_string_goes_through_the_translator',
    ),
    Mutation(
        name='4. the Arabic value for the next step becomes the English string',
        path=AR,
        old='"Use the form below to have this report e-mailed to you on a schedule.": "استخدم النموذج أدناه لإرسال هذا التقرير إلى بريدك الإلكتروني وفق جدول زمني."',
        new='"Use the form below to have this report e-mailed to you on a schedule.": "Use the form below to have this report e-mailed to you on a schedule."',
        test_file=TEST,
        filter='test_every_string_these_screens_use_is_in_both_language_files',
    ),
    Mutation(
        name='5. the ratchet narrows again: the delivery-syria glob is removed',
        path=RATCHET,
        old="        'resources/views/delivery-syria/*.blade.php',",
        new="        // 'resources/views/delivery-syria/*.blade.php',",
        test_file=TEST,
        filter='test_the_arabic_coverage_ratchet_now_covers_these_screens',
    ),
    Mutation(
        name='6. a parcels-table header loses its Arabic, and the WIDENED ratchet must say so',
        path=AR,
        old='"Tracking ID": "رقم التتبع",',
        new='',
        test_file=RATCHET,
        filter='test_every_phase_02_surface_string_has_an_arabic_translation',
    ),
    Mutation(
        # Re-pointed 2026-12-16: `premium-cards` wrapped this screen's content in
        # `.ss-card__body`, which indented the block by four spaces. The mutated PROPERTY is
        # unchanged; only the anchor's whitespace moved. Caught by
        # `MutationHarnessAnchorsResolveTest` at integration, on its first merge.
        name='7. the Arabic RENDER leg: the next step disappears from the rendered page',
        path=ANALYTICS,
        old='''                        :body="__('Use the form below to have this report e-mailed to you on a schedule.')"
                        icon="calendar-time" />''',
        new='''                        icon="calendar-time" />''',
        test_file=RENDER,
        filter='test_the_analytics_empty_state_says_what_to_do_next',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
