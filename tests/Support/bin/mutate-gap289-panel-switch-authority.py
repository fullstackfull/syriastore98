#!/usr/bin/env python3
"""GAP-289 mutation harness: each mutant restores a half of the defect this slice closed.

A survivor means the suite is green about nothing. Every file is restored in a `finally`, mtime
included, and `view:clear` runs after each edit because a compiled Blade is a third cache that
reverses mutation results (CLAUDE.md section 1).
"""
import os, subprocess, sys, shutil, tempfile

# `bin` -> `Support` -> `tests` -> the repository root. THIS LINE USED TO BE THE ABSOLUTE
# PATH OF A WORKTREE THAT NO LONGER EXISTS (/home/user/wt/int-khalti), which made this harness
# unrunnable anywhere -- a dead instrument of the class CLAUDE.md section 3 records for the
# MySQL roster, where four harnesses printed a skip against a running server and a reader
# concluded the container had none. Repaired 2026-12-16; no assertion changed.
ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))
AUTH = os.path.join(ROOT, 'app/Support/Settings/PanelSwitchAuthority.php')
CTRL = os.path.join(ROOT, 'app/Http/Controllers/SettingController.php')
BRAND = os.path.join(ROOT, 'resources/views/setting/brand_setting.blade.php')
STOCK = os.path.join(ROOT, 'resources/views/setting/stock_setting.blade.php')
REFUND = os.path.join(ROOT, 'resources/views/setting/refund_setting.blade.php')

BEHAVIOUR = 'tests/Feature/Merchant/SettingsPanelWithheldSwitchesTest.php'
CENSUS = 'tests/Unit/Settings/SettingsPanelSwitchCensusTest.php'
FILES = (AUTH, CTRL, BRAND, STOCK, REFUND)

# (label, file, old, new, test file the mutant must redden)
MUTANTS = [
    ('withheld() keeps every declared name (the deliberate post lands again)', AUTH,
     "            if (! self::shows($panel, $field, $user)) {\n                unset($post[$field]);\n            }",
     "            if (false) {\n                unset($post[$field]);\n            }", BEHAVIOUR),

    ('resolve() defaults every switch for every saver (the silent rewrite returns)', AUTH,
     "            if (self::shows($panel, $field, $user)) {\n                $out[$field] = $request->has($field) ? $declared['on'] : $declared['off'];\n            }",
     "            if (true) {\n                $out[$field] = $request->has($field) ? $declared['on'] : $declared['off'];\n            }", BEHAVIOUR),

    ('shows() stops asking the audience', AUTH,
     "        if (! self::inAudience($declared['audience'], $user)) {\n            return false;\n        }",
     "        if (false) {\n            return false;\n        }", BEHAVIOUR),

    ('shows() stops asking the plan entitlement', AUTH,
     "        return ! isset($declared['entitlement']) || self::planAllows($user, $declared['entitlement']);",
     "        return true;", BEHAVIOUR),

    ('resolve() writes the posted value rather than the switch\'s own', AUTH,
     "$out[$field] = $request->has($field) ? $declared['on'] : $declared['off'];",
     "$out[$field] = $request->has($field) ? $request->input($field) : $declared['off'];", BEHAVIOUR),

    ('resolve() drops the absent-means-off default (a switch can never be turned back off)', AUTH,
     "                $out[$field] = $request->has($field) ? $declared['on'] : $declared['off'];",
     "                if ($request->has($field)) { $out[$field] = $declared['on']; }", BEHAVIOUR),

    ('withholdsOwnerSwitches() answers yes to everyone', AUTH,
     "        if (self::inAudience(self::OPERATOR, $user) || self::inAudience(self::MERCHANT, $user)) {\n            return false;\n        }",
     "        if (false) {\n            return false;\n        }", BEHAVIOUR),

    # ANCHORED ON THE GATE PLUS THE LINE IT GUARDS, NOT ON THE RULE'S VALUE. The rule used to be
    # the string 'required'; GAP-387 made it a shape rule (a list of strings, because a bare
    # `required` stored values that later raised a TypeError inside every order writer's stock
    # loop). The old anchor quoted that value, so it matched ZERO times afterwards -- and this
    # script PRINTS "ANCHOR AMBIGUOUS (0)" and moves on rather than failing, which is how a
    # mutation stops asserting anything without anybody noticing.
    ('StockSettings() requires the notification set of everyone again', CTRL,
     "        if ($showsNotification) {\n            $rules['notification'] = [",
     "        if (true) {\n            $rules['notification'] = [", BEHAVIOUR),

    ('StockSettings() stops asking before it writes the notification set', CTRL,
     "        if ($showsNotification) {\n            $post['notification'] = json_encode($request->input('notification'));\n        }",
     "        if (true) {\n            $post['notification'] = json_encode($request->input('notification'));\n        }", BEHAVIOUR),

    # --- the census: a view that goes back to deciding for itself, and the shapes it must still see
    ("the brand panel asks `users.type` about taxes again", BRAND,
     "@if ($ssShows('taxes'))",
     "@if (auth()->user() && auth()->user()->type == 'admin')", CENSUS),

    ("the stock panel asks `users.type` again", STOCK,
     "@if ($ssShows('stock_management') || $ssShows('notification'))",
     "@if (auth()->user()->type == 'admin')", CENSUS),

    ("the brand panel keeps the authority call but drops the field it names", BRAND,
     "@if ($ssShows('SIGNUP'))",
     "@if ($ssShows('taxes'))", CENSUS),

    ("the brand panel stops drawing a declared switch at all", BRAND,
     'name="SITE_RTL" id="SITE_RTL"',
     'name="SITE_RTL_renamed" id="SITE_RTL"', CENSUS),

    ("the refund panel loses the hidden companion that makes its switch post", REFUND,
     '<input type="hidden" name="shipping_policy_confirmed" value="0">',
     '', CENSUS),

    # --- the screen says so: the note, and the languages it says it in
    ("the brand panel stops explaining the withheld switches", BRAND,
     "@if (\\App\\Support\\Settings\\PanelSwitchAuthority::withholdsOwnerSwitches(\\App\\Support\\Settings\\PanelSwitchAuthority::BRAND))",
     "@if (false)", BEHAVIOUR),

    ("the stock panel explains the withheld switches to the wrong principal", STOCK,
     "@if (\\App\\Support\\Settings\\PanelSwitchAuthority::withholdsOwnerSwitches(\\App\\Support\\Settings\\PanelSwitchAuthority::STOCK))",
     "@if (true)", BEHAVIOUR),

    ("the brand note loses its translation call", BRAND,
     "{{ __('Some switches on this panel belong to the store owner and are not shown to you. Saving this panel leaves them exactly as they are.') }}",
     "Some switches on this panel belong to the store owner and are not shown to you. Saving this panel leaves them exactly as they are.", BEHAVIOUR),

    # --- the one-line omission found while censusing the handler
    ("the brand save files the CSRF token as a setting again", CTRL,
     "        unset($post['_token'], $post['_method']);\n\n",
     "", BEHAVIOUR),
]


