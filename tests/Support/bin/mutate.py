#!/usr/bin/env python3
"""
THE MUTATION HARNESS. Apply a one-line change that SHOULD break a test, and prove the test notices.

This project's TDD rule is stricter than the vendored skill's: after a fix, revert it and confirm
the test fails again. The skill's rule catches a test that never ran; ours catches a test that
passes for the wrong reason, which is the failure mode that has actually bitten here. This script
is that second check, made repeatable -- and it exists as a file because three earlier mutation runs
were meaningless from shell escaping alone (`\\$`, `\\\\App`) and reported "passed" against code that
had not been mutated.

THREE WAYS A MUTATION RUN LIES, all three measured in this repository and all three guarded here.

 1. THE ANCHOR DID NOT MATCH. A `str.replace` that finds nothing changes nothing, so the test
    passes and the mutation reads as "survived" -- or worse, as "the code is fine". Every mutation
    asserts its anchor occurs EXACTLY ONCE before writing.

 2. THE FILTER MATCHED NO TEST. PHPUnit exits 0 when `--filter` selects nothing, so an empty run
    is indistinguishable from a passing one. Measured 2026-11-21: six mutations in a row reported
    "SURVIVED" because the filters were Pest DISPLAY names (`hostile host round trips`) and the
    method names have underscores. A run with no `Tests:` summary line is rejected, not counted.

 3. A STALE COMPILED BLADE SERVES THE MUTATED VIEW AFTER THE REVERT. This one cost a real false
    reading on 2026-11-21 and is the subtlest of the three. `shutil.copy` does NOT preserve mtime,
    so copy-then-move-back gives the restored file the mtime of the COPY, which is EARLIER than the
    compiled view Blade wrote during the mutated run. Blade recompiles only when the source is
    newer than the compiled file, so the next run renders the MUTATION -- the view's test then fails
    against correct source, and in the opposite direction a mutation would look CAUGHT when the
    test never saw it. The mtime is restored and `view:clear` is run after any Blade mutation.

 4. AN EXPECTED SURVIVOR AND A REAL ONE WERE FILED IN THE SAME LIST. Some mutations are genuinely
    equivalent and are kept to RECORD that, with the reasoning beside them. Before 2026-12-01 the
    harness had no way to say so: those scripts' exit code was permanently 1, and a real survivor
    sat in the same line as the by-design ones, where nobody would see it arrive. That is the same
    conflation this file already warns about for unmatched anchors -- and it is how five stale
    anchors got filed among the survivors of `mutate-social-login-cross-store.py` and went
    unnoticed. Declare `expected='survives'` and the harness checks the set in BOTH directions:
    an unexpected survivor fails, and so does a declared survivor that is now CAUGHT, because that
    means the equivalence argument written beside it no longer holds and should be re-read.

 5. NOTHING EVER RUNS THE HARNESS, SO (1) AND (2) BECOME PERMANENT AND SILENT. Measured
    2026-12-03 on the two `J39` rosters: FOUR anchors were dead -- two in each -- including the
    revert of the `J39`-b bound, which is the single most important mutation in that set. Each
    printed `anchor appears 0 times -- NOT APPLIED, proves nothing`, and nothing in the suite
    executed either script: the only tests that read them ratchet the roster COUNT and some
    docstring words, which a dead anchor does not change. So a mutation can stop measuring
    anything the moment an unrelated change edits the line it quotes, and no gate says so. Two of
    the four had been killed by the very fixes they were written to guard (`J49`(B) renamed an
    argument, `GAP-1228` added a cast), and one named a test that had been renamed.

    `check()` is the cheap half of the answer, meant to be called from a test: it asserts that
    every anchor occurs EXACTLY ONCE in its file and that every filter names a method that
    exists, which is (1) and (2) asked statically. It does not run anything, so it is seconds
    rather than minutes and belongs in CI; the full `run()` stays a human instrument.

Usage: a caller imports `run()` and passes a list of Mutation tuples, or `main()` to get
`--check` as well. There is deliberately no general CLI: a mutation list is written for one change
and is not a reusable fixture.
"""

from __future__ import annotations

import os
import shutil
import subprocess
import sys
from dataclasses import dataclass


