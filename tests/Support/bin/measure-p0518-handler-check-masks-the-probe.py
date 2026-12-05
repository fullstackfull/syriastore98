#!/usr/bin/env python3
"""
`P05-18` GAP (b)(2) -- WHAT THE "DEFENCE IN DEPTH" OPTION WOULD COST, MEASURED.

`GAP-166` recorded (b)(2) as a *"genuine engineering option (defence in depth) ... deliberately not
taken"*. An independent authorization review then established that it is not an open option at all:
`PlatformOperatorOnlyPrincipalTest` keeps `/platform/analytics` SINGLE-DEFENCE ON PURPOSE, because
it is the live probe for the middleware's `instanceof` clause -- and the obvious alternative,
`/platform/revenue`, had already masked that regression by carrying its own handler guard. *"A
representative that is defended twice cannot detect a regression in either defence."*

THIS SCRIPT TURNS THAT SENTENCE INTO A MEASUREMENT, because it is exactly the kind of claim this
project has repeatedly been wrong about by reading. Three runs, two edits:

  E1  a handler-level operator refusal added to `PlatformAnalyticsController::index()`
      -- the "defence in depth" option, in the shape it would really be written
  E2  the `instanceof \\App\\Models\\User` clause removed from `PlatformOperatorOnly::handle()`
      -- the regression the probe exists to detect, and the one `GAP-307` measured

  R1  E2 alone      -> the probe's `platform/* screens` entry is NOT 403. The probe is live today.
  R2  E1 + E2       -> that entry IS 403 again, while the probe still fails on OTHER groups.
  R3  E1 alone      -> `PlatformAnalyticsHandlerDepthTest`'s screen leg must FAIL, so the change
                       cannot land unnoticed.

THE FIRST FORM OF THIS SCRIPT ASKED THE WRONG QUESTION AND THE MEASUREMENT REFUTED IT, which is
the reason it is written this way and the reason the run is worth keeping. It predicted that E1+E2
would make the probe PASS -- i.e. that a handler check here blinds the whole test. It does NOT:
measured, the probe still FAILED, because it drives FIVE group representatives and asserts all five
statuses in ONE array compare, and `plan.disable`, `order.approve`/`order.reject` and the Lynomia
group are single-defence against this same mutation. So the review's reasoning is right about WHY
`/platform/analytics` was chosen -- `/platform/revenue` was measured masking the regression -- and
the CONSEQUENCE is narrower and more specific than "the probe goes blind":

  a handler check here silently removes the `platform/* screens` GROUP from the probe's detection
  while the test's red comes from the other groups, so nothing announces that one fifth of the
  partition has stopped detecting anything.

That is still a reason not to add the check, and it is a different reason from the one recorded.
R1 and R3 are the controls: without R1 the 403 in R2 could mean the entry was always 403, and
without R3 nothing in the suite would notice the change being introduced.

AND R1'S CELL IS **500**, NOT 200, WHICH IS WORTH READING. The probe's own failure message
anticipates it -- *"500 means it got PAST the guard and broke the handler, which is not a refusal"*
-- and the reason is this very row: with no check in the handler the request proceeds and the shared
admin chrome breaks on a `Customer` principal. It follows from two facts BOTH measured in
`PlatformAnalyticsHandlerDepthTest` -- the export handler is principal-blind, and the same
middleware is its only control -- that the EXPORT route would answer the same regression with a
clean 200 carrying every tenant's money, since a CSV has no chrome to break. The probe has no
representative for it. That is a derivation from measurements and is labelled as one; it is not a
defect today, because the clause is present.

PRECONDITIONS, stated because a run that cannot meet them must not be read as a pass: the two
edited files unmodified at start, and the ordinary sqlite test environment -- it drives
`php artisan test` and nothing else. Every edit is an exactly-once string replacement, checksummed
before and after, restored from the bytes read at start in a `finally`; a search string that does
not occur exactly once ABORTS rather than silently doing nothing, which is how two harnesses in
this repository once reported "survived" for mutations that never reached the file.
"""

import hashlib
import os
import re
import subprocess
import sys

# tests/Support/bin/<this file> -> four levels up is the repository root. THREE was the first
# spelling and it resolved paths under `tests/`, which is why `read()` raises before any edit
# rather than reporting a result: a harness that cannot find the file it mutates must abort.
ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))

CONTROLLER = os.path.join(ROOT, 'app/Http/Controllers/PlatformAnalyticsController.php')
MIDDLEWARE = os.path.join(ROOT, 'app/Http/Middleware/PlatformOperatorOnly.php')

PROBE_FILE = 'tests/Feature/Security/PlatformOperatorOnlyPrincipalTest.php'
PROBE_LEG = 'test_a_customer_carrying_the_operators_type_is_refused_on_every_group'
DEPTH_FILE = 'tests/Feature/Platform/PlatformAnalyticsHandlerDepthTest.php'
# E1 mutates `index()`, so R3 drives the SCREEN leg. The first form drove the EXPORT leg and
# it PASSED -- correctly, because a check on `index()` cannot affect `export()`. A harness
# that drives the wrong leg reports the absence of a signal as the absence of a defect.
DEPTH_LEG = 'test_the_screen_handler_reads_every_tenant_for_a_merchant_called_directly'

