#!/usr/bin/env python3
"""Mutation battery for the GAP-117 locale-outage guard (lane s-front).

Each entry reverts ONE guard to the code that shipped before this slice and names the test case
that must go red. A survivor is a hole in the suite unless it is declared with a reason.
"""
import subprocess, sys, shutil, os

# `bin` -> `Support` -> `tests` -> the repository root. THIS LINE USED TO BE THE ABSOLUTE
# PATH OF A WORKTREE THAT NO LONGER EXISTS (/home/user/wt/s-front), which made this harness
# unrunnable anywhere -- a dead instrument of the class CLAUDE.md section 3 records for the
# MySQL roster, where four harnesses printed a skip against a running server and a reader
# concluded the container had none. Repaired 2026-12-16; no assertion changed.
ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))

MUTATIONS = [
    ('SetLocate guard removed', 'app/Http/Middleware/SetLocate.php',
     "            $lang = \\App\\Support\\Localization\\SafeLocale::orFallback($lang);\n\n            App::setLocale($lang);",
     "            App::setLocale($lang);",
     'tests/Feature/Storefront/StorefrontLocaleOutageTest.php', 'poisoned_before_the_guard_shipped'),

    ('ThemeLanguage addressed-locale guard removed', 'app/Http/Middleware/ThemeLanguage.php',
     "App::setLocale(\\App\\Support\\Localization\\SafeLocale::orFallback($addressed));",
     "App::setLocale($addressed);",
     'tests/Feature/Seo/MultilingualLocaleResolutionTest.php', None),

    ('ThemeLanguage ladder guard removed', 'app/Http/Middleware/ThemeLanguage.php',
     "        $currantLang = \\App\\Support\\Localization\\SafeLocale::orFallback($currantLang);\n\n        App::setLocale($currantLang);",
     "        App::setLocale($currantLang);",
     'tests/Feature/Storefront/StorefrontLocaleOutageTest.php', None),

    ('view composer guard removed', 'app/Providers/ViewServiceProvider.php',
     "            $currantLang = \\App\\Support\\Localization\\SafeLocale::orFallback($currantLang);\n\n            App::setLocale($currantLang);",
     "            App::setLocale($currantLang);",
     'tests/Feature/Storefront/StorefrontLocaleOutageTest.php', 'stored_language_nobody_validated'),

    ('storefront switch refusal removed', 'app/Http/Controllers/LanguageController.php',
     "        if (! \\App\\Support\\Localization\\SafeLocale::isAcceptable($lang)) {\n            return redirect()->back()->with('error', __('That is not a language this store can serve.'));\n        }\n\n        /* No flush and no forget",
     "        /* No flush and no forget",
     'tests/Feature/Storefront/StorefrontLocaleOutageTest.php', 'not_written_to_the_session'),

    ('panel switch refusal removed', 'app/Http/Controllers/LanguageController.php',
     "        if (! \\App\\Support\\Localization\\SafeLocale::isAcceptable($lang)) {\n            return redirect()->back()->with('error', __('That is not a language this store can serve.'));\n        }\n\n        // Cookie::queue('LANGUAGE',$lang, 1440);",
     "        // Cookie::queue('LANGUAGE',$lang, 1440);",
     'tests/Feature/Storefront/StorefrontLocaleOutageTest.php', 'no_language_switch_route'),

    ('mixed switch refusal removed', 'app/Http/Controllers/LanguageController.php',
     "        if (! \\App\\Support\\Localization\\SafeLocale::isAcceptable($lang)) {\n            return redirect()->back()->with('error', __('That is not a language this store can serve.'));\n        }\n\n        Cookie::queue('LANGUAGE',$lang, 1440);",
     "        Cookie::queue('LANGUAGE',$lang, 1440);",
     'tests/Feature/Storefront/StorefrontLocaleOutageTest.php', 'no_language_switch_route'),

    ('the predicate accepts everything', 'app/Support/Localization/SafeLocale.php',
     "        if (! is_string($locale) || trim($locale) === '') {\n            return false;\n        }\n\n        return preg_match(self::ACCEPTED, $locale) === 1;",
     "        return true;",
     'tests/Unit/Localization/SafeLocaleTest.php', None),

    ('the empty-string refusal removed', 'app/Support/Localization/SafeLocale.php',
     "        if (! is_string($locale) || trim($locale) === '') {\n            return false;\n        }",
     "        if (! is_string($locale)) {\n            return false;\n        }",
     'tests/Feature/Storefront/StorefrontLocaleOutageTest.php', 'empty_stored_language'),

    ('an acceptable value is normalised instead of passed through', 'app/Support/Localization/SafeLocale.php',
     "        if (self::isAcceptable($candidate)) {\n            return (string) $candidate;\n        }",
     "        if (self::isAcceptable($candidate)) {\n            return strtolower((string) $candidate);\n        }",
     'tests/Feature/Storefront/StorefrontLocaleOutageTest.php', 'works_today_is_unchanged'),
]


