#!/usr/bin/env python3
"""
`P05-23` -- MUTATIONS OVER THE GENERATED EIGHT-POINT RECORD.

A generated document plus a `--check` test is a shape that passes very easily: if the test compares
the document with itself, or the parser matches nothing, every case is green. Both failure modes
have already happened in this repository -- `Phase04FindingDispositionsAreGeneratedTest`'s docblock
records a parser that matched 18 of 94 rows and reported zero problems, and this record's own
generator produced figures of 157, 150 and 372 by counting files. So each case gets a mutant that
stages the event it claims to catch, and every mutant edits the DOCUMENT, because a hand edit of a
generated file is exactly what the artefact has to survive.

  D1  a line appended to the record            -> the `--check` equality case
  D2  a coverage figure inflated past its own  -> the no-figure-exceeds-its-subjects case; this is
      total                                       the mutant for the two parser failures above
  D3  the measured MySQL reason deleted        -> the stated-blocks case. A block becoming a blank
                                                  is the misreading the record exists to prevent
  D4  a slice row removed                      -> the every-slice-has-a-row case
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Governance/P0523EightPointRecordIsGeneratedTest.php'
DOC = 'docs/development/phase-5/PHASE-05-P05-23-EIGHT-POINT-RECORD.md'

MUTATIONS = [
    Mutation(
        name='D1 the generated record is edited by hand',
        path=DOC,
        old='# `P05-23` — the per-slice eight-point record\n',
        new='# `P05-23` — the per-slice eight-point record\n\nA sentence somebody typed in.\n',
        test_file=TEST,
        filter='test_the_committed_record_is_exactly_what_the_generator_produces',
    ),
    Mutation(
        name='D2 a coverage figure is inflated past the subjects its slice names',
        path=DOC,
        old='| `P5-4` | Merchant analytics dashboard | 8 | `ARTEFACT` (8/8) |',
        new='| `P5-4` | Merchant analytics dashboard | 8 | `ARTEFACT` (157/8) |',
        test_file=TEST,
        filter='test_no_coverage_figure_exceeds_the_subjects_its_slice_names',
    ),
    Mutation(
        name='D3 the measured reason point 6 is blocked is deleted',
        path=DOC,
        old='  MySQL: SQLSTATE[HY000] [2002] Connection refused"*. So **none** of the harnesses on\n',
        new='  MySQL."*. So **none** of the harnesses on\n',
        test_file=TEST,
        filter='test_the_record_states_each_unmeasurable_point_rather_than_leaving_it_blank',
    ),
    Mutation(
        name='D4 a slice row is removed from the table',
        path=DOC,
        old='| `P5-6` | Retention and repeat purchase',
        new='| `P5-6x` | Retention and repeat purchase',
        test_file=TEST,
        filter='test_every_slice_heading_in_the_plan_has_a_row_in_the_record',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
