#!/usr/bin/env python3
"""
P01-A3 — PROVING THE DISPOSITION RATCHET BITES, IN BOTH DIRECTIONS.

A3's whole history is a figure that drifted (8 -> 11 ledger rows with no `queue_refs`) **after** the
criterion was marked FAIL, in a document nothing was checking. Replacing that with a new document
nothing checks would be the same mistake with a later date on it, so the ratchet is mutated rather
than trusted.

FOUR MUTATIONS, one per direction of each half:

  1. A TWELFTH originating row appears with no `queue_refs` and nobody dispositions it.
  2. A dispositioned row GAINS a real reference, so the document now covers a row that does not
     need it.
  3. The document stops naming one of the eleven.
  4. The issue cross-link — the half of A3 that always held and that nothing asserted — is dropped
     from a row.

Run from the repository root:
  python3 tests/Support/bin/mutate-p01-a3-queue-ref-ratchet.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

LEDGER = 'docs/development/phase-1/phase-01-tasks.json'
DOC = 'docs/development/phase-1/PHASE-01-A3-QUEUE-REF-DISPOSITIONS.md'
TEST = 'tests/Unit/Governance/Phase01QueueRefDispositionTest.php'

MUTATIONS = [
    # NOTE — THE FIRST FORM OF ALL THREE LEDGER MUTATIONS SURVIVED, AND THE MUTATIONS WERE WRONG.
    # Each inserted a second `"queue_refs"` / `"issue"` key right after `"id"`, and `json_decode`
    # keeps the LAST occurrence of a duplicated object key — so the row's own real key overrode the
    # edit and nothing changed. A mutation that does not change behaviour reads as SURVIVED, i.e.
    # "the test cannot see the defect", when the truth is "the edit did not introduce one". That is
    # the first of the three ways CLAUDE.md records a mutation run lying, and it lies in the
    # direction that invents a test gap. They now mutate the real values.
    Mutation(
        name='a TWELFTH row loses its queue_refs and nobody dispositions it',
        path=LEDGER,
        old='"queue_refs": [\n        "S5"\n      ],',
        new='"queue_refs": [],',
        test_file=TEST,
        filter='test_the_rows_with_no_queue_refs_are_exactly_the_dispositioned_eleven',
    ),
    # NOTE — AND THE DUPLICATE-KEY TRAP CAUGHT THIS ONE A SECOND TIME. Inserting the key before
    # `"title"` still left the row's own `"queue_refs": []` further down to override it. The anchor
    # is now the row's REAL empty list, made unique by the tail of the `evidence` string that
    # precedes it (`"queue_refs": []` alone occurs eleven times, once per dispositioned row).
    Mutation(
        name='a dispositioned row gains a real reference, so the document over-covers',
        path=LEDGER,
        old='was 1779 passed / 5 failed.",\n      "queue_refs": [],',
        new='was 1779 passed / 5 failed.",\n      "queue_refs": ["S1"],',
        test_file=TEST,
        filter='test_the_rows_with_no_queue_refs_are_exactly_the_dispositioned_eleven',
    ),
    Mutation(
        name='the document stops naming one of the eleven',
        path=DOC,
        old='| `P1-TST-01` | taking the gate figures for PR #3 §12 | no |',
        new='| `P1-TST-99` | taking the gate figures for PR #3 §12 | no |',
        test_file=TEST,
        filter='test_the_disposition_document_names_every_one_of_them_and_no_others',
    ),
    Mutation(
        name='a ledger row loses its issue cross-link (the half of A3 nothing asserted before)',
        path=LEDGER,
        old='"issue": 15,',
        new='"issue": null,',
        test_file=TEST,
        filter='test_every_ledger_row_carries_its_issue_cross_link',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
