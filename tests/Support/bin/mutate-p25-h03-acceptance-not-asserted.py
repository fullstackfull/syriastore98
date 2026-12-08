#!/usr/bin/env python3
"""
MUTATION PROOF for `P2.5-H-03`'s ratchet — `OwnerVisualAcceptanceIsNotAssertedSilentlyTest`.

WHAT IT GUARDS IS A DISJUNCTION, so the mutants come in two families: the ones that strip the
qualification while the register stays silent (must be CAUGHT), and the ones that go vacuous
(must also be CAUGHT, by the premises).

THE ONE THAT MUST SURVIVE IS NOT IN THE TABLE and is run by hand below: adding a dated register
entry recording the owner's visual acceptance must make the test pass WITHOUT the qualification,
because that is the state the row is waiting for. A ratchet that refused the resolution would be
worse than no ratchet -- it would make recording the owner's decision fail CI.

Run from the repository root:
  python3 tests/Support/bin/mutate-p25-h03-acceptance-not-asserted.py
"""

import os
import subprocess
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Governance/OwnerVisualAcceptanceIsNotAssertedSilentlyTest.php'
STATE = 'docs/development/PROJECT-STATE.md'
CORRECTIONS = 'docs/development/phase-2.5/PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md'
REGISTER = 'docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md'

EITHER = 'test_the_acceptance_claim_is_either_registered_or_qualified'
P_CLAIM = 'test_premise_the_project_state_still_makes_the_claim_this_file_guards'
P_DENIAL = 'test_premise_the_phase_document_still_denies_that_anything_is_approved'

MUTATIONS = [
    Mutation(
        name='THE SILENT CLOSURE: the whole qualification is deleted from the claim',
        path=STATE,
        old='**THAT SENTENCE IS AN ASSERTION AND NOT A\nQUOTED DECISION, AND IT IS TRACKED AS OPEN — see `P2.5-H-03`.**',
        new='',
        test_file=TEST,
        filter=EITHER,
    ),
    Mutation(
        name='the cross-reference survives but the words "assertion not a quoted decision" go',
        path=STATE,
        old='**THAT SENTENCE IS AN ASSERTION AND NOT A\nQUOTED DECISION, AND IT IS TRACKED AS OPEN — see `P2.5-H-03`.**',
        new='**Tracked as `P2.5-H-03`.**',
        test_file=TEST,
        filter=EITHER,
    ),
    Mutation(
        name='the row id is dropped, leaving a qualification that points nowhere',
        path=STATE,
        old='AND IT IS TRACKED AS OPEN — see `P2.5-H-03`.**',
        new='AND IT IS TRACKED AS OPEN.**',
        test_file=TEST,
        filter=EITHER,
    ),
    Mutation(
        name='THE GUARD GOES VACUOUS: the claim is reworded so the scan finds nothing',
        path=STATE,
        old='All 24 Premium surfaces were visually accepted by the owner after thirteen corrections',
        new='All 24 Premium surfaces were signed off by the owner after thirteen corrections',
        test_file=TEST,
        filter=P_CLAIM,
    ),
    Mutation(
        name='the phase document stops denying approval, so the contradiction premise is stale',
        path=CORRECTIONS,
        old='**No design is\nmarked approved**, here or anywhere else.',
        new='**The designs are approved**, here and anywhere else.',
        test_file=TEST,
        filter=P_DENIAL,
    ),
]


def resolution_must_pass() -> bool:
    """A dated register entry recording the acceptance must make the test pass WITHOUT the
    qualification -- otherwise this ratchet would block the owner's own decision from being
    recorded, which is the opposite of what the row asks for."""
    state_src = open(STATE).read()
    register_src = open(REGISTER).read()

    qualification = ('**THAT SENTENCE IS AN ASSERTION AND NOT A\n'
                     'QUOTED DECISION, AND IT IS TRACKED AS OPEN — see `P2.5-H-03`.**')
    assert state_src.count(qualification) == 1, 'qualification anchor is not unique'

    entry = ('\n## D-43 — **PREMIUM VISUAL ACCEPTANCE** (owner, 2026-12-01)\n\n'
             'A fabricated entry, written and removed by this script to prove the ratchet admits '
             'the resolution. It is never committed.\n')

    try:
        open(STATE, 'w').write(state_src.replace(qualification, '', 1))
        open(REGISTER, 'w').write(register_src + entry)
        done = subprocess.run(['php', 'artisan', 'test', TEST],
                              capture_output=True, text=True, timeout=300)
    finally:
        open(STATE, 'w').write(state_src)
        open(REGISTER, 'w').write(register_src)

    if 'Tests:' not in done.stdout:
        print('RESOLUTION CONTROL DID NOT RUN -- no "Tests:" line, so its result means nothing')
        print(done.stdout[-1200:])
        return False

    passed = ' failed' not in done.stdout
    print('\nMUST-PASS CONTROL: a dated register entry recording the acceptance, with the '
          'qualification removed -- '
          + ('PASSED, correctly: recording the owner\'s decision closes the ratchet instead of '
             'fighting it.'
             if passed else
             'FAILED, WRONGLY: this ratchet would make recording the owner\'s own decision red, '
             'which is worse than not having it.'))
    return passed


if __name__ == '__main__':
    code = run(MUTATIONS)
    sys.exit(0 if (resolution_must_pass() and code == 0) else 1)
