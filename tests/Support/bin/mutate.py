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

 6. THE TEST WAS ALREADY RED, SO EVERY MUTATION "CAUGHT" AND THE ROSTER MEASURED NOTHING. This is
    the one that was missing from this file until 2026-12-16, and it is the worst of the six,
    because its signature is a PERFECT SCORE. `run()` reads a non-zero exit as CAUGHT. A test that
    can never pass is also failing while mutated, so a broken regex, a premise that fires, a
    fixture that does not build or a renamed helper produces `ALL CAUGHT` over a roster that never
    distinguished the mutation from the breakage -- and `ALL CAUGHT` is exactly what a reader,
    a commit message and an evidence document all quote as proof.

    MEASURED, NOT ARGUED. `mutate-p03-arabic-typeface.py` reported all 13 mutations CAUGHT while
    its case was RED ON CORRECT SOURCE: a `{...}`-delimited pattern held a bare `}` in a character
    class, PHP's bracket delimiters count brace nesting and know nothing of character classes, so
    `preg_match()` raised *Unknown modifier* and returned **false**, which
    `assertMatchesRegularExpression` read as "no match". The red was found afterwards by the
    required `tests/Unit/Ui` slice, not by the battery. SEVEN of the 287 harnesses had already
    grown a private baseline for exactly this reason and were measured one by one before this was
    written -- `mutate-gap374-merchant-name-fold.py`, `mutate-gap440-plan-replay.py`,
    `mutate-p03-a03-fixture-slug-keying.py`, `mutate-p03-acc05-dispositions-ratchet.py`,
    `mutate-p03-arabic-typeface.py`, `mutate-p05-19-report-predicates.py` and
    `mutate-w8-railguard-plan-rails.py`. Six of them had to fork the whole apply/restore loop to get
    it, which is the duplicated-instrument hazard `CLAUDE.md` §3 records; only the arabic-typeface
    one wraps this runner, and it wrote the gap down rather than patching it: *"EVERY battery in
    this repository inherits that gap"*, *"Fixing the shared runner would redden any battery whose
    subject is currently red for an unrelated reason, which is a cross-lane change this lane cannot
    verify"*. THAT CROSS-LANE RUN WAS THEN TAKEN, and its result is recorded below -- said that
    way, rather than as a paragraph number, for the same reason this project cites a method and not
    a line.

    `run()` now drives every distinct `(test_file, filter)` premise on UNMUTATED source before it
    writes a single byte, and REFUSES to mutate unless all of them are green -- exit 2, nothing
    applied, no roster printed. It is an error and not a warning: a roster printed under a red
    baseline is not a weak measurement, it is a number with no measurement behind it, and the
    number is the thing that gets quoted. A premise whose run reports no tests is refused too: an
    empty `--filter` selection exits 0 (way 2 above), so "green" has to mean *a test ran and
    passed*, not *the process exited 0*.

    THE CROSS-LANE RUN, AND IT IS A NEGATIVE RESULT WORTH STATING AS ONE. Every premise of every
    roster that calls this runner was driven on clean source, 2026-12-16, one worktree, nothing
    merging into it: 265 rosters, 3,282 mutations, 2,407 distinct `(test_file, filter)` premises
    over 449 test files, 3,152s. **2,404 green, and ZERO red on correct source.** So no roster was
    scoring caught-on-already-red, no recorded score is void on that ground, and the
    arabic-typeface battery remains the only measured instance. The gap was real and nothing was
    hiding behind it -- which is worth saying plainly rather than burying, because a reader who
    finds only the fix will assume the fix was prompted by a second casualty.

    THE THREE THAT WERE NOT GREEN ARE THE OTHER HALF OF THE GATE -- `NO TEST RAN`, exit 0 over an
    empty selection -- and all three are a filter naming a case that has since been renamed or
    REPLACED: `mutate-sec26-no-principal-bag.py` (3 mutations on one premise; the case was not
    renamed but replaced, `GAP-480` having closed the defect, so the "500 for everybody" claim no
    longer exists), `mutate-cod-settlement-and-waypoint.py` (1) and
    `mutate-p04-gateway-pending-default.py` (1, whose case went from `four` to `five` producers --
    the mutation is named *"a fifth verification producer enrolled"*, so it was killed by the very
    change it was written to anticipate, which is way 5 again). Those three rosters now REFUSE
    until their filters are re-pointed. That is the intended behaviour and not a regression:
    before, each ran its live mutations and filed its stale ones among the SURVIVORS, where
    `CLAUDE.md` §3 records they get "re-pointed instead of investigated". Re-pointing is the owning
    lane's call and not the driver's -- aiming sec26's three at the replacement case would measure
    a claim they were not written for.

    AND THE STATIC HALF FINDS MORE, WHICH IS THE ARGUMENT FOR RUNNING `check()` RATHER THAN
    TRUSTING THIS PARAGRAPH: over the same 265 rosters it reports **96 dead ANCHORS across 50
    rosters**, plus the 5 dead filters above. Dead anchors are way (1), not way (6), and `run()`
    already prints `NOT APPLIED, proves nothing` for each -- but only to whoever runs it, which is
    way (5). None of that is caused or cured by the baseline; it is recorded here because the
    sweep that proved the baseline safe also measured it.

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


