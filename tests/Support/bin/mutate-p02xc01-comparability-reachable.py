#!/usr/bin/env python3
"""
`P02-XC-01` — PROVE `PerformanceComparabilityIsReachableTest` MEASURES WHAT IT CLAIMS.

The file's whole value is a negative: *the comparison this row asks for cannot be produced by the
run its next action describes.* A negative claim is the easiest kind to assert vacuously, so each
of the three load-bearing cases is driven against a mutation that should break it:

  1. `loadPerCpu` LEAVES THE CONTRACT. That is one of the two GAP-520 options, and if it is ever
     taken, both of this file's refusal cases must stop holding -- they describe a gate that no
     longer exists. A test that stayed green through it would be asserting about a field nothing
     reads.

  2. THE HARNESS STOPS RECORDING A TWO-DECIMAL AVERAGE. `toFixed(0)` is the cheapest version of the
     other GAP-520 option: a value two runs on a quiet box really could agree on. The case that
     reads the harness's source must notice.

  3. `absent()` BECOMES FALSY. The positive control is what stops "the comparator refuses
     everything" satisfying every other case, so it has to be shown capable of failing:
     `debugbarInPage: false` then reads as unrecorded and the comparable pair is refused. This is
     the same mutation the sibling file drives, and it is here because the control is MINE.

    python3 tests/Support/bin/mutate-p02xc01-comparability-reachable.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run   # noqa: E402

TEST = 'tests/Unit/Ci/PerformanceComparabilityIsReachableTest.php'
CONTRACT = 'docs/development/phase-2/tools/performance-baseline-contract.cjs'
HARNESS = 'docs/development/phase-2/tools/measure-performance-baseline.cjs'

MUTATIONS = [
    Mutation(
        name='1. loadPerCpu leaves the contract, so the committed baseline lacks nothing',
        path=CONTRACT,
        old="const COMPARABILITY_KEYS = ['node', 'php', 'cpus', 'method', 'debugbarInPage', 'loadPerCpu'];",
        new="const COMPARABILITY_KEYS = ['node', 'php', 'cpus', 'method', 'debugbarInPage'];",
        test_file=TEST,
        filter='test_a_single_further_run_cannot_produce_a_comparison',
    ),
    Mutation(
        name='1b. and the same mutation must stop the quiet-machine refusal holding',
        path=CONTRACT,
        old="const COMPARABILITY_KEYS = ['node', 'php', 'cpus', 'method', 'debugbarInPage', 'loadPerCpu'];",
        new="const COMPARABILITY_KEYS = ['node', 'php', 'cpus', 'method', 'debugbarInPage'];",
        test_file=TEST,
        filter='test_two_readings_of_the_same_quiet_machine_are_refused',
    ),
    Mutation(
        name='2. the harness records the load to the nearest whole number',
        path=HARNESS,
        old="loadPerCpu: Number((require('os').loadavg()[0] / require('os').cpus().length).toFixed(2)),",
        new="loadPerCpu: Number((require('os').loadavg()[0] / require('os').cpus().length).toFixed(0)),",
        test_file=TEST,
        filter='test_the_harness_records_the_load_as_a_two_decimal_average',
    ),
    Mutation(
        name='3. absent() becomes falsy, so a recorded `false` reads as unrecorded',
        path=CONTRACT,
        old='    return value === undefined || value === null;',
        new='    return ! value;',
        test_file=TEST,
        filter='test_two_runs_identical_in_every_contract_field_are_differenced',
    ),
]

if __name__ == '__main__':
    raise SystemExit(run(MUTATIONS))
