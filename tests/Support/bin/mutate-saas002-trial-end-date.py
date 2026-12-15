#!/usr/bin/env python3
"""Mutations for the SAAS-001 / SAAS-002 "the trial's own end date" slice (lane i-saas).

Each mutant is a list of (relative path, text -> text) edits applied together, so a mutation that
has to touch the controller and the view, or the view and a translation file, is one mutant. mtime
is restored and `view:clear` runs on both sides of every mutant: a compiled Blade is a third cache
and a restore that does not move the mtime renders the PREVIOUS version, which reverses the verdict
(CLAUDE.md section 1).

THE ANCHORS ARE CHOSEN TO MATCH ONCE. The previous script in this lane reported a surviving mutant
that was really an EQUIVALENT one: its anchor appeared twice, `str.replace` changed both copies, and
the sameness the test asserted still held. Every anchor below is asserted unique by the runner --
`mutate()` returning the input unchanged is reported as NOT APPLIED rather than quietly passing.

AND THE RUNNER ITSELF CORRUPTED THE TREE ON ITS FIRST RUN, which is recorded here because the
symptom pointed at the mutants and the cause was the harness. Two edits of ONE mutant that touch the
SAME file each saved "the content I read", so the second snapshot was the file WITH the first edit
already applied -- and restoring the snapshots in forward order wrote the clean original and then
wrote the half-mutated copy back over it. The view was left holding `$onTrial = false;`, and the
three following mutants, which share that anchor, reported NOT APPLIED. **In a different order they
would have reported CAUGHT**, by the revert that was still sitting in the file rather than by
anything they changed -- a whole run of false green. Fixed by snapshotting each distinct path ONCE,
restoring from that snapshot, and then VERIFYING on disk that every touched file is byte-identical
to it before the next mutant starts; a mismatch aborts rather than carrying on.
"""
import json, os, re, subprocess, sys

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))
TEST = 'tests/Feature/Saas/MerchantTrialEndDateIsTheTrialsTest.php'

VIEW = 'resources/views/subscription/index.blade.php'
CTRL = 'app/Http/Controllers/SubscriptionController.php'
AR = 'resources/lang/ar.json'

ON_TRIAL = "$onTrial = $state === SubscriptionLifecycle::TRIALLING && $trialExpiry !== null;"
ACTIVE_UNTIL = "$activeUntil = $onTrial ? $trialExpiry->format('Y-m-d') : $effectiveAt;"
TRIAL_DATE = """<span class="ss-num">{{ $trialExpiry->format('Y-m-d') }}</span>"""
CONSEQ = ('On that day this account moves to the free plan. Nothing is deleted, and you can choose '
          'a paid plan before or after it.')
DAYS = ('{0}today is the last day of the trial|{1}:count day of the trial left, today included'
        '|[2,*]:count days of the trial left, today included')
CTRL_READ = "$trialExpiry = SubscriptionLifecycle::readableExpiryDate($owner->trial_expire_date);"


def sub(old, new):
    def edit(s):
        return s.replace(old, new) if s.count(old) == 1 else s
    return edit


def sub_all(old, new, expect):
    """Replace every occurrence, but only when there are exactly as many as expected."""
    def edit(s):
        return s.replace(old, new) if s.count(old) == expect else s
    return edit


def ar_without(key):
    def edit(s):
        data = json.loads(s)
        if key not in data:
            return s
        data.pop(key)
        return json.dumps(data, ensure_ascii=False, indent=4) + "\n"
    return edit


MUTANTS = [
    # ---------------------------------------------------------------- the revert
    ('THE REVERT: the shipped screen -- "Paid up to" and the plan period for every state',
     [(VIEW, sub(ON_TRIAL, "$onTrial = false;")),
      (VIEW, sub(ACTIVE_UNTIL, "$activeUntil = $effectiveAt;"))]),

    # ---------------------------------------------------------------- the date itself
    ('the trial row prints the PLAN PERIOD date under the trial label',
     [(VIEW, sub(TRIAL_DATE, """<span class="ss-num">{{ $expiry->format('Y-m-d') }}</span>"""))]),

    ('the day count beside the trial date counts the plan period (a Year of "trial left")',
     [(VIEW, sub_all('$trialDaysRemaining', '$daysRemaining', 3))]),

    ('the controller reads the PLAN column into the trial date',
     [(CTRL, sub(CTRL_READ,
                 "$trialExpiry = SubscriptionLifecycle::readableExpiryDate($owner->plan_expire_date);"))]),

    ('the controller counts the plan period into the trial count',
     [(CTRL, sub("'trialDaysRemaining' => $this->daysRemaining($trialExpiry),",
                 "'trialDaysRemaining' => $this->daysRemaining($expiry),"))]),

    ('the controller stops passing the trial date to the view',
     [(CTRL, sub("            'trialExpiry' => $trialExpiry,\n", ''))]),

    # ---------------------------------------------------------------- which state gets the row
    ('keyed on the COLUMN instead of the lifecycle state',
     [(VIEW, sub(ON_TRIAL, "$onTrial = $trialExpiry !== null;"))]),

    ('keyed on the wrong state constant',
     [(VIEW, sub(ON_TRIAL,
                 "$onTrial = $state === SubscriptionLifecycle::ACTIVE && $trialExpiry !== null;"))]),

    ('the trial wording applied to everybody',
     [(VIEW, sub(ON_TRIAL, "$onTrial = true;"))]),

    # ---------------------------------------------------------------- the consequence
    ('the "what happens on that day" sentence removed',
     [(VIEW, sub("""                                <span class="ss-page-header__subtitle d-block">
                                    {{ __('""" + CONSEQ + """') }}
                                </span>
""", ''))]),

    ('the sentence kept, the free plan no longer named',
     [(VIEW, sub('moves to the free plan. Nothing is deleted',
                 'ends. Nothing is deleted')),
      (AR, ar_without(CONSEQ))]),

    # ---------------------------------------------------------------- the second surface
    # ONLY THE TWO READS, NEVER THE ASSIGNMENT. Replacing `$activeUntil` everywhere turned the
    # assignment into `$effectiveAt = $onTrial ? $trialExpiry... : $effectiveAt;`, which REBINDS
    # `$effectiveAt` to the trial's date and leaves the rendering correct -- an equivalent mutant
    # manufactured by the anchor, reported as SURVIVED on the first run. Second instance of this
    # class in this lane; both were the instrument rather than the product.
    ('the stopping block goes back to naming the plan period to a trialling merchant',
     [(VIEW, sub('@if ($activeUntil === null)', '@if ($effectiveAt === null)')),
      (VIEW, sub("['date' => $activeUntil]", "['date' => $effectiveAt]"))]),

    ('the ternary arms swapped: the trial gets the period date and the payer gets the trial',
     [(VIEW, sub(ACTIVE_UNTIL,
                 "$activeUntil = $onTrial ? $effectiveAt : $trialExpiry->format('Y-m-d');"))]),

    # ---------------------------------------------------------------- Arabic
    ('Arabic loses the row label: an Arabic merchant reads "Trial ends"',
     [(AR, ar_without('Trial ends'))]),

    ('Arabic loses the plural day count: an Arabic label over an English sentence',
     [(AR, ar_without(DAYS))]),

    ('Arabic loses the consequence sentence',
     [(AR, ar_without(CONSEQ))]),
]


def view_clear():
    subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT,
                   stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def run():
    results = []
    for label, edits in MUTANTS:
        # ONE SNAPSHOT PER DISTINCT PATH, taken before any edit of this mutant is applied. See the
        # module docstring: a per-edit snapshot restores a half-mutated copy over the clean one.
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