def _measured(stdout: str) -> tuple[bool, str]:
    """Did a test actually RUN, and what did the runner say about it?

    ONE COPY OF THIS RULE, DELIBERATELY. The baseline and the mutated run ask the same question --
    way (2) above, "the filter matched no test" -- and a second copy of a judgement is the hazard
    `CLAUDE.md` §3 records for figures and for brace walks: the second copy is the one that is
    wrong and passing. It lives here so a change to what counts as a run changes both.

    THE SUMMARY LINE IS NOT THE SAME IN BOTH RUNNERS, AND READING ONLY ARTISAN'S INVERTS EVERY
    SURVIVOR INTO "the filter matched NO TEST". `php artisan test` always prints
    `Tests: N, Assertions: N`, but `vendor/bin/phpunit` prints that only when something FAILED -- a
    green run says `OK (1 test, 7 assertions)`. So with the overridable runner, a mutation that
    SURVIVED was reported as a vacuous run, which is the one direction a mutation harness must
    never get wrong: a real survivor filed as "proves nothing" reads like a broken anchor and gets
    re-pointed instead of investigated. Measured 2026-12-06 on two live survivors in
    `mutate-shopper-favourites-no-script.py`.

    Returns (ran, headline). When a test ran the headline is the runner's own summary line; when
    none did it is the last line of output, which is what a reader needs to see.
    """
    summary = [line for line in stdout.splitlines()
               if 'Tests:' in line or line.startswith('OK (') or line.startswith('OK, but')]

    if not summary or 'No tests' in stdout:
        return False, (stdout.strip().splitlines() or ['(empty)'])[-1]

    return True, summary[0].strip()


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


def _premises(mutations: list[Mutation]) -> list[tuple[str, str]]:
    """The distinct `(test_file, filter)` pairs a roster drives, in the order the roster names them.

    Deduplicated because a roster of twenty mutations over three cases should pay for three
    baseline runs, not twenty -- and keyed on the PAIR rather than the file, because the premise a
    mutation rests on is the exact invocation it will make. A file can hold a green case and a red
    one; `--filter` is what decides which of them this mutation is measuring.
    """
    seen: set[tuple[str, str]] = set()
    ordered: list[tuple[str, str]] = []

    for m in mutations:
        key = (m.test_file, m.filter)

        if key not in seen:
            seen.add(key)
            ordered.append(key)

    return ordered


