#!/usr/bin/env python3
"""
`GAP-921` — PROVE THE FOUR-COMBINATION CHANNEL RENDER TEST NOTICES EACH THING IT CLAIMS.

    python3 tests/Support/bin/mutate-gap921-channel-screen-render.py
    python3 tests/Support/bin/mutate-gap921-channel-screen-render.py --check

WHY THIS ROSTER EXISTS AT ALL. `GAP-921`'s row dispatched *"A UI PHASE"* against screens that had
shipped a week earlier, and the reconciliation that stopped the rebuild rests on a test rather than
on prose: `ChannelScreensRenderInFourCombinationsTest` is what says the four surfaces are there, in
both languages and both themes. A test making that claim has to be shown to fail when the claim
stops being true, because the failure mode this project actually suffers is a test that passes for
the wrong reason -- and two of the mutations below (arms 1 and 2) exist precisely because the
whole-page form of the ancestry assertion is satisfied by a survivor on a screen with more than one
table, which CLAUDE.md records costing a real arm that was scored CAUGHT when nothing had seen it.

ARM 9 IS THE ONE WORTH READING. It leaves every piece of markup in place and deletes one key from
`ar.json`, which is the `GAP-642` failure shape: an Arabic merchant reads English under `lang="ar"`
while every source assertion, every route test and every status code stays green. Nothing in the
fourteen pre-existing channel suites fails on it.
"""

import sys
import os

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, check, run  # noqa: E402

TEST = 'tests/Feature/Commerce/ChannelScreensRenderInFourCombinationsTest.php'
INDEX = 'resources/views/channels/index.blade.php'
IMPORTS = 'resources/views/channels/imports.blade.php'
RULES = 'resources/views/channels/rules.blade.php'
UNAVAILABLE = 'resources/views/channels/unavailable.blade.php'
AR = 'resources/lang/ar.json'

MUTATIONS = [
    # ---- THE SCROLL WRAPPER, ONE TABLE AT A TIME ------------------------------------------- #
    #
    # Separately, because "the page holds the string" is satisfied by either survivor. The import
    # screen carries TWO tables and the channel list one, so an assertion keyed on the page rather
    # than on each table's ancestry passes with two of the three stripped.
    Mutation(
        name='1. the channel list\'s ledger table loses `.ss-table-wrap`',
        path=INDEX,
        old='<div class="table-responsive ss-table-wrap">',
        new='<div class="table-responsive">',
        test_file=TEST,
        filter='test_the_channel_list_renders_in_every_combination',
    ),
    Mutation(
        name='2. ONE of the import screen\'s two tables loses `.ss-table-wrap` (the other survives)',
        path=IMPORTS,
        # Anchored on the held-lines wrapper by the caption that follows it, so the OTHER wrapper
        # is left intact -- which is the whole point of this arm.
        old='<div class="table-responsive ss-table-wrap">\n                        <table class="table ss-table">\n'
            '                            <caption class="ss-muted">\n'
            '                                {{ __(\'Lines from this channel that could not be matched, oldest first.\') }}',
        new='<div class="table-responsive">\n                        <table class="table ss-table">\n'
            '                            <caption class="ss-muted">\n'
            '                                {{ __(\'Lines from this channel that could not be matched, oldest first.\') }}',
        test_file=TEST,
        filter='test_the_import_ledger_renders_in_every_combination',
    ),

    # ---- THE THREE RULES `GAP-921` NAMES ---------------------------------------------------- #
    Mutation(
        name='3. the per-product VISIBILITY control goes',
        path=RULES,
        old='name="is_visible"\n',
        new='name="is_visible_removed"\n',
        test_file=TEST,
        filter='test_the_per_channel_rules_screen_renders_in_every_combination',
    ),
    Mutation(
        name='4. the per-product PUBLICATION control goes',
        path=RULES,
        old='name="publication_state"',
        new='name="publication_state_removed"',
        test_file=TEST,
        filter='test_the_per_channel_rules_screen_renders_in_every_combination',
    ),
    Mutation(
        name='5. the per-product PRICE control goes',
        path=RULES,
        old='name="price_override"',
        new='name="price_override_removed"',
        test_file=TEST,
        filter='test_the_per_channel_rules_screen_renders_in_every_combination',
    ),
    Mutation(
        name='6. the channel-wide DATA-OWNERSHIP control goes (obligation 2\'s decision)',
        path=INDEX,
        old='name="catalogue_authority"',
        new='name="catalogue_authority_removed"',
        test_file=TEST,
        filter='test_the_channel_list_renders_in_every_combination',
    ),

    # ---- THE VIEW NOTHING HAD EVER RENDERED -------------------------------------------------- #
    Mutation(
        name='7. the environment-without-tables screen stops saying WHY (its empty state goes)',
        path=UNAVAILABLE,
        old=":title=\"__('Sales channels are not available in this environment')\"",
        new=":title=\"__('Sales channels')\"",
        test_file=TEST,
        filter='test_the_screen_an_environment_without_the_tables_gets_states_why',
    ),
    Mutation(
        name='8. the environment-without-tables screen loses its marker, so the branch is unprovable',
        path=UNAVAILABLE,
        old='data-ss-marker="ss-channel-unavailable">ss-channel-unavailable',
        new='data-ss-marker="ss-channel-placeholder">ss-channel-placeholder',
        test_file=TEST,
        filter='test_the_screen_an_environment_without_the_tables_gets_states_why',
    ),

    # ---- THE `GAP-642` SHAPE, WITH EVERY PIECE OF MARKUP STILL IN PLACE ---------------------- #
    #
    # Deleting the Arabic entry leaves the English source text as the rendered string, so the page
    # still contains the words, the route still answers 200, `lang="ar"` is still on the html
    # element, and only a test that compares against the TRANSLATOR's answer can tell. Driven
    # against the bilingual census, which is the cheap half.
    Mutation(
        name='9. one channel string loses its `ar.json` entry (the `GAP-642` shape)',
        path=AR,
        old='"External orders claimed from a channel":',
        new='"External orders claimed from a channel (removed)":',
        test_file=TEST,
        filter='test_every_channel_string_exists_in_both_language_files',
    ),
    # And the same deletion caught by the RENDER leg rather than by the census, because the two
    # answer different questions: the census reads the file, this one reads the page.
    Mutation(
        name='10. the same `ar.json` deletion, caught by the Arabic RENDER leg',
        path=AR,
        old='"External orders this store has claimed, oldest first.":',
        new='"External orders this store has claimed, oldest first. (removed)":',
        test_file=TEST,
        filter='test_the_import_ledger_renders_in_every_combination',
    ),
]

if __name__ == '__main__':
    if '--check' in sys.argv:
        sys.exit(check(MUTATIONS))

    print('GAP-921 — channel screen render, four combinations\n')
    sys.exit(run(MUTATIONS))
