#!/usr/bin/env python3
"""
MUTATION PROOF for `P03-M0-01`'s provenance ratchet (2026-12-01).

THE EDIT THIS GUARDS AGAINST IS NOT STALENESS, IT IS FORGERY, and it is one line long.
`PHASE-03-DECISION-PROVENANCE.md`'s whole value is the distinction its §0 draws: a decision
register entry says *the owner decided X on date D* and IS authority; a provenance record says
*X is what the product does, here is the basis, and here is whether anybody with authority ever
ruled* — and is a question. Writing `DECIDED` into an owner-ruling cell, or minting a `D-` id
beside a decision, converts the first into the second and closes `P03-M0-01` on nothing.
`CLAUDE.md` §4.1 names that failure in terms: *"an engineering report deferring something is not"*
an owner decision.

A governance test reads prose, and prose assertions fail silently in a particular way: a regex that
stops matching makes the test pass over an EMPTY set rather than fail. So each assertion here is
driven from the other side — change the document, prove the test notices.

Run from the repository root:  python3 tests/Support/bin/mutate-p03-m0-01-provenance-ratchet.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Governance/Phase03DecisionProvenanceTest.php'
RECORD = 'docs/development/phase-3/PHASE-03-DECISION-PROVENANCE.md'
MATRIX = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md'

ALL_THREE = 'test_all_three_m0_decisions_are_recorded'
RULING = 'test_no_decision_claims_an_owner_ruling_that_has_not_happened'
NO_ID = 'test_the_record_mints_no_decision_id'
ROW = 'test_the_traceability_row_names_the_record_and_the_owner_question'

D2 = ('| 2 | **"Does the official website reuse the theme editor\'s publish machinery?"** | '
      '**NO** — fixed, code-owned pages | engineering, M5 §2, measured | **NONE** |')
D3_TAIL = '| engineering, M6 §2–3, measured | **NONE** |'

MUTATIONS = [
    # ---- the forgery, in both of its spellings ---------------------------------------------------
    Mutation(
        name='decision 2 upgraded from NONE to DECIDED (an owner ruling that never happened)',
        path=RECORD,
        old=D2,
        new=D2.replace('| **NONE** |', '| **DECIDED** — owner, during M5 |'),
        test_file=TEST,
        filter=RULING,
    ),
    Mutation(
        name='decision 3 given a `D-` id beside it, which asserts somebody with authority decided',
        path=RECORD,
        old=D3_TAIL,
        new='| engineering, M6 §2–3, measured | **NONE** — to be `D-46` |',
        test_file=TEST,
        filter=NO_ID,
    ),
    Mutation(
        name='the record stops declaring that it mints no decision id',
        path=RECORD,
        old='**No decision id is minted here.**',
        new='**Ids are handled elsewhere.**',
        test_file=TEST,
        filter=NO_ID,
    ),
    # ---- a decision dropped ----------------------------------------------------------------------
    # The two with no owner trace at all are exactly the ones a tidy-up would lose, and the
    # requirement is literally "the three decisions above are recorded".
    Mutation(
        name='decision 2 dropped from the at-a-glance table',
        path=RECORD,
        old=D2,
        new=D2.replace('| 2 |', '| - |', 1),
        test_file=TEST,
        filter=ALL_THREE,
    ),
    # ---- the row and the record drifting apart ---------------------------------------------------
    Mutation(
        name="the row's Evidence bullet stops naming the record (the GAP-305 mis-dispatch shape)",
        path=MATRIX,
        old='; **`docs/development/phase-3/PHASE-03-DECISION-PROVENANCE.md`** (all three,',
        new='; **the phase 3 provenance file** (all three,',
        test_file=TEST,
        filter=ROW,
    ),
    Mutation(
        name="the row's Next action stops naming `J75`, so an owner item reads as engineering",
        path=MATRIX,
        old='What is left is the owner\'s: `J75`, ratify all three or name which is overruled.',
        new='What is left is the owner\'s: ratify all three or name which is overruled.',
        test_file=TEST,
        filter=ROW,
    ),
    # DECLARED SURVIVOR, and it is the battery correcting the test rather than confirming it. The
    # row names `J75` FOUR times, so a whole-row assertion is satisfied by any one copy and says
    # nothing about the bullet a reader is dispatched from. The assertion is now scoped to
    # `Next action`; dropping the `Responsible` mention leaves that bullet, and the fact, intact.
    # A census satisfied by a second copy of the thing it counts is CLAUDE.md §3's hazard, met
    # twice in one session in two different governance tests.
    Mutation(
        name='the row drops only the `Responsible` mention of `J75`',
        path=MATRIX,
        old='because nothing engineering can do moves this row.',
        new='because nothing engineering can do moves it.',
        test_file=TEST,
        filter=ROW,
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