E1_OLD = "    public function index(Request $request)\n    {\n"
E1_NEW = (
    "    public function index(Request $request)\n    {\n"
    "        if (! (auth()->user() instanceof \\App\\Models\\User)\n"
    "            || ! \\App\\Policies\\UserPolicy::isOperator(auth()->user())) {\n"
    "            abort(403, __('Permission denied.'));\n"
    "        }\n\n"
)

E2_OLD = "        if ($user instanceof \\App\\Models\\User && \\App\\Policies\\UserPolicy::isOperator($user)) {"
E2_NEW = "        if (\\App\\Policies\\UserPolicy::isOperator($user)) {"


def read(path):
    with open(path) as fh:
        return fh.read()


def digest(text):
    return hashlib.sha256(text.encode()).hexdigest()


def apply(path, old, new, label):
    source = read(path)
    occurrences = source.count(old)
    if occurrences != 1:
        raise SystemExit(f'ABORT: {label} search string occurs {occurrences}x in {path}, expected 1')
    before = digest(source)
    mutated = source.replace(old, new)
    with open(path, 'w') as fh:
        fh.write(mutated)
    after = digest(read(path))
    if before == after:
        raise SystemExit(f'ABORT: {label} left {path} unchanged ({before[:12]})')
    print(f'    applied {label}  {os.path.basename(path)}  {before[:12]} -> {after[:12]}')


def restore(originals):
    for path, text in originals.items():
        with open(path, 'w') as fh:
            fh.write(text)
        if digest(read(path)) != digest(text):
            raise SystemExit(f'ABORT: could not restore {path}')


GROUP = 'platform/* screens'


def run_leg(test_file, leg):
    """Returns (outcome, the status the probe observed for the platform group, summary)."""
    completed = subprocess.run(
        ['php', 'artisan', 'test', test_file, '--filter', leg],
        cwd=ROOT, capture_output=True, text=True, timeout=900,
    )
    out = completed.stdout + completed.stderr
    summary = next((l.strip() for l in out.splitlines() if l.strip().startswith('Tests:')), '')
    if not re.search(r'\d+ (?:passed|failed)', summary):
        raise SystemExit(f'ABORT: no test ran for {leg} -- summary was {summary!r}')

    # The probe asserts all five group statuses in ONE array compare, so its failure diff carries
    # every group's observed status. Read the platform group's own entry rather than the pass/fail
    # of the whole test: that is the cell this measurement is about.
    observed = None
    for line in out.splitlines():
        if GROUP in line:
            found = re.search(r"=>\s*(\d{3})", line)
            if found:
                observed = found.group(1)
    return ('passed' if completed.returncode == 0 else 'failed'), observed, summary


def main():
    originals = {CONTROLLER: read(CONTROLLER), MIDDLEWARE: read(MIDDLEWARE)}
    rows = []

    try:
        print('R1  E2 alone -- the probe must observe a NON-403 for ' + GROUP)
        apply(MIDDLEWARE, E2_OLD, E2_NEW, 'E2')
        outcome, cell, summary = run_leg(PROBE_FILE, PROBE_LEG)
        rows.append(('R1', 'E2 alone', 'failed', 'not 403', outcome, cell, summary))

        print('R2  E1 + E2 -- that same cell must be 403 again, with the probe still red')
        apply(CONTROLLER, E1_OLD, E1_NEW, 'E1')
        outcome, cell, summary = run_leg(PROBE_FILE, PROBE_LEG)
        rows.append(('R2', 'E1 + E2', 'failed', '403', outcome, cell, summary))

        print('R3  E1 alone -- the depth screen leg must FAIL, so the change is noticed')
        restore({MIDDLEWARE: originals[MIDDLEWARE]})
        outcome, cell, summary = run_leg(DEPTH_FILE, DEPTH_LEG)
        rows.append(('R3', 'E1 alone', 'failed', None, outcome, None, summary))
    finally:
        restore(originals)
        print('\n  both files restored to their starting bytes')

    print()
    disagreements = []
    for run, edits, want_outcome, want_cell, outcome, cell, summary in rows:
        parts = [f'outcome {outcome}']
        if outcome != want_outcome:
            disagreements.append(f'{run} ({edits}): expected the test to be {want_outcome}, it was {outcome}')
        if want_cell is not None:
            parts.append(f'{GROUP} observed {cell}')
            matched = (cell != '403') if want_cell == 'not 403' else (cell == '403')
            if not matched:
                disagreements.append(f'{run} ({edits}): expected {GROUP} {want_cell}, measured {cell}')
        print(f'  {run}  {edits:<10}  ' + '; '.join(parts) + f'   {summary}')

    print()
    if disagreements:
        print('THE MEASUREMENT DISAGREES WITH THE RECORDED REASONING:')
        for line in disagreements:
            print('  - ' + line)
        return 1

    print('MEASURED: a handler-level check on PlatformAnalyticsController::index() returns the')
    print('probe\'s `' + GROUP + '` cell to 403 while the middleware has stopped class-checking')
    print('anybody (R2), and that cell really does detect the regression without it (R1). The probe')
    print('still fails -- on OTHER groups -- so nothing announces that this group stopped detecting.')
    print('P05-18 (b)(2) is a CLOSED design decision. The depth file is what notices it (R3).')
    return 0


if __name__ == '__main__':
    sys.exit(main())
