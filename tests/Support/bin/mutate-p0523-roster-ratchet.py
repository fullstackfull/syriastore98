#!/usr/bin/env python3
"""
`P05-23` point 6 — prove the roster ratchet is load-bearing in BOTH directions.

The planted-harness direction cannot be a text mutation (it needs a FILE that does not exist), so
it is driven by hand and recorded in the test's own docblock and in the task report:

    create tests/Support/Security/bin/verify-zzz-roster-ratchet-probe-on-mysql.php
    -> `Tests: 1 failed, 2 passed`, the failure naming the planted stem   [CAUGHT]
    delete it -> green again

What IS a text mutation is everything on the runner's side, and those are here. Each one asks a
different question, which is the point: an earlier draft of one of these merely shadowed a
variable and changed the census's answer not at all -- a mutation aimed at the wrong question
passes while looking rigorous, which is not one of the three failure modes `mutate.py` guards.
"""

import sys, pathlib
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from mutate import Mutation, run

RUNNER = 'tests/Support/Security/bin/run-mysql-verifications.sh'
TEST = 'tests/Unit/Security/MysqlVerificationRosterIsCompleteTest.php'

MUTATIONS = [
    # A real registration removed: the harness is still on disk and nothing invokes it. This is the
    # exact state fourteen harnesses were once in while the roster printed that all had passed.
    Mutation(
        name='un-register a harness the runner invokes',
        path=RUNNER,
        old='run_one verify-sec13-migration-on-mysql \\',
        new='true verify-sec13-migration-on-mysql \\',
        test_file=TEST,
        filter='test_every_mysql_harness_on_disk_is_invoked_or_exempt_with_a_reason',
    ),
    # A harness invoked only through the `for label in` list: the loop is a SECOND registration
    # shape, and a recogniser that reads only `run_one` would report all eleven as unaccounted.
    # This asserts the loop arm is really being parsed rather than incidentally satisfied.
    Mutation(
        name='drop a harness from the for-label list (the loop arm must be parsed)',
        path=RUNNER,
        old='  verify-theme-version-integrity-on-mysql \\\n',
        new='',
        test_file=TEST,
        filter='test_every_mysql_harness_on_disk_is_invoked_or_exempt_with_a_reason',
    ),
    # A PHANTOM exemption: the entry names a harness that does not exist, so the roster reports
    # itself complete while that exemption guards nothing and reads as a considered decision.
    Mutation(
        name='point an exemption at a harness that does not exist',
        path=RUNNER,
        old='  verify-gate-f-schema-on-mysql          #',
        new='  verify-gate-f-schema-THAT-IS-GONE-on-mysql          #',
        test_file=TEST,
        filter='test_no_exemption_names_a_harness_that_no_longer_exists',
    ),
    # The runner must keep its own runtime guard. This test reads TEXT; the runner checks what it
    # actually invoked, which is the backstop for a `run_one` spelled some new way.
    # THE RUNNER'S OWN GUARD, in the three ways it can stop being one. The first draft of this
    # entry renamed `declare -a UNACCOUNTED=()` and SURVIVED -- that word appears four times in
    # the runner, so the assertion it faced was a substring search over 1,100 lines. The test now
    # asserts the three structural parts of the guard, and each one gets its own mutant.
    Mutation(
        name='stop the runner walking the harnesses on disk',
        path=RUNNER,
        old='for f in tests/Support/Security/bin/*-on-mysql.php; do',
        new='for f in tests/Support/Security/bin/NOTHING-AT-ALL.php; do',
        test_file=TEST,
        filter='test_the_runner_still_carries_its_own_completeness_guard',
    ),
    Mutation(
        name='silence the incomplete-roster report',
        path=RUNNER,
        old='echo "INCOMPLETE ROSTER: these scripts exist and this runner never invokes them."',
        new='echo "a note about the roster"',
        test_file=TEST,
        filter='test_the_runner_still_carries_its_own_completeness_guard',
    ),
    # The one that matters most: report, then carry on. A guard that does not fail the run is a
    # log line, and the roster goes on printing that every script passed -- the original defect.
    Mutation(
        name='report an incomplete roster and then exit 0',
        path=RUNNER,
        old='  echo "a reason. A script nobody runs is not evidence."\n  exit 1',
        new='  echo "a reason. A script nobody runs is not evidence."',
        test_file=TEST,
        filter='test_the_runner_still_carries_its_own_completeness_guard',
    ),
    # THE PREMISE ARM. A census that silently finds nothing passes, so the test asserts it found a
    # population first. Breaking the parse must fail LOUDLY on the premise rather than report a
    # clean roster -- the failure mode that makes a ratchet decoration.
    Mutation(
        name='break the exemption array name (the parse premise must fail, not pass empty)',
        path=RUNNER,
        old='declare -a NOT_RUNNABLE_WITHOUT_A_PRODUCTION_RESTORE=(',
        new='declare -a SOME_OTHER_ARRAY_NAME=(',
        test_file=TEST,
        filter='test_no_exemption_names_a_harness_that_no_longer_exists',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
