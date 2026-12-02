#!/usr/bin/env python3
"""
`P02-XC-01` / `GAP-520` — PROVE `PerformanceComparabilityIsReachableTest` MEASURES WHAT IT CLAIMS.

The file used to pin a negative (*the comparison cannot be produced*). `GAP-520` is now settled --
`loadPerCpu` discloses rather than gates -- so it pins the ANSWER, and the mutations change with
it. Each is a way the decision could be undone or over-applied, and the matching case must notice:

  1. `loadPerCpu` GOES BACK INTO THE GATE. This is the state before GAP-520, and it is the one
     regression that silently refuses every comparison the row asks for.

  2. `loadPerCpu` IS DELETED INSTEAD OF DEMOTED. Over-applying the decision: the gate is gone and
     so is the disclosure the decision rests on, leaving the harness recording a value nothing
     prints. The case that reads both contract lists must notice.

  3. A GATING FIELD IS DROPPED. `debugbarInPage` leaving `COMPARABILITY_KEYS` is a real weakening
     dressed as the same change -- the debugbar alone moved every figure on this harness by roughly
     an order of magnitude.

  4. THE COMPARATOR STOPS PRINTING THE DISCLOSED TABLE. The value is recorded and nothing shows it,
     which is the quiet version of mutation 2.

  5. THE HARNESS STOPS RECORDING A TWO-DECIMAL AVERAGE. Two decimals is what makes `1.84` against
     `0.26` readable; a coarser recording is a second decision about what is disclosed.

  6. `absent()` BECOMES FALSY. The positive control is what stops "the comparator refuses
     everything" satisfying the refusal cases, so it has to be shown capable of failing:
     `debugbarInPage: false` then reads as unrecorded and the comparable pair is refused.

    python3 tests/Support/bin/mutate-p02xc01-comparability-reachable.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run   # noqa: E402

TEST = 'tests/Unit/Ci/PerformanceComparabilityIsReachableTest.php'
CONTRACT = 'docs/development/phase-2/tools/performance-baseline-contract.cjs'
HARNESS = 'docs/development/phase-2/tools/measure-performance-baseline.cjs'
COMPARATOR = 'docs/development/phase-2/tools/compare-performance-baselines.cjs'

MUTATIONS = [
    Mutation(
        name='1. loadPerCpu goes back into the gate, refusing every real pair of runs',
        path=CONTRACT,
        old="const COMPARABILITY_KEYS = ['node', 'php', 'cpus', 'method', 'debugbarInPage'];",
        new="const COMPARABILITY_KEYS = ['node', 'php', 'cpus', 'method', 'debugbarInPage', 'loadPerCpu'];",
        test_file=TEST,
        filter='test_the_load_field_is_disclosed_and_does_not_gate',
    ),
    Mutation(
        name='1b. and the same mutation must stop the quiet-machine pair being compared',
        path=CONTRACT,
        old="const COMPARABILITY_KEYS = ['node', 'php', 'cpus', 'method', 'debugbarInPage'];",
        new="const COMPARABILITY_KEYS = ['node', 'php', 'cpus', 'method', 'debugbarInPage', 'loadPerCpu'];",
        test_file=TEST,
        filter='test_two_readings_of_the_same_quiet_machine_are_now_compared',
    ),
    Mutation(
        name='2. loadPerCpu is DELETED rather than demoted, so the disclosure goes too',
        path=CONTRACT,
        old="const DISCLOSED_KEYS = ['loadPerCpu'];",
        new="const DISCLOSED_KEYS = [];",
        test_file=TEST,
        filter='test_the_load_field_is_disclosed_and_does_not_gate',
    ),
    Mutation(
        name='3. a GATING field is dropped, which is a real weakening and not GAP-520',
        path=CONTRACT,
        old="const COMPARABILITY_KEYS = ['node', 'php', 'cpus', 'method', 'debugbarInPage'];",
        new="const COMPARABILITY_KEYS = ['node', 'php', 'cpus', 'method'];",
        test_file=TEST,
        filter='test_the_load_field_is_disclosed_and_does_not_gate',
    ),
    Mutation(
        name='4. the comparator stops printing the disclosed conditions',
        path=COMPARATOR,
        old='    if (DISCLOSED_KEYS.length > 0) {',
        new='    if (false && DISCLOSED_KEYS.length > 0) {',
        test_file=TEST,
        filter='test_two_readings_of_the_same_quiet_machine_are_now_compared',
    ),
    Mutation(
        name='5. the harness records the load to the nearest whole number',
        path=HARNESS,
        old="loadPerCpu: Number((require('os').loadavg()[0] / require('os').cpus().length).toFixed(2)),",
        new="loadPerCpu: Number((require('os').loadavg()[0] / require('os').cpus().length).toFixed(0)),",
        test_file=TEST,
        filter='test_the_harness_records_the_load_as_a_two_decimal_average',
    ),
    Mutation(
        name='6. absent() becomes falsy, so a recorded `false` reads as unrecorded',
        path=CONTRACT,
        old='    return value === undefined || value === null;',
        new='    return ! value;',
        test_file=TEST,
        filter='test_two_runs_identical_in_every_contract_field_are_differenced',
    ),
]

if __name__ == '__main__':
    raise SystemExit(run(MUTATIONS))
