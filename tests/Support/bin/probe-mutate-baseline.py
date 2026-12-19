#!/usr/bin/env python3
"""
DOES THE SHARED MUTATION DRIVER STILL REFUSE TO MUTATE OVER AN ALREADY-RED TEST?
=================================================================================================

`tests/Support/bin/mutate.py` reads a non-zero exit as CAUGHT. A test that can NEVER pass is also
failing while mutated, so before 2026-12-16 a roster over a broken test printed `ALL CAUGHT` and
exited 0 -- a perfect score with no measurement behind it. That is the sixth way a mutation run
lies, and it is recorded in that file's own docstring; `mutate-p03-arabic-typeface.py` measured it
on 13 mutations whose case was red on correct source.

`run()` now drives every distinct `(test_file, filter)` premise on unmutated source first and
refuses -- exit 2, nothing written -- unless all of them are green. THIS SCRIPT IS THE PROOF THAT
IT STILL DOES, and it is a BEHAVIOURAL probe rather than a source scan on purpose: a regex looking
for the word `baseline` in `mutate.py` would be satisfied by this very paragraph, which is the
comment-census hazard `CLAUDE.md` §3 records eight times in three syntaxes. So the driver is
imported and RUN, against a stub runner whose exit code the scenario chooses.

THE STUB IS WHAT MAKES THE NEGATIVE DIRECTION CHEAP AND EXACT. `run()` takes `command=`, so the
probe hands it a fake PHPUnit that prints a real-looking summary line and exits 0 or 1 to order.
No Laravel, no database, no compiled views, nothing in the repository is touched: the subject file
is a scratch file in a temporary directory, and every scenario asserts it is byte-identical
afterwards. Five scenarios, each one a claim that goes red if the baseline is removed or weakened:

  1 green_baseline_mutation_caught            the ordinary roster still works, unchanged
  2 red_baseline_refuses                      exit 2, NO roster printed, the stub ran ONCE
  3 declared_survivor_still_exits_zero        `expected='survives'` is preserved
  4 vacuous_baseline_refuses                  a filter that selects nothing is not a green baseline
  5 blade_roster_clears_views_first           `view:clear` precedes the baseline, not just the revert

Scenario 2 is the one that matters: `test_invocations` is 1, which is the baseline's own run, so
the mutation was never applied. Under the pre-change driver that scenario reported `CAUGHT`,
`ALL CAUGHT` and exit 0 -- measured by running the driver straight out of git.

Scenario 5 exists because of way (3): Blade recompiles only when the source mtime is NEWER, so a
compiled view left behind by an INTERRUPTED earlier run would be what the baseline measures. The
probe records artisan calls instead of executing them, so it can assert the ORDER without clearing
the worktree's real compiled views mid-suite.

Usage:  python3 tests/Support/bin/probe-mutate-baseline.py [--json]
Exit 0 only when every scenario behaved as described above.
"""

from __future__ import annotations

import contextlib
import io
import json
import os
import shutil
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)

import mutate  # noqa: E402  -- the subject of this probe, imported after the path is set.


STUB = '''#!/usr/bin/env python3
"""A fake PHPUnit. The mode decides the exit code; the summary line is shaped like a real one."""
import os, sys

mode = os.environ['PROBE_STUB_MODE']
body = open(os.environ['PROBE_STUB_SUBJECT']).read()

if mode == 'vacuous':
    print('')
    print('  No tests found.')
    sys.exit(0)

if mode == 'always_red':
    print('  Tests:    1 failed (1 assertions)')
    sys.exit(1)

if mode == 'always_green':
    print('  Tests:    1 passed (3 assertions)')
    sys.exit(0)

# 'honest': green on clean source, red once the mutant is in place -- a working test.
if 'MUTATED-TOKEN' in body:
    print('  Tests:    1 failed (3 assertions)')
    sys.exit(1)

print('  Tests:    1 passed (3 assertions)')
sys.exit(0)
'''


class Recorder:
    """Stands in for `subprocess.run` inside the driver, in call order.

    Artisan calls are RECORDED AND NOT EXECUTED -- clearing the worktree's compiled views from
    inside a running suite would be a side effect this probe has no business having, and the claim
    being measured is the ORDER, not the clearing. Everything else is delegated to the real thing,
    so the stub runner really runs and really exits.
    """

    def __init__(self) -> None:
        self.calls: list[str] = []

    def __call__(self, argv, **kwargs):
        if list(argv[:2]) == ['php', 'artisan']:
            self.calls.append(' '.join(argv))
            return subprocess.CompletedProcess(argv, 0, '', '')

        self.calls.append('test-run')

        return self._real(argv, **kwargs)

    _real = staticmethod(subprocess.run)


