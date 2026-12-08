#!/usr/bin/env python3
"""
`SUPPORT-002` — MUTATIONS FOR THE COVERAGE DECISION OF 2026-12-06 (the `lynomia` deferral, closed).

Six one-change mutations, each applied alone, run, and reverted.

THE REASON THIS SLICE NEEDS A ROSTER MORE THAN MOST: ITS CENSUS WAS ALREADY GREEN. The coverage
gate (`ContextualHelpPanelCoverageTest`) asks *"is every merchant screen mapped OR declared"*, and
a declared segment satisfies it -- so it was green for the whole time 33 merchant screens carried a
DEFERRAL instead of help, and it would go green again the moment somebody put the deferral back.
A control that passes in both the state you want and the state you refuse is not a control, and
that is precisely what these mutations measure.

  1.  THE SEGMENT IS UNMAPPED. The one-line edit that reverts the decision. Note what does NOT
      happen: the coverage census stays GREEN, because `lynomia` would then be neither mapped nor
      declared -- no, it reddens there too, which is the census working. What it cannot see is
      mutation 2.
  2.  A DECLARED EXCLUSION READS AS A DEFERRAL AGAIN. This is the mutation the pre-existing suite
      is blind to: a reason is a string, the census only requires one to be present, and "nobody
      has written it yet" is as acceptable to it as "a merchant never reaches this screen". Only
      `test_no_declared_exclusion_is_a_deferral` sees it.
  3.  THE DETECTOR STOPS RECOGNISING THE WORD IT HUNTS FOR -- the decay that would make 2 pass for
      the wrong reason. A dangerous-word scan is the shape CLAUDE.md warns about, and this slice
      states why it cannot be inverted into a safe set (a reason is prose), so the both-directions
      case is the compensating control and it is mutated here.
  4.  THE SURFACE NAMES AN ARTICLE THAT DOES NOT EXIST. The help panel then opens on nothing, at
      HTTP 200, which the class docblock calls worse than not offering help at all.
  5.  THE ARABIC ARTICLE IS THE ENGLISH ONE. What an untranslated file looks like when every other
      assertion passes.
  6.  THE SCREEN LOSES THE SURFACE'S HEADING, so the merchant reads the raw key `messaging` as a
      section title. Caught by the pre-existing screen suite, which is the half of this slice that
      did NOT need a new instrument -- recorded so the roster says which controls were already
      there.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

HELP = 'app/Support/Help/ContextualHelp.php'
VIEW = 'resources/views/help/index.blade.php'
AR_ARTICLE = 'resources/docs/ar/16-communication-and-marketing/01-connect-your-store.md'
TEST = 'tests/Unit/Support/ContextualHelpLynomiaCoverageTest.php'
SCREEN_TEST = 'tests/Feature/Support/ContextualHelpScreenTest.php'

MUTATIONS = [
    Mutation(
        name='1. the chat module is unmapped again',
        path=HELP,
        old="            'lynomia' => 'messaging',",
        new="            // 'lynomia' => 'messaging',",
        test_file=TEST,
        filter='test_the_chat_and_campaign_module_resolves_a_help_surface',
    ),
    Mutation(
        name='2. a declared exclusion reads as a deferral again',
        path=HELP,
        old="""    private const WHY_SIGN_IN_PLUMBING =
        'Part of signing in and confirming an email address, which happens BEFORE a merchant is in the '""",
        new="""    private const WHY_SIGN_IN_PLUMBING =
        'DEFERRED for now; nobody has written it yet. '
        . 'Part of signing in and confirming an email address, which happens BEFORE a merchant is in the '""",
        test_file=TEST,
        filter='test_no_declared_exclusion_is_a_deferral',
    ),
    Mutation(
        name='3. the deferral detector stops recognising the word it hunts for',
        path=TEST,
        old="    private const DEFERRAL_WORDS = ['deferred', 'deferral', 'for now', 'left for whoever', 'to do later', 'not yet written'];",
        new="    private const DEFERRAL_WORDS = ['postponed'];",
        test_file=TEST,
        filter='test_the_deferral_detector_recognises_a_deferral',
    ),
    Mutation(
        name='4. the new surface names an article that does not exist',
        path=HELP,
        old="            'communication-and-marketing/connect-your-store',",
        new="            'communication-and-marketing/connecting-your-store',",
        test_file=TEST,
        filter='test_the_new_surfaces_articles_exist_in_both_languages',
    ),
    Mutation(
        name='5. the Arabic article carries the English title',
        path=AR_ARTICLE,
        old='title: اربط متجرك بـ Lynomia Chat',
        new='title: Connect your store to Lynomia Chat',
        test_file=TEST,
        filter='test_the_arabic_articles_are_not_the_english_ones',
    ),
    Mutation(
        name='6. the help screen loses the new surface\'s heading',
        path=VIEW,
        old="            'messaging' => __('Communication and marketing'),",
        new="",
        test_file=SCREEN_TEST,
        filter='test_every_surface_has_a_heading_on_the_screen',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
