#!/usr/bin/env python3
"""
`P02-XC-01` — PROVE THE RE-POINTED COMPARISON GATE STILL BITES, NOW THAT IT ASSERTS THE OPPOSITE.

Until 2026-12-13 `PerformanceBaselineComparisonTest` pinned the recorded comparison as **NOT
COMPARABLE** and named the three reasons. The second real harness run was taken on 2026-12-13
(12 screens, 0 skipped, `loadPerCpu` 0.13) and the pair 2026-12-01 → 2026-12-13 matches every
gating field, so the row's own prediction fired: *"that case fails at that moment by design."*

A gate whose verdict is inverted is the easiest place in this repository to weaken a check while
believing you updated it, because "it went green" is the expected outcome of the legitimate change
as well as of the illegitimate one. So the replacement case is mutated rather than trusted. Each
mutation below is a way the new claim could be satisfied by something that is not a comparison:

  1. THE VERDICT IS FLIPPED IN THE RECORDED FILE. The crudest form, and the one the `--check` case
     is meant to catch as a hand edit. Both the generated-file case and the verdict case must go
     red, so it is run twice.

  2. A GATING FIELD IS REPORTED AS `differs` WHILE THE VERDICT STAYS `COMPARABLE`. This is the
     shape a hand-edited table takes: the headline is right and one row underneath it is not. Only
     the per-field regex notices, and it is the reason that loop exists instead of a single
     assertion that the word `same` appears somewhere in the document.

  3. THE COMPARATOR STOPS WRITING PER-SCREEN ROWS AT ALL. "COMPARABLE" with no arithmetic beneath
     it satisfies every verdict assertion and tells a reader nothing — this project's "the test
     cannot tell the two readings apart". The committed file then stops being the comparator's
     output, so the generated-file case is the one that must notice.

     THE ROW-COUNT ASSERTION IS NOT PROVED BY THIS SCRIPT, and that is stated rather than implied:
     emptying a hundred table rows is not a single-anchor edit, so it was falsified by hand instead
     — `COMPARISON.md` regenerated from two IDENTICAL baselines, which really does print
     `**COMPARABLE.**` above an empty delta table, and
     `test_the_recorded_comparison_is_comparable_and_differences_are_printed` fails on it with
     *"says COMPARABLE and prints almost no per-screen differences"*. Measured 2026-12-13.

  4. THE EARLIER RUN IS RE-POINTED BACK AT THE 2026-11-01 COMMIT. The regression that undoes the
     whole move: that pair can never be comparable (`node` v22.23.4 against v22.23.5, and no
     `debugbarInPage` recorded at all), so the generated-file case must refuse the recorded
     comparison against it. This one mutates the TEST rather than the artefact, because the stale
     key is the defect being guarded against.

  5. THE DISCLOSED FIELD IS DELETED FROM THE RECORDED FILE. `GAP-520` demoted `loadPerCpu` from
     gating to disclosed; deleting it instead of demoting it is the over-application the sibling
     script pins on synthetic runs, and this pins it on the committed artefact.

Mutation 1 is applied to a GENERATED file. That is deliberate: `COMPARISON.md` carries a "Generated.
Do not edit." header precisely because somebody once hand-wrote a figure into its sibling, and the
mutation asks whether the gate that exists for that reason actually fires.

    python3 tests/Support/bin/mutate-p02xc01-recorded-comparison.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main   # noqa: E402

TEST = 'tests/Unit/Ci/PerformanceBaselineComparisonTest.php'
COMPARISON = 'docs/development/phase-2/evidence/performance-baseline/COMPARISON.md'
COMPARATOR = 'docs/development/phase-2/tools/compare-performance-baselines.cjs'

VERDICT = ('**COMPARABLE.** Every field the contract names is recorded in both runs and identical,')

MUTATIONS = [
    Mutation(
        name='1. the recorded verdict is flipped by hand — the generated-file check must refuse it',
        path=COMPARISON,
        old=VERDICT,
        new='**NOT COMPARABLE.** Every field the contract names is recorded in both runs and identical,',
        test_file=TEST,
        filter='test_the_recorded_comparison_is_generated_and_not_hand_edited',
    ),
    Mutation(
        name='1b. and the verdict case itself must refuse it',
        path=COMPARISON,
        old=VERDICT,
        new='**NOT COMPARABLE.** Every field the contract names is recorded in both runs and identical,',
        test_file=TEST,
        filter='test_the_recorded_comparison_is_comparable_and_differences_are_printed',
    ),
    Mutation(
        name='2. one gating field reports `differs` under an unchanged COMPARABLE verdict',
        path=COMPARISON,
        old='| `debugbarInPage` | `false` | `false` | same |',
        new='| `debugbarInPage` | `false` | `true` | **differs** |',
        test_file=TEST,
        filter='test_the_recorded_comparison_is_comparable_and_differences_are_printed',
    ),
    Mutation(
        name='3. the comparator stops writing per-screen rows, so the committed file is not its output',
        path=COMPARATOR,
        old='                if (absent(left) || absent(right) || left === right) {',
        new='                if (true || absent(left) || absent(right) || left === right) {',
        test_file=TEST,
        filter='test_the_recorded_comparison_is_generated_and_not_hand_edited',
    ),
    Mutation(
        name='4. the earlier run is re-pointed back at the 2026-11-01 commit, which can never match',
        path=TEST,
        old="private const EARLIER_RUN_COMMIT = '5808dcb7a';",
        new="private const EARLIER_RUN_COMMIT = '4852b380d';",
        test_file=TEST,
        filter='test_the_recorded_comparison_is_generated_and_not_hand_edited',
    ),
    Mutation(
        name='5. the disclosed-but-not-gating field is deleted from the recorded comparison',
        path=COMPARISON,
        old='| `loadPerCpu` | **unrecorded** | `0.13` | **unrecorded** |',
        new='| (nothing disclosed) | | | |',
        test_file=TEST,
        filter='test_the_recorded_comparison_is_comparable_and_differences_are_printed',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
