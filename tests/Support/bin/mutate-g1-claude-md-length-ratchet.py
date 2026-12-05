#!/usr/bin/env python3
r"""
MUTATION PROOF that CLAUDE.md's length ratchet still bites after the 2026-12-03 compression, and
EXACTLY how much headroom it leaves.

A length ratchet is the one kind that can be satisfied by over-compressing: trim four lines where
two were needed and the gate goes green with slack nobody measured, which is how the next lane
discovers the real boundary by tripping over it. So the boundary is measured here instead of
reasoned about, in both directions.

`ClaudeConfigurationTest::test_claude_md_does_not_restate_the_large_documents` asserts
`count(explode("\n", $md)) < 325`. The file ends with a newline, so that count is `wc -l` + 1 and
the real limit is `wc -l <= 323` -- the obvious reading of the assertion is off by one, which is
worth a mutation on its own.

After the compression CLAUDE.md is 322 lines, so:

  - ONE added line  -> 323 -> count 324 -> still passes. DECLARED SURVIVOR: this is the headroom,
    and declaring it is what makes the figure in the docblock evidence rather than arithmetic.
  - TWO added lines -> 324 -> count 325 -> fails, because 325 is not less than 325. CAUGHT.

The two together pin the boundary from both sides. Either alone would leave it unmeasured: a single
"two lines fails" mutation is equally consistent with the limit being anywhere at or below 324, and
a single "one line passes" mutation says nothing about where it stops.

Run from the repository root:
  python3 tests/Support/bin/mutate-g1-claude-md-length-ratchet.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CLAUDE_MD = 'CLAUDE.md'
TEST = 'tests/Unit/Ci/ClaudeConfigurationTest.php'
CASE = 'test_claude_md_does_not_restate_the_large_documents'

# A heading that occurs exactly once, used only as a place to add newlines.
ANCHOR = '## 5. Where to look'

MUTATIONS = [
    Mutation(
        name='CLAUDE.md grows by ONE line (the measured headroom)',
        path=CLAUDE_MD,
        old=ANCHOR,
        new=ANCHOR + '\n',
        test_file=TEST,
        filter=CASE,
        expected='survives',
    ),
    Mutation(
        name='CLAUDE.md grows by TWO lines (the ratchet must bite)',
        path=CLAUDE_MD,
        old=ANCHOR,
        new=ANCHOR + '\n\n',
        test_file=TEST,
        filter=CASE,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
