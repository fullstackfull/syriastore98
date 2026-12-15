#!/usr/bin/env python3
"""
`P06-04` / `P06-05` DECIDED: the two derived rows stay, and the double count they cause is disclosed.

WHY MUTATE A DOCUMENT. The thing being asserted is a DISCLOSURE, and a disclosure is the easiest
kind of ratchet to write vacuously: a test that greps the document for words the same change just
wrote into it passes whatever happens next. So each of the four assertions is driven by removing
exactly the thing it claims to protect, and the interesting half is that the four failures must be
DIFFERENT -- if two mutants are caught by the same case, one of the two assertions is decoration.

THE FOURTH IS THE ONE WORTH THE FILE. "A derived aggregate is never VERIFIED COMPLETE" guards a
direction nobody is tempted by today, so it is the assertion most likely to be quietly deleted as
pointless by a later reader tidying up. A mutant that marks the row complete and is CAUGHT is the
argument for keeping it.

Run from the repository root:
  python3 tests/Support/bin/mutate-p0604-p0605-derived-aggregate.py
  python3 tests/Support/bin/mutate-p0604-p0605-derived-aggregate.py --check
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

TEST = 'tests/Unit/Governance/DerivedPhase06RowsDiscloseTheirAggregateTest.php'
DOC = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md'

MUTATIONS = [
    Mutation(
        name='P06-04 stops saying it is an aggregate, so the double count is silent again',
        path=DOC,
        old='this row is a **DERIVED AGGREGATE** of `CTRL-001`',
        new='this row is a **derived summary** of `CTRL-001`',
        test_file=TEST,
        filter='test_each_derived_row_discloses_that_it_is_an_aggregate',
    ),
    Mutation(
        name='P06-04 names six of its seven obligations, so a reader cannot check the count',
        path=DOC,
        old='`OPS-001`, `OPS-002` and `OPS-003`, each of which has its own section',
        new='`OPS-001` and `OPS-002`, each of which has its own section',
        test_file=TEST,
        filter='test_each_derived_row_names_the_obligations_it_stands_for',
    ),
    Mutation(
        name='ADM-002 loses its own section, so P06-05 becomes its only tracking',
        path=DOC,
        old='### `ADM-002`',
        new='### ADM-002 (no longer a row)',
        test_file=TEST,
        filter='test_every_obligation_named_has_a_row_of_its_own',
    ),
    Mutation(
        name='P06-05 is marked VERIFIED COMPLETE, counting ADM-001/002 as delivered twice',
        path=DOC,
        # RE-POINTED 2026-12-13, and the re-pointing is the thing to notice. The anchor was
        # `**Status: OWNER DECISION REQUIRED**` spelled out in full, so when that row was re-termed
        # to `PARTIALLY IMPLEMENTED` -- because its own measured fields said nothing was waiting on
        # the owner -- the mutation stopped matching and PROVED NOTHING while still being counted on
        # the roster. The dead-anchor check caught it, which is what that check is for. The anchor is
        # now the heading plus the label ALONE, without the dated parenthetical that follows it, so a
        # further re-term of the explanation does not kill it again; only a change to the label does,
        # and a change to the label is exactly what this mutation is about.
        old='### `P06-05` — Phase 06 — scope (derived)\n\n**Status: PARTIALLY IMPLEMENTED**',
        new='### `P06-05` — Phase 06 — scope (derived)\n\n**Status: VERIFIED COMPLETE**',
        test_file=TEST,
        filter='test_a_derived_aggregate_is_never_marked_verified_complete',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
