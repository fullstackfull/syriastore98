#!/usr/bin/env python3
"""Mutations for the IAM-003 / GAP-198 "the screen names its own switch" slice (lane i-saas).

Each mutant is a list of (relative path, text -> text) edits applied together, so a mutation that
has to touch both a view and a translation file can be expressed as one mutant. mtime is restored
and `view:clear` is run on both sides of every mutant, because a compiled Blade is a third cache
and `shutil.copy`-style restores render the PREVIOUS version (see CLAUDE.md section 1).
"""
import json, os, re, subprocess, sys

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))
TEST = 'tests/Feature/Security/OperatorApprovalSwitchIsNamedTest.php'

VIEW = 'resources/views/platform/approvals.blade.php'
SENTENCE = ("{{ __('The switch itself is a deployment setting applied by whoever deploys this "
            "platform, and deliberately not a control on this screen: a button here would let one "
            "operator switch off a control that exists to require two.') }}")
CODE = '<code>OPERATOR_APPROVALS_ENFORCED</code>'


def drop_nth(needle, n):
    """Remove only the n-th (0-based) occurrence, so each branch can be mutated on its own."""
    def edit(s):
        out, start = s, 0
        for i in range(n + 1):
            at = out.find(needle, start)
            if at < 0:
                return s
            if i == n:
                return out[:at] + out[at + len(needle):]
            start = at + len(needle)
        return s
    return edit


def ar_without_key(s):
    data = json.loads(s)
    data.pop("The switch itself is a deployment setting applied by whoever deploys this platform, "
             "and deliberately not a control on this screen: a button here would let one operator "
             "switch off a control that exists to require two.", None)
    return json.dumps(data, ensure_ascii=False, indent=4) + "\n"


def ar_translating_the_setting(s):
    data = json.loads(s)
    data["OPERATOR_APPROVALS_ENFORCED"] = "مفتاح الموافقات"
    return json.dumps(data, ensure_ascii=False, indent=4) + "\n"


MUTANTS = [
    ('sentence removed from the ON branch only',
     [(VIEW, drop_nth(SENTENCE, 0))]),

    ('sentence removed from the OFF branch only',
     [(VIEW, drop_nth(SENTENCE, 1))]),

    ('sentence kept, the setting name removed from both branches',
     [(VIEW, lambda s: s.replace(CODE, '<code>a deployment setting</code>'))]),

    ('setting name misspelled (singular ACTION)',
     [(VIEW, lambda s: s.replace('OPERATOR_APPROVALS_ENFORCED', 'OPERATOR_APPROVAL_ENFORCED'))]),

    ('whole paragraph removed from both branches',
     [(VIEW, lambda s: re.sub(r'\n *<p class="ss-muted mt-3 mb-0">.*?</p>', '', s, flags=re.S))]),

    ('Arabic entry removed: the sentence reaches an Arabic operator in English',
     [('resources/lang/ar.json', ar_without_key)]),

    ('the setting name made translatable and then translated away',
     [(VIEW, lambda s: s.replace(CODE, "<code>{{ __('OPERATOR_APPROVALS_ENFORCED') }}</code>")),
      ('resources/lang/ar.json', ar_translating_the_setting)]),

    ('the lockout advice whose referent this slice supplied is deleted',
     [(VIEW, lambda s: s.replace(', or switch this control off until you have.', '.'))]),

    ('the whole .env.example block removed',
     [('.env.example', lambda s: re.sub(
         r'\n# --- two-person approval for dangerous operator actions.*$', '\n', s, flags=re.S))]),

    ('.env.example keeps the prose and loses the commented-out assignment',
     [('.env.example', lambda s: s.replace('\n# OPERATOR_APPROVALS_ENFORCED=false', ''))]),

    ('.env.example SETS the switch live instead of showing it commented out',
     [('.env.example', lambda s: s.replace('# OPERATOR_APPROVALS_ENFORCED=false',
                                           'OPERATOR_APPROVALS_ENFORCED=true'))]),

    ('.env.example stops sending the deployer to the screen that measures eligibility',
     [('.env.example', lambda s: s.replace('open `/platform/approvals` as an operator and read',
                                           'check your operator accounts and read'))]),

    ('the shipped default flipped to enforced',
     [('config/operator_approvals.php',
       lambda s: s.replace("env('OPERATOR_APPROVALS_ENFORCED', false)",
                           "env('OPERATOR_APPROVALS_ENFORCED', true)"))]),
]


def view_clear():
    subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT,
                   stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def run():
    results = []
    for label, edits in MUTANTS:
        saved, applied = [], True
        for rel, mutate in edits:
            path = os.path.join(ROOT, rel)
            original = open(path).read()
            saved.append((path, original, os.stat(path)))
            mutated = mutate(original)
            if mutated == original:
                applied = False
                break
            open(path, 'w').write(mutated)
            st = saved[-1][2]
            os.utime(path, (st.st_atime, st.st_mtime + 1))
        try:
            if not applied:
                results.append((label, 'NOT APPLIED — anchor text gone; re-point this mutation'))
                continue
            view_clear()
            p = subprocess.run(['php', 'artisan', 'test', TEST],
                               cwd=ROOT, capture_output=True, text=True)
            results.append((label, 'CAUGHT' if p.returncode != 0 else '*** SURVIVED ***'))
        finally:
            for path, original, st in saved:
                open(path, 'w').write(original)
                os.utime(path, (st.st_atime, st.st_mtime))
            view_clear()
    for label, verdict in results:
        print(f'{verdict:20} {label}')
    return 0 if all(v == 'CAUGHT' for _, v in results) else 1


if __name__ == '__main__':
    sys.exit(run())