@dataclass(frozen=True)
class Mutation:
    name: str
    path: str
    old: str
    new: str
    test_file: str
    # The METHOD name, not the Pest display name. `test_foo_bar`, never `foo bar`.
    filter: str
    # 'caught' (the default, and what almost every mutation wants) or 'survives' for a mutation
    # that is DELIBERATELY equivalent -- see the fourth way a run lies, below. Existing callers
    # that omit it keep their previous behaviour exactly.
    expected: str = 'caught'


def _is_view(path: str) -> bool:
    return path.endswith('.blade.php')


# THE RUNNER, OVERRIDABLE BECAUSE ONE WORKTREE CANNOT USE IT.
#
# `php artisan test` is the right command and stays the default, so every existing roster runs
# byte-identically. But a worktree whose per-package `vendor/` farm is symlinked fatals before
# PHPUnit starts -- `Cannot declare class ComposerAutoloaderInit..., because the name is already in
# use` -- and there `vendor/bin/phpunit` is the only runner that works. A roster written in such a
# worktree would otherwise have to copy this whole loop, which is the duplicated-instrument hazard
# `CLAUDE.md` records: the second copy is the one that is wrong and passing. Set
# `mutate.TEST_COMMAND = ['vendor/bin/phpunit']` (or pass `command=`) instead of forking the loop.
TEST_COMMAND: list[str] = ['php', 'artisan', 'test']


def run(mutations: list[Mutation], timeout: int = 900, command: list[str] | None = None) -> int:
    """Apply each mutation, run its test, restore, and report. Returns a process exit code."""
    survivors: list[str] = []
    wrongly_caught: list[str] = []

    for m in mutations:
        if m.expected not in ('caught', 'survives'):
            raise ValueError(f'{m.name}: expected must be "caught" or "survives", got {m.expected!r}')

        src = open(m.path).read()
        occurrences = src.count(m.old)

        if occurrences != 1:
            print(f'  !! {m.name}: anchor appears {occurrences} times -- NOT APPLIED, proves nothing')
            survivors.append(f'{m.name} (anchor x{occurrences})')
            continue

        # Preserve the mtime so the revert cannot leave a compiled view newer than its source.
        original_times = (os.stat(m.path).st_atime, os.stat(m.path).st_mtime)
        backup = m.path + '.mutation-backup'
        shutil.copy2(m.path, backup)

        try:
            with open(m.path, 'w') as handle:
                handle.write(src.replace(m.old, m.new, 1))

            # `errors='replace'`, AND IT IS A FIXED CRASH RATHER THAN CAUTION. A failing
            # assertion prints the values it compared, so a test over BINARY content -- a stored
            # upload, a ciphertext, an image -- puts non-UTF-8 bytes on stdout, and `text=True`
            # alone raised `UnicodeDecodeError` out of `communicate()`. The mutant was already
            # reverted by the `finally` below, so nothing was corrupted; what was lost was the
            # whole run, with a Python traceback where CAUGHT or SURVIVED belonged. Measured
            # 2026-12-06 by `mutate-j32-document-encryption.py`, whose subject is encrypted files.
            result = subprocess.run(
                [*(command or TEST_COMMAND), m.test_file, '--filter', m.filter],
                capture_output=True, text=True, errors='replace', timeout=timeout,
            )
        finally:
            shutil.move(backup, m.path)
            os.utime(m.path, original_times)

            if _is_view(m.path):
                subprocess.run(['php', 'artisan', 'view:clear'],
                               capture_output=True, text=True, timeout=120)

        # THE SUMMARY LINE IS NOT THE SAME IN BOTH RUNNERS, AND READING ONLY ARTISAN'S INVERTS
        # EVERY SURVIVOR INTO "the filter matched NO TEST". `php artisan test` always prints
        # `Tests: N, Assertions: N`, but `vendor/bin/phpunit` prints that only when something
        # FAILED -- a green run says `OK (1 test, 7 assertions)`. So with the overridable runner, a
        # mutation that SURVIVED was reported as a vacuous run, which is the one direction a
        # mutation harness must never get wrong: a real survivor filed as "proves nothing" reads
        # like a broken anchor and gets re-pointed instead of investigated. Measured 2026-12-06 on
        # two live survivors in `mutate-shopper-favourites-no-script.py`.
        summary = [line for line in result.stdout.splitlines()
                   if 'Tests:' in line or line.startswith('OK (') or line.startswith('OK, but')]

        if not summary or 'No tests' in result.stdout:
            print(f'  !! {m.name}: the filter matched NO TEST, so this run proves nothing')
            print('     last line: ' + (result.stdout.strip().splitlines() or ['(empty)'])[-1])
            survivors.append(f'{m.name} (filter matched nothing)')
            continue

        caught = result.returncode != 0

        if m.expected == 'survives':
            label = 'WRONGLY-CAUGHT' if caught else 'survives (declared)'
            if caught:
                wrongly_caught.append(m.name)
        else:
            label = 'CAUGHT  ' if caught else 'SURVIVED'
            if not caught:
                survivors.append(m.name)

        print(f'  {label} {m.name}  ->  {summary[0].strip()}')

    print()

    if not survivors and not wrongly_caught:
        declared = sum(1 for m in mutations if m.expected == 'survives')
        # Output stays byte-identical for the scripts that declare nothing -- 83 of the 84 callers
        # at the time this field was added -- so this change cannot alter what they print.
        print('ALL CAUGHT' if not declared
              else f'ALL AS DECLARED ({declared} declared survivor(s), every other mutation caught)')
    else:
        if survivors:
            print('SURVIVORS: ' + '; '.join(survivors))
        if wrongly_caught:
            print('DECLARED SURVIVORS THAT ARE NOW CAUGHT -- re-read the equivalence argument '
                  'beside each, do not just flip the flag: ' + '; '.join(wrongly_caught))

    return 1 if (survivors or wrongly_caught) else 0


