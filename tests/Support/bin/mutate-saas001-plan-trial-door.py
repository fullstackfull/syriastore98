#!/usr/bin/env python3
"""Mutations for the SAAS-001 trials-limb slice (lane i-saas).

Each mutant is a list of (relative path, text -> text) edits applied together. mtime is restored and
`view:clear` runs on both sides of every mutant, because a compiled Blade is a third cache and a
restore that does not move the mtime renders the PREVIOUS version (CLAUDE.md section 1).

THE EDITS TOUCH `PlanController::planTrial()`, WHICH THE SLICE ITSELF LEAVES UNCHANGED. That is the
point: the slice adds no product code to this door, so the only thing a roster can prove about it is
that the new test would SEE a regression in the handler the door already has. Every mutant below is
a rule the handler enforces today; a surviving one would mean the test is decoration.

NOTHING HERE MUTATES `Crypt::decrypt()`. The uncaught decrypt over the path segment is real and
measured, and it is reserved whole by owner escalation `J60`, which names this method and says that
no lane may narrow the reservation on its own. A mutation roster that drove it would be asserting a
behaviour the owner has not decided.

AND THE RUNNER RESTORES FROM ONE SNAPSHOT PER PATH, verified on disk. Its first version saved "the
content I read" per EDIT, so a mutant with two edits to one file restored the half-mutated copy over
the clean one and left the tree broken -- the following mutants then measured an already-mutated
source. See `mutate-saas002-trial-end-date.py`, where that was found.
"""
import os, re, subprocess, sys

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))
TEST = 'tests/Feature/Saas/PlanTrialDoorTest.php'

CTRL = 'app/Http/Controllers/PlanController.php'
VIEW = 'resources/views/plans/index.blade.php'

ONCE_ONLY = """            if ((int) $objUser->trial_plan !== 0) {
                return redirect()->back()->with('error', __('You have already used your free trial.'));
            }
"""
OFFERS = """            if ((int) $plan->trial !== 1 || empty($plan->trial_days)) {
                return redirect()->back()->with('error', __('This plan does not offer a free trial.'));
            }
"""


def sub(old, new):
    def edit(s):
        return s.replace(old, new) if s.count(old) == 1 else s
    return edit


MUTANTS = [
    ('the permanent one-trial rule removed: the trial can be taken again and again',
     [(CTRL, sub(ONCE_ONLY, ''))]),

    ('the one-trial rule inverted: only a merchant who HAS trialled may trial',
     [(CTRL, sub('if ((int) $objUser->trial_plan !== 0) {',
                 'if ((int) $objUser->trial_plan === 0) {'))]),

    ('the whole "does this plan offer a trial" rule removed',
     [(CTRL, sub(OFFERS, ''))]),

    ('the trial FLAG is honoured and the trial LENGTH is not',
     [(CTRL, sub('if ((int) $plan->trial !== 1 || empty($plan->trial_days)) {',
                 'if ((int) $plan->trial !== 1) {'))]),

    ('the trial LENGTH is honoured and the operator\'s own flag is not',
     [(CTRL, sub('if ((int) $plan->trial !== 1 || empty($plan->trial_days)) {',
                 'if (empty($plan->trial_days)) {'))]),

    ('a free plan burns the one-trial marker',
     [(CTRL, sub('if($plan->price > 0)', 'if($plan->price >= 0)'))]),

    ('a plan id naming no row resolves to whatever plan happens to be first',
     [(CTRL, sub('$plan    = Plan::find($planID);', '$plan    = Plan::find($planID) ?? Plan::first();'))]),

    ('the once-only marker is never written, so the trial is repeatable',
     [(CTRL, sub('                $user->trial_plan = $planID;\n', ''))]),

    ('the trial grants no entitlement: the plan is never assigned',
     [(CTRL, sub('                $objUser->assignPlan($planID);\n', ''))]),

    ('the trial is granted with no end date, so nothing can enforce it',
     [(CTRL, sub('                $user->trial_expire_date = $newDate;\n', ''))]),

    ('the merchant\'s plan screen stops offering the trial at all',
     [(VIEW, lambda s: re.sub(r"route\('plan\.trial'", "route('plan.index'", s, count=1))]),
]


def view_clear():
    subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT,
                   stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def run():
    results = []
    for label, edits in MUTANTS:
        snapshot, applied = {}, True
        for rel, mutate in edits:
            path = os.path.join(ROOT, rel)
            if path not in snapshot:
                snapshot[path] = (open(path).read(), os.stat(path))
            current = open(path).read()
            mutated = mutate(current)
            if mutated == current:
                applied = False
                break
            open(path, 'w').write(mutated)
            st = snapshot[path][1]
            os.utime(path, (st.st_atime, st.st_mtime + 1))
        try:
            if not applied:
                results.append((label, 'NOT APPLIED — anchor absent or not unique; re-point it'))
                continue
            view_clear()
            p = subprocess.run(['php', 'artisan', 'test', TEST],
                               cwd=ROOT, capture_output=True, text=True)
            results.append((label, 'CAUGHT' if p.returncode != 0 else '*** SURVIVED ***'))
        finally:
            for path, (original, st) in snapshot.items():
                open(path, 'w').write(original)
                os.utime(path, (st.st_atime, st.st_mtime))
                if open(path).read() != original:
                    raise SystemExit('restore failed for %s — tree left mutated' % path)
            view_clear()
    for label, verdict in results:
        print(f'{verdict:20} {label}')
    return 0 if all(v == 'CAUGHT' for _, v in results) else 1


if __name__ == '__main__':
    sys.exit(run())
