#!/usr/bin/env python3
"""
MUTATION PROOF for `P2.5-G-03`'s LAST TWO going-forward ratchets.

  - `tests/Unit/Ui/EveryEvidenceTreeIsRatchetedTest.php` -- new: every evidence tree the repository
    tracks is covered by a ratchet, and `docs/design-system/evidence`'s fourteen record-less
    directories are grandfathered by name in both directions.
  - `tests/Unit/Ui/EvidenceRecordsAcrossPhasesTest.php` -- built 2026-12-09 for the `phase-2`...
    `phase-6` trees and NEVER GIVEN A ROSTER, so nothing had inverted a single one of its claims.
    That is the gap `mutate.py`'s fifth lesson is about, one step earlier: not a roster gone dead,
    but a ratchet with no roster at all.

Both files assert a declared set in BOTH directions, so each gets a mutant that ADDS an offender
and one that REMOVES a declaration. The new file additionally claims something neither sibling does
-- that the SET OF RATCHETED ROOTS is itself complete -- so three mutants attack that: the covered
set shrinks, the discovery reads nothing, and a tracked tree goes undeclared.

ONE MUTANT IS ABOUT A LINE IN A SHELL SCRIPT, DELIBERATELY. `EvidenceDirectoriesRecordWhatTheyVouch
ForTest` drives the census with no `--root`, so "the Phase-2.5 tree is ratcheted" rests entirely on
the census's DEFAULT root being that tree -- one assignment nothing was checking. Moving it to
another phase's tree must redden the new file, or that claim is still resting on nothing.

Run from the repository root:
  python3 tests/Support/bin/mutate-p25-g03-evidence-tree-coverage.py            # full run
  python3 tests/Support/bin/mutate-p25-g03-evidence-tree-coverage.py --check    # anchors/filters
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

TREES = 'tests/Unit/Ui/EveryEvidenceTreeIsRatchetedTest.php'
PHASES = 'tests/Unit/Ui/EvidenceRecordsAcrossPhasesTest.php'
CENSUS = 'tests/Support/bin/census-evidence-record-completeness.php'

T_NEW = 'test_no_new_directory_in_the_design_system_tree_lacks_a_record'
T_FIXED = 'test_every_declared_design_system_directory_still_lacks_a_record'
T_COVERAGE = 'test_every_evidence_tree_in_the_repository_is_covered_by_a_ratchet'
T_VACUOUS = 'test_the_trees_declared_as_capture_free_still_hold_no_captures'
T_DEFAULT = 'test_the_census_default_root_is_the_tree_the_phase_25_ratchet_claims'

P_NEW = 'test_no_new_directory_across_phases_02_to_06_lacks_a_record'
P_FIXED = 'test_every_declared_directory_across_phases_still_lacks_a_record'
P_TOTAL = 'test_the_declared_total_matches_the_enumerated_set'

MUTATIONS = [
    # ---- the design-system tree, both directions ---------------------------------------------
    Mutation(
        name='A RECORD-LESS DIRECTORY IS DROPPED from DESIGN_SYSTEM_NO_RECORD while still record-less',
        path=TREES,
        old="        'wave-30-2026-11-06',\n",
        new='',
        test_file=TREES,
        filter=T_NEW,
    ),
    Mutation(
        name='A STALE EXEMPTION: a directory that vouches for nothing is declared record-less',
        path=TREES,
        old="        'design-b-2026-11-04',",
        new="        'design-b-2026-11-04',\n        'design-j-2026-11-05',",
        test_file=TREES,
        filter=T_FIXED,
    ),
    # ---- the residual the file exists for: the ROOT SET is complete ---------------------------
    Mutation(
        name='THE COVERED SET SHRINKS: the design-system tree stops being counted as covered',
        path=TREES,
        old='            [self::PHASE_25_ROOT, self::DESIGN_SYSTEM_ROOT],',
        new='            [self::PHASE_25_ROOT],',
        test_file=TREES,
        filter=T_COVERAGE,
    ),
    Mutation(
        name='THE DISCOVERY READS NOTHING: git ls-files is pointed at a path that matches no file',
        path=TREES,
        old="&& git ls-files 2>/dev/null",
        new="&& git ls-files -- no-such-path 2>/dev/null",
        test_file=TREES,
        filter=T_COVERAGE,
    ),
    Mutation(
        name='AN UNCOVERED TREE: the repository-root evidence tree is no longer declared',
        path=TREES,
        old="        'evidence',\n",
        new='',
        test_file=TREES,
        filter=T_COVERAGE,
    ),
    # A capture-free tree that starts holding captures is the vacuous pass ending. Simulated by
    # pointing one of the three declarations at a tree that DOES hold captures, which is what the
    # tree itself turning into one looks like from the test's side -- the same reasoning as the
    # sibling roster's note that lowering a floor proves nothing, because a mutant has to simulate
    # the CONDITION the assertion guards rather than the removal of the guard.
    Mutation(
        name='A DECLARED CAPTURE-FREE TREE NOW HOLDS CAPTURES',
        path=TREES,
        old="        'docs/development/phase-1/evidence',",
        new="        'docs/development/phase-4/evidence',",
        test_file=TREES,
        filter=T_VACUOUS,
    ),
    # ---- the census default, which is what makes "Phase 2.5 is ratcheted" true ----------------
    Mutation(
        name="THE CENSUS'S DEFAULT ROOT MOVES, so the Phase-2.5 ratchet silently changes subject",
        path=CENSUS,
        old="$root = dirname(__DIR__, 3) . '/docs/development/phase-2.5/evidence';",
        new="$root = dirname(__DIR__, 3) . '/docs/development/phase-2/evidence';",
        test_file=TREES,
        filter=T_DEFAULT,
    ),
    # ---- the cross-phase ratchet, which had no roster at all ----------------------------------
    Mutation(
        name='PHASES: a declared record-less directory is dropped while still record-less',
        path=PHASES,
        old="            'p2-06-12',\n",
        new='',
        test_file=PHASES,
        filter=P_NEW,
    ),
    Mutation(
        name='PHASES: a directory that CARRIES a measurements.json is declared as having none',
        path=PHASES,
        old="            'ops001-rails-contrast-2026-12-05',",
        new="            'ops001-rails-contrast-2026-12-05',\n            'w6-contrast-2026-12-02',",
        test_file=PHASES,
        filter=P_FIXED,
    ),
    Mutation(
        name="PHASES: HISTORICAL_TOTAL drifts away from the set it is meant to guard",
        path=PHASES,
        old='private const HISTORICAL_TOTAL = 30;',
        new='private const HISTORICAL_TOTAL = 29;',
        test_file=PHASES,
        filter=P_TOTAL,
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