def check(mutations: list[Mutation]) -> int:
    """Assert every anchor and every filter in a roster is still live. Returns an exit code.

    THE TWO QUESTIONS `run()` ANSWERS AT RUN TIME, ASKED WITHOUT RUNNING ANYTHING -- see the fifth
    way a run lies. A caller in the suite can afford this; it cannot afford `run()`.

    It prints the roster size it read, so a test can refuse a vacuous answer: a checker that found
    no mutations at all reports success, which is the same failure as a regex that matches nothing.
    """
    dead_anchors: list[str] = []
    dead_filters: list[str] = []

    for m in mutations:
        if m.expected not in ('caught', 'survives'):
            print(f'  !! {m.name}: expected must be "caught" or "survives", got {m.expected!r}')
            dead_anchors.append(m.name)
            continue

        try:
            src = open(m.path).read()
        except OSError as problem:
            print(f'  !! {m.name}: cannot read {m.path} -- {problem}')
            dead_anchors.append(f'{m.name} (unreadable {m.path})')
            continue

        occurrences = src.count(m.old)

        if occurrences != 1:
            print(f'  !! {m.name}: anchor appears {occurrences} times in {m.path}'
                  ' -- this mutation proves NOTHING')
            dead_anchors.append(f'{m.name} (anchor x{occurrences})')

        try:
            test_src = open(m.test_file).read()
        except OSError as problem:
            print(f'  !! {m.name}: cannot read {m.test_file} -- {problem}')
            dead_filters.append(f'{m.name} (unreadable {m.test_file})')
            continue

        # The METHOD, not the Pest display name -- the same rule the `filter` field documents.
        if f'function {m.filter}(' not in test_src:
            print(f'  !! {m.name}: {m.test_file} declares no `{m.filter}`'
                  ' -- the filter would match no test')
            dead_filters.append(f'{m.name} (no {m.filter})')

    print(f'roster={len(mutations)} dead_anchors={len(dead_anchors)} '
          f'dead_filters={len(dead_filters)}')

    if dead_anchors:
        print('DEAD ANCHORS: ' + '; '.join(dead_anchors))
    if dead_filters:
        print('DEAD FILTERS: ' + '; '.join(dead_filters))

    if not dead_anchors and not dead_filters:
        print('EVERY ANCHOR AND FILTER IS LIVE')

    return 1 if (dead_anchors or dead_filters) else 0


def main(mutations: list[Mutation], argv: list[str] | None = None) -> int:
    """`--check` for the static half, no argument for the full run."""
    args = sys.argv[1:] if argv is None else argv

    if args == ['--check']:
        return check(mutations)

    if args:
        print(f'usage: {sys.argv[0]} [--check]')
        return 2

    return run(mutations)


if __name__ == '__main__':
    print(__doc__)
    sys.exit(0)
