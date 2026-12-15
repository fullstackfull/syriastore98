#!/usr/bin/env python3
"""
MUTATION PROOF for `P03-E-02`'s performance-targets ratchet (2026-12-01).

WHY A RATCHET OVER A DOCUMENT NEEDS ONE OF THESE MORE THAN A CODE FIX DOES. A governance test
reads prose, and prose assertions fail silently in a particular way: a regex that stops matching
makes the test pass over an EMPTY set rather than fail. That happened twice while this very test
was being written -- `^` without the `m` flag matched nothing, and a path joined to the wrong base
read a file that does not exist -- and in one of those two cases the premise assertion is the only
reason it was visible. So every assertion here is driven from the other side: change the document,
prove the test notices.

THE SPECIFIC STALENESS THIS GUARDS, which is not hypothetical. The committed targets document
carried its T7 state TWICE and the two copies disagreed: §2's row said "those 104 were fixed and
the figure is now 8" while §3, seventy lines down, said of the same six defects "None is fixed."
Nothing checked either. And one level up, this requirement's traceability row still read "NO
PROJECT TARGETS WERE EVER SET" for as long as the document existed beside it -- the mis-dispatch
shape that `GAP-305` records, which sends a lane to rebuild finished work.

Run from the repository root:  python3 tests/Support/bin/mutate-p03-e02-targets-ratchet.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Governance/Phase03PerformanceTargetsTest.php'
DOC = 'docs/development/phase-3/PHASE-03-PERFORMANCE-TARGETS.md'
MATRIX = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md'

NINE = 'test_all_nine_targets_are_declared'
DERIVED = 'test_every_current_state_figure_is_what_its_transcript_reports'
FAILING = 'test_a_failing_target_is_declared_failing_in_the_targets_table_too'
INP = 'test_the_inp_deferral_names_its_phase_and_says_it_is_not_an_owner_decision'
ROW = 'test_the_traceability_row_for_this_requirement_names_the_targets_document'

T7_ROW = ('| **T7** axe WCAG A/AA nodes | **FAILING** | **8** nodes | '
          '`evidence/p03-a03-product-checkout-2026-12-01/axe-AFTER-the-fixes.txt` |')
T8_ROW = ('| **T8** focus-indicator contrast ≥ 3:1 | **FAILING** | **104** findings | '
          '`evidence/p03-a04-instrument-truth-2026-12-01/4-AFTER-every-rule-on.txt` |')
T9_ROW = ('| **T9** rendering correctness | **MET** | **0** premise failures over **84** pages | '
          '`evidence/p03-a04-instrument-truth-2026-12-01/4-AFTER-every-rule-on.txt` |')

MUTATIONS = [
    # ---- a figure declared closed without a run -------------------------------------------------
    # The single most likely bad edit: somebody reads "believed closed" and writes 0.
    Mutation(
        name='T7 declared CLOSED (8 -> 0) with no re-run behind it',
        path=DOC,
        old=T7_ROW,
        new=T7_ROW.replace('**FAILING** | **8** nodes', '**MET** | **0** nodes'),
        test_file=TEST,
        filter=DERIVED,
    ),
    Mutation(
        name='T8 quietly reduced 104 -> 32 (the figure this row carried for weeks)',
        path=DOC,
        old=T8_ROW,
        new=T8_ROW.replace('**104** findings', '**32** findings'),
        test_file=TEST,
        filter=DERIVED,
    ),
    # The SECOND figure in a cell. A reader that takes only the first number would miss this, and
    # a page count quoted after the set grew from 60 to 84 is a real instance in this phase.
    Mutation(
        name='T9 keeps 0 failures but claims the OLD page count (84 -> 60)',
        path=DOC,
        old=T9_ROW,
        new=T9_ROW.replace('over **84** pages', 'over **60** pages'),
        test_file=TEST,
        filter=DERIVED,
    ),
    # ---- a transcript that names nothing ---------------------------------------------------------
    Mutation(
        name='T7 points at a transcript that does not exist',
        path=DOC,
        old=T7_ROW,
        new=T7_ROW.replace('axe-AFTER-the-fixes.txt', 'axe-AFTER-the-fixes-v2.txt'),
        test_file=TEST,
        filter=DERIVED,
    ),
    # ---- the two copies of one verdict disagreeing, which is the original defect ------------------
    Mutation(
        name='§2 stops calling T7 FAILING while §2.1 still does (the §2/§3 split, re-made)',
        path=DOC,
        old='| **T7** | **accessibility** — axe-detectable WCAG 2.0/2.1 A and AA violations | '
            '**0 nodes**, every surface, every locale, every appearance | **CURRENTLY FAILING, '
            'and the word "every" is why.**',
        new='| **T7** | **accessibility** — axe-detectable WCAG 2.0/2.1 A and AA violations | '
            '**0 nodes**, every surface, every locale, every appearance | **The word "every" is '
            'why.**',
        test_file=TEST,
        filter=FAILING,
    ),
    # ---- a target silently dropped ---------------------------------------------------------------
    Mutation(
        name='T5 dropped from the targets table',
        path=DOC,
        old='| **T5** | platform site + docs **LCP**, worst load |',
        new='| **T5-withdrawn** | platform site + docs **LCP**, worst load |',
        test_file=TEST,
        filter=NINE,
    ),
    # ---- the deferral upgraded to a decision nobody took ----------------------------------------
    # `CLAUDE.md` §4.1: an engineering report deferring something is not an owner decision. This is
    # the edit that would close the requirement on nothing.
    Mutation(
        name='the INP deferral stops saying it is not an owner decision',
        path=DOC,
        old='**This deferral is an engineering recommendation, not an owner decision.**',
        new='**This deferral is recorded.**',
        test_file=TEST,
        filter=INP,
    ),
    Mutation(
        name='the INP deferral stops naming the owner question that carries it',
        path=DOC,
        old='**Raised 2026-12-01 as `J160`**',
        new='**Raised 2026-12-01**',
        test_file=TEST,
        filter=INP,
    ),
    # ---- the row and the document drifting apart again -------------------------------------------
    Mutation(
        name="the row's Evidence bullet stops naming the targets document (the GAP-305 shape)",
        path=MATRIX,
        old='; **`docs/development/phase-3/PHASE-03-PERFORMANCE-TARGETS.md`** (the nine targets,',
        new='; **the phase 3 targets file** (the nine targets,',
        test_file=TEST,
        filter=ROW,
    ),
    # DECLARED SURVIVOR, and it is the battery correcting the test rather than the test passing.
    # The row names the document TWICE -- once in the narrative, once as evidence -- so deleting
    # either mention leaves the fact true. The first version of the assertion read the WHOLE row
    # and this mutation survived it; the assertion is now scoped to the `Evidence` bullet, which is
    # where a reader looks for what backs a claim. A census satisfied by a second copy of the thing
    # it is counting is the hazard `CLAUDE.md` §3 records, met here in a governance test.
    Mutation(
        name='the row drops only its NARRATIVE mention, keeping the Evidence one',
        path=MATRIX,
        old='`docs/development/phase-3/PHASE-03-PERFORMANCE-TARGETS.md` sets **nine** targets',
        new='the phase 3 targets file sets **nine** targets',
        test_file=TEST,
        filter=ROW,
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
