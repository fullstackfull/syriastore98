#!/usr/bin/env python3
"""
MUTATION PROOF for `RowsDoNotNameCompletedRequirementsTest::test_the_declared_set_declares_each_naming_row_exactly_once`.

THE MUTANT IS THE REAL EVENT, NOT AN INVENTED ONE. On 2026-12-01 the integrator promoted a row,
this census reddened on two rows naming it, they declared the pair -- and the run STAYED RED,
because a second `'P01-G5' => [...]` key had joined an array literal that already had one and PHP
keeps only the last with no error at any level. The declaration they could see in the source was
not in the array. Mutant 1 reproduces that exactly.

MUTANT 2 IS THE VACUITY ARM. The check reads the literal out of the file with a regular expression,
so the one way it can go quietly useless is for that expression to stop matching how the keys are
written -- and then a duplicate is invisible and the assertion passes over an empty list. Changing
the indent of a key takes it out of the scan's reach, and the count floor against the constant is
what says so.

Run from the repository root:
  python3 tests/Support/bin/mutate-governance-duplicate-declared-key.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Governance/RowsDoNotNameCompletedRequirementsTest.php'
ONCE = 'test_the_declared_set_declares_each_naming_row_exactly_once'

MUTATIONS = [
    Mutation(
        name="THE INTEGRATOR'S OWN FAILURE: a second 'P01-G5' key, which PHP silently keeps instead",
        path=TEST,
        old="        'P01-G5' => [",
        new="        'P01-G5' => ['P01-E4' => 'a declaration that will be silently discarded'],\n"
            "        'P01-G5' => [",
        test_file=TEST,
        filter=ONCE,
    ),
    Mutation(
        name='a duplicate of a key added in this session (CTRL-001), to prove it is not P01-G5-specific',
        path=TEST,
        old="        'CTRL-001' => ['P06-08' =>",
        new="        'CTRL-001' => ['P06-08' => 'discarded'],\n        'CTRL-001' => ['P06-08' =>",
        test_file=TEST,
        filter=ONCE,
    ),
    Mutation(
        name='THE SCAN GOES BLIND: a key is re-indented out of the regular expression\'s reach',
        path=TEST,
        old="        'P01-G5' => [",
        new="          'P01-G5' => [",
        test_file=TEST,
        filter=ONCE,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