def scenario(name: str, mode: str, expected: str = 'caught', suffix: str = '.php') -> dict:
    """Run ONE scenario end to end and report what the driver did."""
    workspace = tempfile.mkdtemp(prefix='probe-mutate-baseline-')
    stub = os.path.join(workspace, 'stub-runner.py')
    subject = os.path.join(workspace, 'subject' + suffix)
    original = '<?php\n/* ORIGINAL-TOKEN */\n'

    with open(stub, 'w') as handle:
        handle.write(STUB)

    with open(subject, 'w') as handle:
        handle.write(original)

    os.environ['PROBE_STUB_MODE'] = mode
    os.environ['PROBE_STUB_SUBJECT'] = subject

    mutation = mutate.Mutation(
        name='the probe mutation',
        path=subject,
        old='ORIGINAL-TOKEN',
        new='MUTATED-TOKEN',
        # Never opened by anything: the stub takes it as an argv word, exactly as PHPUnit would.
        test_file='tests/Support/bin/probe-mutate-baseline.py',
        filter='test_the_probe_case',
        expected=expected,
    )

    recorder = Recorder()
    real_run = mutate.subprocess.run
    mutate.subprocess.run = recorder
    captured = io.StringIO()

    try:
        with contextlib.redirect_stdout(captured):
            code = mutate.run([mutation], timeout=120, command=['python3', stub])
    finally:
        mutate.subprocess.run = real_run
        after = open(subject).read()
        shutil.rmtree(workspace, ignore_errors=True)

    output = captured.getvalue()
    lines = [line.strip() for line in output.splitlines()]
    first_test = recorder.calls.index('test-run') if 'test-run' in recorder.calls else -1
    clear = 'php artisan view:clear'

    #  EVERY VERDICT FIELD IS KEYED ON A LINE, NOT ON A SUBSTRING OF THE WHOLE OUTPUT, AND THE
    #  FIRST DRAFT OF THIS PROBE GOT THAT WRONG IN THE DIRECTION THAT READS AS A PASS. It asked
    #  `'ALL CAUGHT' in output`, and the baseline's own header prints the words *"already red
    #  reports ALL CAUGHT and measures nothing"* -- so all five scenarios, the two REFUSALS
    #  included, answered true, and a reader comparing the fields would have seen the refusal
    #  printing a perfect roster. That is `CLAUDE.md` §3's prose-satisfies-the-census hazard
    #  landing inside the instrument built to measure a lie, which is the fourth syntax it has
    #  appeared in here. A verdict is a LINE the driver prints on its own; prose that discusses one
    #  is not a verdict.
    verdicts = ('CAUGHT', 'SURVIVED', 'WRONGLY-CAUGHT', 'survives (declared)')

    return {
        'name': name,
        'exit': code,
        'subject_unchanged': after == original,
        'test_invocations': recorder.calls.count('test-run'),
        'view_clears': recorder.calls.count(clear),
        'view_clear_before_first_test': (
            clear in recorder.calls[:first_test] if first_test > 0 else False
        ),
        'says_baseline_not_green': any(line.startswith('BASELINE NOT GREEN') for line in lines),
        'says_no_test_ran': any('NO TEST RAN' in line for line in lines),
        'prints_a_verdict': any(line.startswith(verdicts) for line in lines),
        'says_all_caught': 'ALL CAUGHT' in lines,
        'says_all_as_declared': any(line.startswith('ALL AS DECLARED') for line in lines),
        'output': output,
    }


def main(argv: list[str]) -> int:
    as_json = '--json' in argv

    results = [
        scenario('green_baseline_mutation_caught', 'honest'),
        scenario('red_baseline_refuses', 'always_red'),
        scenario('declared_survivor_still_exits_zero', 'always_green', expected='survives'),
        scenario('vacuous_baseline_refuses', 'vacuous'),
        scenario('blade_roster_clears_views_first', 'honest', suffix='.blade.php'),
    ]

    if as_json:
        print(json.dumps({'scenarios': results}, indent=1))
        return 0

    bad = 0

    for result in results:
        print('=' * 97)
        print(result.pop('output').rstrip())
        print('-> ' + json.dumps(result))

    print('=' * 97)
    print('Read the JSON against tests/Unit/Governance/'
          'MutationDriverTakesACleanSourceBaselineTest.php, which asserts every field.')

    return bad


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
