#!/usr/bin/env python3
r"""
DID A MERGE REVERT A ROW PROMOTION? -- the check that found `P01-LEDGER-OWN-12`.

WHY THIS EXISTS. On 2026-12-01 commit `0fbb04754` promoted `P01-LEDGER-OWN-12` to VERIFIED
COMPLETE, with 27 test cases and 13 mutations behind it. That commit is an ancestor of the
integrated head: its test file, its mutation script and its three fixed theme layouts all survived.
Only the matrix ROW reverted, to `PARTIALLY IMPLEMENTED` and its stale "Not established from code in
this pass" text.

AND NOTHING WAS LEFT INCONSISTENT TO NOTICE. `docs/development/tools/resync-traceability-summaries.py`
recomputes the status table, the headline, the project-wide sentence and the per-phase table FROM THE
ROWS, so every derived figure agreed with a matrix in which the promotion had been undone -- Phase 01
read 22 verified and was *correct* about the rows it had. `MasterPlanTraceabilityCountsTest` passed.
A self-consistent summary is not evidence that a row survived a merge.

WHAT IT DOES. For every commit that touched the matrix, read that commit's version of the file, and
report any row that was VERIFIED COMPLETE there and is not VERIFIED COMPLETE at HEAD. A row can
legitimately move DOWN -- `P05-14` did, and the matrix calls that "the document working" -- so a hit
is a question, not a verdict: open the commit, read why it promoted the row, and decide whether the
head's status is a re-trace or a loss. A loss reads as a row whose text is the PRE-promotion text.

WHY IT IS A SCRIPT AND NOT A TEST, which is the same reasoning CLAUDE.md §3 gives for
`tests/Support/Security/bin/`: it needs real history. A CI checkout is commonly `depth: 1`, where
`git log` returns one commit and this check would pass having compared nothing -- the "test that
cannot fail" shape. A conditionally-skipped test would instead break the declared outcome set. So it
states its precondition and refuses rather than skipping.

Run from the repository root, after any merge into an integration branch:
  python3 tests/Support/bin/audit-lost-row-promotions.py
  python3 tests/Support/bin/audit-lost-row-promotions.py --limit 200

Exit 0 = no row lost a promotion. Exit 1 = at least one to look at. Exit 2 = precondition not met.
"""

from __future__ import annotations

import argparse
import re
import subprocess
import sys

MATRIX = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md'
VERIFIED = 'VERIFIED COMPLETE'


def statuses_at(ref: str) -> dict[str, str]:
    """{row id: status} for the matrix as it stood at `ref`. Empty if the file was not there."""
    try:
        source = subprocess.run(
            ['git', 'show', f'{ref}:{MATRIX}'],
            capture_output=True, text=True, check=True,
        ).stdout
    except subprocess.CalledProcessError:
        return {}

    found: dict[str, str] = {}
    row = None

    for line in source.split('\n'):
        heading = re.match(r'^### `([^`]+)`', line)
        if heading:
            row = heading.group(1)
            continue
        status = re.match(r'^\*\*Status:\s*(.*?)\*\*', line)
        # FIRST status under the heading only: a row's prose quotes other statuses.
        if status and row and row not in found:
            found[row] = status.group(1).strip()

    return found


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument('--limit', type=int, default=120,
                        help='how many matrix-touching commits to look back over')
    args = parser.parse_args()

    head = statuses_at('HEAD')

    if not head:
        print(f'PRECONDITION NOT MET: {MATRIX} is not readable at HEAD.', file=sys.stderr)
        return 2

    log = subprocess.run(
        ['git', 'log', f'-{args.limit}', '--format=%H%x09%s', '--', MATRIX],
        capture_output=True, text=True, check=True,
    ).stdout.strip()

    commits = [l.split('\t', 1) for l in log.split('\n') if l.strip()]

    if len(commits) < 2:
        print('PRECONDITION NOT MET: this clone has fewer than two commits touching the matrix '
              '(a shallow checkout?). Nothing was compared, and that is NOT a pass.', file=sys.stderr)
        return 2

    print(f'{len(head)} rows at HEAD; comparing against {len(commits)} commits that touched the matrix')

    questions: dict[str, tuple[str, str, str]] = {}

    for sha, subject in commits:
        for row, status in statuses_at(sha).items():
            if status != VERIFIED:
                continue
            now = head.get(row)
            if now == VERIFIED:
                continue
            if row not in questions:
                questions[row] = (sha, subject, now or 'ABSENT AT HEAD')

    if not questions:
        print(f'\nOK — no row that was {VERIFIED} in any of those commits is anything else at HEAD.')
        return 0

    print(f'\n{len(questions)} row(s) to look at:\n')
    for row, (sha, subject, now) in sorted(questions.items()):
        print(f'  {row}')
        print(f'    was {VERIFIED} in {sha[:9]}  {subject[:88]}')
        print(f'    is  {now} at HEAD')
        print(f'    read it with:  git show {sha[:9]} -- {MATRIX}')
        print()

    print('A row may legitimately move DOWN on a re-trace -- the matrix records `P05-14` doing so and')
    print('calls it "the document working". A LOSS looks different: the row carries its PRE-promotion')
    print('text, and the commit that promoted it is an ancestor of this head.')

    return 1


if __name__ == '__main__':
    sys.exit(main())
