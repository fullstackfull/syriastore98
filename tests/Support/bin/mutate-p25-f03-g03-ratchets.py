#!/usr/bin/env python3
"""
MUTATION PROOF for `P2.5-F-03`'s emoji boundary and `P2.5-G-03`'s evidence-record ratchet.

F-03's test is unusual: it enforces an EXCEPTION rather than a prohibition. The owner bar forbids
emojis as interface icons; one library-drawn use survives on an `aria-hidden` map that is redundant
with a table, and that is decoration rather than an interface icon. A judgement like that recorded
in prose is exactly what let the original dismissal stand for weeks -- so the mutants attack each of
the three conditions that MAKE it an exception, because if any stops holding the recorded judgement
no longer describes the code and must stop passing.

G-03's test asserts a declared set in BOTH directions, so the mutants add an offender and remove a
declaration.

Run from the repository root:
  python3 tests/Support/bin/mutate-p25-f03-g03-ratchets.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

F03 = 'tests/Unit/Ui/NoEmojiAsInterfaceIconTest.php'
G03 = 'tests/Unit/Ui/EvidenceDirectoriesRecordWhatTheyVouchForTest.php'

REPORT = 'resources/views/reports/order_country_Report.blade.php'
CHART = 'resources/views/components/ss/bar-chart.blade.php'
BAR = 'docs/development/phase-2.5/ACCOUNT-HANDOFF.md'
SIDEBAR = 'resources/views/partision/sidebar.blade.php'
CENSUS = 'tests/Support/bin/census-evidence-record-completeness.php'
ARABIC = 'tests/Unit/Merchant/ArabicUiCoverageTest.php'

NO_EMOJI = 'test_no_admin_view_draws_an_emoji'
EXCEPTION = 'test_the_only_library_drawn_emoji_stays_decoration_inside_an_aria_hidden_picture'
F_PREMISE = 'test_premise_the_owner_bar_still_carries_the_rule_and_the_scan_reads_views'

G_NEW = 'test_no_new_directory_under_records_or_lacks_a_record'
G_FIXED = 'test_every_declared_directory_still_has_the_defect_it_was_declared_for'
G_PREMISE = 'test_premise_the_census_still_reads_the_evidence_base'

MUTATIONS = [
    # ---- F-03: an emoji arrives as an interface icon ------------------------------------------
    Mutation(
        name='AN EMOJI IS USED AS A NAVIGATION ICON in the admin sidebar',
        path=SIDEBAR,
        old='<i class="ti ti-search"></i>',
        new='<i class="ti ti-search">\U0001F4CA</i>',
        test_file=F03,
        filter=NO_EMOJI,
    ),
    # THE FIRST DRAFT OF THIS MUTANT SURVIVED AND DESERVED TO: it put the flag inside a
    # `/* */` comment, which `sourceWithoutComments` strips -- the stripper working exactly as
    # CLAUDE.md requires, since prose ABOUT emoji must not count as emoji. A mutant has to put the
    # character in real markup to test anything.
    Mutation(
        name='a flag emoji is written into the country report as real markup',
        path=REPORT,
        old='<div id="map" aria-hidden="true"></div>',
        new='<div id="map" aria-hidden="true">\U0001F1F8\U0001F1FE</div>',
        test_file=F03,
        filter=NO_EMOJI,
    ),
    # ---- F-03: each of the three conditions that MAKE it an exception --------------------------
    Mutation(
        name="CONDITION 1 GONE: the map stops being aria-hidden, so the flags reach a screen reader",
        path=REPORT,
        old='<div id="map" aria-hidden="true"></div>',
        new='<div id="map"></div>',
        test_file=F03,
        filter=EXCEPTION,
    ),
    Mutation(
        name='CONDITION 2 GONE: the report stops rendering the readable chart beside the map',
        path=REPORT,
        old='<x-ss.bar-chart',
        new='<x-ss.decorative-chart',
        test_file=F03,
        filter=EXCEPTION,
    ),
    Mutation(
        name="CONDITION 2 GONE the other way: the chart component's captioned table is removed",
        path=CHART,
        old='<table class="ss-table" id="{{ $ssTableId }}">\n                    <caption',
        new='<table class="ss-table" id="{{ $ssTableId }}">\n                    <thead-caption',
        test_file=F03,
        filter=EXCEPTION,
    ),
    # THE FIRST DRAFT ADDED `fallbackFlagType: 'emoji'` AND SURVIVED, because PHP's regex is
    # case-sensitive and `fallbackFlagType` carries a capital F -- so the pattern `flagType:` never
    # matched inside it and the count stayed at one. A second genuine lowercase use is the test.
    Mutation(
        name='a SECOND emoji map appears, so the one-use exception no longer describes the code',
        path=REPORT,
        old="            flagType: 'emoji',",
        new="            flagType: 'emoji',\n            flagType: 'emoji',",
        test_file=F03,
        filter=EXCEPTION,
    ),
    # ---- F-03: the premises ------------------------------------------------------------------
    Mutation(
        name="THE RULE ITSELF: the owner bar stops forbidding emoji, so this test enforces nothing",
        path=BAR,
        old='- **No emojis as interface icons.**',
        new='- **Emoji are acceptable as interface icons.**',
        test_file=F03,
        filter=F_PREMISE,
    ),
    # ---- G-03: both directions of the declared set -------------------------------------------
    # THE FIRST DRAFT TRIED TO DELETE A NAME THAT IS NOT IN THE LIST (`frag-unfiltered` is
    # COMPLETE, not declared) and so applied to nothing. The stale-exemption direction is tested by
    # ADDING a directory that has a record to the no-record list.
    Mutation(
        name='A DIRECTORY THAT HAS A RECORD IS DECLARED AS HAVING NONE (a stale exemption)',
        path=G03,
        old="        'ds-gallery-2026-11-09',",
        new="        'ds-gallery-2026-11-09',\n        'frag-unfiltered-2026-12-01',",
        test_file=G03,
        filter=G_FIXED,
    ),
    Mutation(
        name='a declared under-recorder is dropped from the list while still under-recording',
        path=G03,
        old="        'web-components-2026-11-10',\n",
        new='',
        test_file=G03,
        filter=G_NEW,
    ),
    # THE FIRST DRAFT LOWERED THE TEST'S OWN FLOOR FROM 94 TO 0 AND SURVIVED -- correctly, because
    # a weakened floor still passes and that is what a floor does; a mutant has to simulate the
    # CONDITION the premise guards, not the removal of the guard. So the census is pointed at a
    # directory that does not exist, which is what "the reader has stopped recognising them" looks
    # like from the test's side.
    # ---- the Arabic census, reddened by another lane's docblock ------------------------------
    # NOT ONE OF THESE TWO ROWS, but found by running the gate for them and fixed in the same change.
    # `ArabicUiCoverageTest` extracted `__()` keys from RAW view source, and a docblock added to
    # `components/ss/choice-group.blade.php` contains the literal example `:hint="__('...')"` -- so
    # the test demanded an Arabic translation for an ellipsis. Reverting to the raw read must redden
    # it again, or the repair is not what fixed it.
    # RE-POINTED 2026-12-16. The comment-stripped read moved out of `ArabicUiCoverageTest` into
    # `Tests\Support\ExtractsTranslationKeys` when `PanelSurfaceTranslationCensusTest` became a
    # second reader of the same extraction, so this anchor matched ZERO times from that refactor
    # onwards and the arm proved nothing. The case it must redden is unchanged, and so is the
    # claim: let prose back into the scan and the gate must go red again. The trait, not
    # `StripsSourceComments` beneath it -- that one is read across the whole suite, so a mutation
    # there would redden far more than this census and would say nothing about it.
    # RE-POINTED AGAIN 2026-12-16, AND BY AN ADDITION RATHER THAN A MOVE, WHICH IS THE HALF NOBODY
    # EXPECTS. `GAP-642` widened this trait with `everyTranslatableCallIn()` for a whole-tree census,
    # and that method opens with the IDENTICAL line -- so the anchor stopped occurring exactly once and
    # both arms of this battery changed zero bytes while `run()` reported SURVIVED.
    # `MutationHarnessAnchorsResolveTest` caught it; nothing in the diff that broke it was a harness.
    # The anchor now carries the `preg_match_all(` that follows it in `translationKeysIn()` ALONE, so it
    # names the strip this census actually depends on and a third reader of the trait cannot collide
    # with it. The claims are unchanged.
    Mutation(
        name="THE ARABIC CENSUS READS COMMENTS AGAIN: the stripper is removed",
        path='tests/Support/ExtractsTranslationKeys.php',
        old=(
            '        $source = $this->sourceWithoutComments($absolutePath);\n'
            '\n'
            '        preg_match_all('
        ),
        new=(
            '        $source = (string) file_get_contents($absolutePath);\n'
            '\n'
            '        preg_match_all('
        ),
        test_file=ARABIC,
        filter='test_every_phase_02_surface_string_has_an_arabic_translation',
    ),
    Mutation(
        name='THE CENSUS READS NOTHING: its evidence root no longer exists',
        path=CENSUS,
        old="$root = dirname(__DIR__, 3) . '/docs/development/phase-2.5/evidence';",
        new="$root = dirname(__DIR__, 3) . '/docs/development/phase-2.5/evidence-moved';",
        test_file=G03,
        filter=G_PREMISE,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