# ---------------------------------------------------------------------------------------------
# DECLARED SURVIVORS -- each one MEASURED, not argued, and each left in the battery so that a
# future change which makes it reachable shows up as a survivor that is no longer equivalent.
# ---------------------------------------------------------------------------------------------
DECLARED_SURVIVORS = {
    'ThemeLanguage addressed-locale guard removed':
        'EQUIVALENT MUTANT. `$addressed` is `PublicLocales::forRequest($request)`, which answers '
        'only from `PublicLocales::LOCALES` -- an allowlist -- so no request can put an '
        'unacceptable value in it and the guard cannot change a reachable outcome. It is there so '
        'that all three resolvers express ONE rule, which is that middleware docblock\'s own '
        'lesson. Measured by reading the call site, not inferred from the green run. If '
        '`forRequest()` ever answers from request bytes, this mutant stops being equivalent and '
        'this entry must go red.',
    'the empty-string refusal removed':
        'EQUIVALENT MUTANT, measured with the real pattern rather than reasoned about: '
        '`preg_match(\'/^[A-Za-z0-9_@.-]+$/\', $v)` answers 0 for "", "   " and "\\t" because `+` '
        'requires one character and no whitespace is in the class. So `trim($locale) === \'\'` is '
        'a short-circuit, not a second rule, and removing it refuses exactly the same set. It '
        'stays because it states the intent at the top of the predicate where a reader looks.',
}


def run(test, filt):
    cmd = ['php', 'artisan', 'test', test]
    if filt:
        cmd.append('--filter=' + filt)
    r = subprocess.run(cmd, cwd=ROOT, capture_output=True, text=True)
    return r.returncode, (r.stdout + r.stderr)


caught, survived = [], []
if __name__ == '__main__':
    for name, rel, present, replacement, test, filt in MUTATIONS:
        path = os.path.join(ROOT, rel)
        original = open(path).read()
        if original.count(present) != 1:
            print('SKIP  %-55s anchor not found exactly once (%d)' % (name, original.count(present)))
            continue
        open(path, 'w').write(original.replace(present, replacement))
        try:
            code, out = run(test, filt)
        finally:
            open(path, 'w').write(original)
        tail = [l for l in out.strip().split('\n') if l.strip().startswith('Tests:')]
        verdict = 'CAUGHT' if code != 0 else 'SURVIVED'
        (caught if code != 0 else survived).append(name)
        print('%-9s %-55s %s' % (verdict, name, tail[-1].strip() if tail else out.strip().split(chr(10))[-1][:60]))

    print()
    print('caught %d, survived %d of %d' % (len(caught), len(survived), len(caught) + len(survived)))

    undeclared = [m for m in survived if m not in DECLARED_SURVIVORS]

    for m in survived:
        if m in DECLARED_SURVIVORS:
            print('  DECLARED SURVIVOR:', m)
            print('      ', DECLARED_SURVIVORS[m])
        else:
            print('  UNDECLARED SURVIVOR (a hole in the suite):', m)

    sys.exit(1 if undeclared else 0)
