#!/usr/bin/env python3
"""Mutation battery for `Phase03DispositionsCoverEveryOpenRowTest` (`P03-ACC-05`).

A governance ratchet that is green on its first run has proved nothing: the thing it guards is
already in the state it wants. This battery breaks each guarded property, one at a time, and
requires the ratchet to go RED. Then it restores the file and checks the restore is
BYTE-IDENTICAL -- because a mutation battery that leaves a file subtly changed turns the next
agent's green run into a lie.

Both files are Markdown, so there is no compiled-Blade cache to invalidate (CLAUDE.md's third
cache); mtime is restored anyway, so a later `git status` is not noisy about it.

    python3 tests/Support/bin/mutate-p03-acc05-dispositions-ratchet.py
"""

import hashlib
import os
import subprocess
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))
TEST = "tests/Unit/Governance/Phase03DispositionsCoverEveryOpenRowTest.php"
MATRIX = "docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md"
DISPO = "docs/development/phase-3/PHASE-03-BLOCKED-DISPOSITIONS.md"

# (label, file, old, new, the case that must redden)
MUTATIONS = [
    (
        "an open row loses its disposition row",
        DISPO,
        "| `P03-M0-01` | E | **Register opened 2026-12-01** (`PHASE-03-DECISION-PROVENANCE.md`). Owner ratification of all three is what is left |\n",
        "",
        "every open phase 03 row has a disposition",
    ),
    (
        "a CLOSED row keeps a disposition (the direction that really rotted)",
        DISPO,
        "| `P03-M0-01` | E |",
        "| `P03-B-01` | E | Stale: this row is VERIFIED COMPLETE |\n| `P03-M0-01` | E |",
        "every disposed row is still open",
    ),
    (
        "a disposed row CLOSES in the matrix and the document is not updated",
        MATRIX,
        "### `P03-E-02` — 03-E Shared design and quality (OWNER-SUSPECTED GAP E)\n\n**Status: PARTIALLY IMPLEMENTED**",
        "### `P03-E-02` — 03-E Shared design and quality (OWNER-SUSPECTED GAP E)\n\n**Status: VERIFIED COMPLETE**",
        "every disposed row is still open",
    ),
    (
        "a NEW open row is spliced into the Phase 03 section and nobody disposes it",
        MATRIX,
        "### `P03-M0-01` — M0 Prerequisites gate",
        "### `P03-ZZ-99` — a newly tracked requirement\n\n**Status: PARTIALLY IMPLEMENTED**\n\n- **Gap:** nobody has disposed this.\n\n### `P03-M0-01` — M0 Prerequisites gate",
        "every open phase 03 row has a disposition",
    ),
    (
        "ONE of the three copies of the row count is typed wrong (the first version missed this)",
        DISPO,
        "## 7. Final dispositions — all 18",
        "## 7. Final dispositions — all 17",
        "every copy of the row count is the real one",
    ),
    (
        "the owner summary's verified figure is typed wrong",
        DISPO,
        "Phase 03 is **20 of 38** verified",
        "Phase 03 is **21 of 38** verified",
        "the phase figure and the open figure are the real ones",
    ),
    (
        "the owner summary's open figure is typed wrong",
        DISPO,
        "Of the 18 that are not",
        "Of the 17 that are not",
        "the phase figure and the open figure are the real ones",
    ),
    (
        "the four-way split stops adding up",
        DISPO,
        "**11 need a decision or a piece of content from you**",
        "**9 need a decision or a piece of content from you**",
        "the owner summary adds up",
    ),
    (
        "a group heading's size goes stale, which is what really happened here",
        DISPO,
        "## 2. Group A — engineering done or landing on this branch (6 rows)",
        "## 2. Group A — engineering done or landing on this branch (5 rows)",
        "every group size in the document matches the dispositions table",
    ),
    (
        "the summary group table's size goes stale",
        DISPO,
        "| **C** | 6 | a product decision",
        "| **C** | 7 | a product decision",
        "every group size in the document matches the dispositions table",
    ),
    (
        "a row moves group in the table and no heading follows it",
        DISPO,
        "| `CUST-005` | C |",
        "| `CUST-005` | B |",
        "every group size in the document matches the dispositions table",
    ),
    (
        "the Phase 03 section heading moves, so the row set cannot be resolved",
        MATRIX,
        "## Phase 03 Storefront",
        "## Phase 3 Storefront",
        "the phase 03 section resolves to a plausible number of rows",
    ),
    (
        "the unprefixed rows are renamed, which is what a prefix census would silently drop",
        MATRIX,
        "### `CUST-003`",
        "### `P03-CUST-003`",
        "the phase 03 section holds rows whose id is not prefixed",
    ),
]


def digest(path):
    with open(path, "rb") as handle:
        return hashlib.sha256(handle.read()).hexdigest()


def run_test():
    result = subprocess.run(
        ["php", "artisan", "test", TEST],
        cwd=ROOT, capture_output=True, text=True,
    )
    return result.returncode, result.stdout + result.stderr


def main():
    os.chdir(ROOT)

    code, output = run_test()
    if code != 0:
        print("PRECONDITION FAILED: the ratchet is not green before any mutation.")
        print(output[-2000:])
        return 2

    print("baseline: green\n")

    caught, survived = [], []

    for label, relative, old, new, expected_case in MUTATIONS:
        path = os.path.join(ROOT, relative)
        before = digest(path)
        stat = os.stat(path)

        with open(path, encoding="utf-8") as handle:
            source = handle.read()

        occurrences = source.count(old)
        if occurrences != 1:
            print(f"  SKIPPED  {label}\n           anchor occurs {occurrences} times, not once -- "
                  f"a mutation that does not land is not a survivor, it is a broken mutation.")
            survived.append(label + " (anchor did not resolve)")
            continue

        with open(path, "w", encoding="utf-8") as handle:
            handle.write(source.replace(old, new, 1))

        code, output = run_test()

        with open(path, "w", encoding="utf-8") as handle:
            handle.write(source)
        os.utime(path, (stat.st_atime, stat.st_mtime))

        after = digest(path)
        if after != before:
            print(f"  RESTORE FAILED on {relative} -- stopping so nothing is left mutated.")
            return 2

        if code == 0:
            print(f"  SURVIVED {label}")
            survived.append(label)
        elif expected_case in output:
            print(f"  CAUGHT   {label}\n           by: {expected_case}")
            caught.append(label)
        else:
            print(f"  CAUGHT (WRONG CASE) {label}\n"
                  f"           expected '{expected_case}' to redden; it did not appear in the failure.")
            survived.append(label + " (wrong case reddened)")

    print(f"\n{len(caught)} caught, {len(survived)} survived, {len(MUTATIONS)} mutations")

    code, output = run_test()
    if code != 0:
        print("POSTCONDITION FAILED: the ratchet is not green again after restore.")
        print(output[-2000:])
        return 2

    print("postcondition: green, and both files restored byte-identical")

    return 0 if not survived else 1


if __name__ == "__main__":
    sys.exit(main())