def baseline(mutations: list[Mutation], timeout: int = 900,
             command: list[str] | None = None) -> list[str]:
    """Drive every premise on UNMUTATED source. Returns the premises that are NOT green.

    THE SIXTH WAY A MUTATION RUN LIES, ASKED BEFORE THE FIRST BYTE IS WRITTEN -- see the docstring
    at the top of this file. An empty list means every premise ran at least one test and passed, so
    a red run below is attributable to the mutation and to nothing else.

    "GREEN" IS THREE CONDITIONS, NOT ONE, and the second is the one that catches a dead roster:

      * the runner exited 0;
      * a summary line was printed, so a test really ran -- PHPUnit exits 0 over an EMPTY
        `--filter` selection, which is way (2) above wearing a green badge. Asking this of the
        baseline rather than only of the mutated run moves the dead-filter answer BEFORE the
        mutation, where it costs nothing and cannot be confused with a survivor;
      * the output does not say `No tests`.

    BLADE: `view:clear` RUNS FIRST WHEN THE ROSTER TOUCHES A VIEW, AND IT IS NOT BELT-AND-BRACES.
    Way (3) above is that a compiled view outlives its source, and an INTERRUPTED earlier run (a
    `KeyboardInterrupt` outside the `finally`, a killed process, a hand mutation) can leave
    `storage/framework/views/` holding the mutant. The baseline would then read green or red off
    code that is not on disk, and a baseline that measures the wrong source is worse than none
    because it is believed. Clearing before the baseline cannot defeat the restore-side `view:clear`
    in `run()`'s `finally`: this one runs once, before anything is written, and the baseline itself
    never touches a source file or its mtime.
    """
    premises = _premises(mutations)

    if any(_is_view(m.path) for m in mutations):
        subprocess.run(['php', 'artisan', 'view:clear'],
                       capture_output=True, text=True, timeout=120)

    print(f'BASELINE: {len(premises)} premise(s) on UNMUTATED source. A mutation run over a test '
          'that is')
    print('          already red reports ALL CAUGHT and measures nothing, so this runs first.')

    not_green: list[str] = []

    for test_file, filter_ in premises:
        result = subprocess.run(
            [*(command or TEST_COMMAND), test_file, '--filter', filter_],
            capture_output=True, text=True, errors='replace', timeout=timeout,
        )

        ran, headline = _measured(result.stdout)

        if not ran:
            print(f'  !! {test_file} --filter {filter_}: NO TEST RAN. An empty selection exits 0, '
                  'so this is not a green baseline -- it is no baseline.')
            print(f'     last line: {headline}')
            not_green.append(f'{test_file}::{filter_} (no test ran)')
            continue

        if result.returncode != 0:
            print(f'  !! {test_file} --filter {filter_}: RED on correct source  ->  {headline}')
            print('\n'.join(result.stdout.strip().splitlines()[-25:]))
            not_green.append(f'{test_file}::{filter_} (red on correct source)')
            continue

        print(f'  green    {test_file} --filter {filter_}  ->  {headline}')

    print()

    return not_green


def run(mutations: list[Mutation], timeout: int = 900, command: list[str] | None = None) -> int:
    """Apply each mutation, run its test, restore, and report. Returns a process exit code.

    0 = every mutation behaved as declared. 1 = a survivor, or a declared survivor now caught.
    2 = THE BASELINE WAS NOT GREEN, so nothing was applied and there is no roster to read. Two is
    deliberately not one: a survivor is a measurement with a bad result, a red baseline is the
    absence of a measurement, and a caller that collapses them loses the distinction that matters.
    """
    survivors: list[str] = []
    wrongly_caught: list[str] = []

    # Hoisted above the baseline: a roster with a malformed `expected` is a programming error in
    # the roster, and discovering it after a multi-minute baseline wastes the run.
    for m in mutations:
        if m.expected not in ('caught', 'survives'):
            raise ValueError(f'{m.name}: expected must be "caught" or "survives", got {m.expected!r}')

    red = baseline(mutations, timeout=timeout, command=command)

    if red:
        print('BASELINE NOT GREEN -- NOTHING WAS MUTATED AND THERE IS NO ROSTER TO READ.')
        print('  ' + '\n  '.join(red))
        print()
        print('Every mutation below would have read as CAUGHT, because `run()` reads a non-zero')
        print('exit as CAUGHT and a test that cannot pass is also failing while mutated. Fix the')
        print('test -- or the premise, or the fixture -- and run this again. Do NOT weaken, skip')
        print('or delete a mutation to get a score: a score taken here would be a number with no')
        print('measurement behind it.')
        return 2

    for m in mutations:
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

        # Both runners' summary lines, and the empty-selection trap, live in `_measured()` -- one
        # copy, shared with the baseline above, which asks the identical question.
        ran, headline = _measured(result.stdout)

        if not ran:
            print(f'  !! {m.name}: the filter matched NO TEST, so this run proves nothing')
            print(f'     last line: {headline}')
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

        print(f'  {label} {m.name}  ->  {headline}')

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
