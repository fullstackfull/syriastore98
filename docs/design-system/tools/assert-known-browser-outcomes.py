#!/usr/bin/env python3
"""
THE DECLARED-FAILURE GATE FOR THE BROWSER SUITES, ASSERTED IN BOTH DIRECTIONS.

`P01-LEDGER-OWN-05` (c). The counterpart of `.github/scripts/assert-known-test-outcomes.php`, which
does this for the PHPUnit Feature suite, and deliberately the same discipline in the same words:

  * an UNDECLARED failure fails the run -- so wiring the harness really does enforce it from today;
  * a DECLARED failure that has started PASSING also fails the run -- so the list shrinks instead of
    rotting, and a repair cannot leave a stale excuse behind it.

WHY THIS EXISTS AT ALL, rather than the suite simply being made green. One check in the
design-system suite measures a property of the PRE-design-system screen that the harness can no
longer reproduce (both fixtures are served today's stylesheets, and today's `store-syria-ds.css` has
a global `:focus-visible` rule the original never had). The tempting move -- turning that assertion
into a printed note -- removes a safeguard in order to buy a green run, which is the one thing a
wired harness must not be able to do. Declaring it keeps the assertion live, keeps the measurement
visible, and puts the reason and the remedy in a file a person has to edit.

KEYED ON THE CHECK'S LABEL, never on a line number or an ordinal. `CLAUDE.md` is emphatic and
measured about this: an absolute citation goes stale on any insertion above it, 147 hard-stale
citations across 104 test files are the recorded cost, and the decisive case is a `\\Log::warning`
that moved within one file and was reported as UNDOCUMENTED because the KEY had rotted, not the
entry.

usage: assert-known-browser-outcomes.py <manifest.json> <suite-key> <suite-output.txt>
exit:  0 the outcome set matches the declaration, 1 it does not, 2 the inputs are unusable
"""
import json
import pathlib
import re
import sys

FAIL = re.compile(r'^\s*FAIL\s{1,4}(?P<label>.*?)(?:\s+—\s.*)?$')
PASS = re.compile(r'^\s*PASS\s{1,4}(?P<label>.*?)(?:\s+—\s.*)?$')


def labels(path: pathlib.Path):
    """Every FAIL and PASS label in a suite's output.

    Both are needed, and that is the whole point of the gate: the failures say whether anything
    undeclared broke, and the passes say whether a declared failure has been repaired without its
    declaration being deleted.
    """
    failed, passed = [], []

    for line in path.read_text(encoding='utf-8', errors='replace').splitlines():
        m = FAIL.match(line)
        if m:
            failed.append(m.group('label').strip())
            continue
        m = PASS.match(line)
        if m:
            passed.append(m.group('label').strip())

    return failed, passed


def main(argv):
    if len(argv) != 4:
        print(__doc__.strip(), file=sys.stderr)
        return 2

    manifest_path, suite, output_path = pathlib.Path(argv[1]), argv[2], pathlib.Path(argv[3])

    if not manifest_path.is_file():
        print(f'::error::the declared-outcome manifest {manifest_path} is missing. Refusing to '
              f'treat an absent declaration as "nothing is declared": that is how a gate becomes a '
              f'no-op.', file=sys.stderr)
        return 2

    if not output_path.is_file():
        print(f'::error::{output_path} is missing, so there is no suite output to check.',
              file=sys.stderr)
        return 2

    manifest = json.loads(manifest_path.read_text(encoding='utf-8'))

    if suite not in manifest:
        print(f'::error::the manifest declares no section for suite "{suite}". Add one (an empty '
              f'object means "no failure is allowed"), rather than letting an unknown suite pass '
              f'unchecked.', file=sys.stderr)
        return 2

    declared = set(k for k in manifest[suite] if not k.startswith('_'))
    failed, passed = labels(output_path)
    failed_set, passed_set = set(failed), set(passed)

    if not failed and not passed:
        print(f'::error::no PASS or FAIL line was found in {output_path}. The suite printed nothing '
              f'this gate can read, so its verdict is unknown — which is not the same as green.',
              file=sys.stderr)
        return 2

    undeclared = sorted(failed_set - declared)
    repaired = sorted(declared & passed_set)
    absent = sorted(declared - failed_set - passed_set)

    status = 0

    if undeclared:
        status = 1
        print(f'::error::{suite}: {len(undeclared)} undeclared browser check failure(s). Fix the '
              f'check, or declare it in {manifest_path} with its measurement and what would close '
              f'it — a declaration is not a repair:', file=sys.stderr)
        for label in undeclared:
            print(f'::error::  FAIL  {label}', file=sys.stderr)

    if repaired:
        status = 1
        print(f'::error::{suite}: {len(repaired)} declared failure(s) are now PASSING. Delete the '
              f'entry from {manifest_path} — the manifest requires a resolved entry to be removed, '
              f'so the list shrinks rather than carrying a stale excuse:', file=sys.stderr)
        for label in repaired:
            print(f'::error::  PASS  {label}', file=sys.stderr)

    if absent:
        # NEITHER PASSED NOR FAILED: the check it names no longer runs. That is not a repair and it
        # is not a failure — it is a declaration pointing at nothing, which is the stale-key hazard
        # this gate is keyed by label to avoid, arriving from the other side.
        status = 1
        print(f'::error::{suite}: {len(absent)} declared failure(s) name a check that did not run '
              f'at all. Either the label changed (re-key the entry) or the check was removed '
              f'(delete it) — a declaration that matches nothing asserts nothing:', file=sys.stderr)
        for label in absent:
            print(f'::error::  MISSING  {label}', file=sys.stderr)

    if status == 0:
        print(f'  outcome set matches the declaration: {len(failed)} failed '
              f'({len(declared)} declared), {len(passed)} passed')

    return status


if __name__ == '__main__':
    sys.exit(main(sys.argv))