def run_suite(test):
    subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT, capture_output=True)
    r = subprocess.run(['php', 'artisan', 'test', test], cwd=ROOT, capture_output=True, text=True)
    return r.returncode, (r.stdout + r.stderr)


def main():
    originals = {}
    for path in FILES:
        with open(path, encoding='utf-8') as fh:
            originals[path] = fh.read()
        originals[(path, 'mtime')] = os.stat(path).st_mtime

    caught, survived = [], []
    try:
        for label, path, old, new, test in MUTANTS:
            src = originals[path]
            if old not in src:
                print('ANCHOR MISSING -- %s' % label)
                survived.append(label + '  [anchor missing]')
                continue
            if src.count(old) != 1:
                print('ANCHOR AMBIGUOUS (%d) -- %s' % (src.count(old), label))
                survived.append(label + '  [anchor ambiguous]')
                continue
            with open(path, 'w', encoding='utf-8') as fh:
                fh.write(src.replace(old, new, 1))
            code, out = run_suite(test)
            with open(path, 'w', encoding='utf-8') as fh:
                fh.write(src)
            os.utime(path, (originals[(path, 'mtime')], originals[(path, 'mtime')]))
            if code == 0:
                survived.append(label)
                print('SURVIVED  %s' % label)
            else:
                failed = [l.strip() for l in out.splitlines() if 'Tests:' in l]
                caught.append(label)
                print('caught    %s   (%s)' % (label, failed[-1] if failed else 'non-zero exit'))
    finally:
        for path in FILES:
            with open(path, 'w', encoding='utf-8') as fh:
                fh.write(originals[path])
            os.utime(path, (originals[(path, 'mtime')], originals[(path, 'mtime')]))
        subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT, capture_output=True)

    print('\n%d caught, %d survived, of %d' % (len(caught), len(survived), len(MUTANTS)))
    for s in survived:
        print('  SURVIVOR: %s' % s)
    return 1 if survived else 0


if __name__ == '__main__':
    sys.exit(main())
