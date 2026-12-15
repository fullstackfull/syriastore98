#!/usr/bin/env python3
"""Mutations for the `ADM-001` prefix-agnostic operator-navigation census (lane i-saas).

Two verdicts per mutant, because "the suite went red" does not show that the NEW cases did the
work. `proves_the_new_cases` mutants must additionally leave the PRE-EXISTING, platform-keyed cases
GREEN -- that is the claim: these screens were outside every case in the file until now.
"""
import os, re, subprocess, sys

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))
TEST = 'tests/Feature/Saas/OperatorPlatformNavigationTest.php'

# The cases that existed before this slice, by method name.
OLD_CASES = '|'.join([
    'test_premise_the_census_finds_the_operators_platform_screens',
    'test_premise_the_two_readings_of_the_recognition_agree',
    'test_every_operator_screen_is_gated_and_every_named_rule_is_declared',
    'test_every_platform_wide_operator_screen_is_in_the_operators_navigation',
    'test_the_platform_entries_carry_no_permission_name',
    'test_no_platform_screen_leaks_into_a_merchant_navigation',
    'test_every_operator_navigation_entry_names_a_registered_route',
    'test_the_group_is_in_the_rendered_sidebar_and_not_only_in_the_menu_object',
    'test_the_operator_can_open_every_platform_screen_the_navigation_offers',
])

LISTENER = 'app/Listeners/SuperAdminMenuListener.php'
PACKAGE_LISTENER = 'packages/workdo/LynomiaChat/src/app/Listeners/SuperAdminMenuListener.php'


def drop_menu_entry(route_name):
    """Remove the whole $menu->add([...]) block whose 'route' is this name."""
    def edit(s):
        at = s.find("'route' => '" + route_name + "',")
        if at < 0:
            return s
        start = s.rfind('->add([', 0, at)
        if start < 0:
            return s
        start = s.rfind('$', 0, start)
        end = s.find(']);', at)
        if end < 0:
            return s
        return s[:start] + s[end + 3:]
    return edit


A_FOREIGN_OPERATOR_SCREEN = """
Route::middleware(['auth', 'xss', \\App\\Http\\Middleware\\PlatformOperatorOnly::class])->group(function () {
    Route::get('operator-tools/ledger', fn () => 'x')->name('operator-tools.ledger');
});
"""

MUTANTS = [
    ('the plan-coupon navigation entry is deleted',
     [(LISTENER, drop_menu_entry('plan-coupon.index'))], True),

    ("the module's own navigation entry for its operator screen is deleted",
     [(PACKAGE_LISTENER, drop_menu_entry('lynomia.admin.index'))], True),

    ('a NEW operator screen ships at a foreign prefix with no navigation',
     [('routes/web.php', lambda s: s + A_FOREIGN_OPERATOR_SCREEN)], True),

    ('the exclusion list is emptied, so a form and a download must be in the sidebar',
     [(TEST, lambda s: re.sub(r"private const NOT_A_SIDEBAR_SCREEN = \[.*?\n    \];",
                              "private const NOT_A_SIDEBAR_SCREEN = [];", s, flags=re.S))], False),

    ('a screen that does not exist is excused from the navigation',
     [(TEST, lambda s: s.replace("    private const NOT_A_SIDEBAR_SCREEN = [\n",
                                 "    private const NOT_A_SIDEBAR_SCREEN = [\n"
                                 "        'platform.invented.index' => 'a reason long enough to pass the length check on it',\n"))], False),

    ('an exclusion is reduced to a label instead of a reason',
     [(TEST, lambda s: re.sub(r"'plan-coupon\.create' => 'the CREATE FORM.*?,\n        'platform",
                              "'plan-coupon.create' => 'a form',\n        'platform", s, flags=re.S))], False),

    ('the census is keyed on the platform prefix again',
     [(TEST, lambda s: s.replace(
         "            if (str_contains($uri, '{')) {\n"
         "                continue;   // a parameterised sub-page has no standalone address for a sidebar\n"
         "            }",
         "            if (str_contains($uri, '{') || ! str_starts_with($uri, 'platform/')) {\n"
         "                continue;\n"
         "            }"))], False),

    ('the membership case reads the FILTERED menu, which drops a module entry',
     [(TEST, lambda s: s.replace(
         "            array_column($this->declaredOperatorMenu($operator), 'route')));\n\n        $missing = [];",
         "            array_column($this->operatorMenu($operator), 'route')));\n\n        $missing = [];"))], False),
]


def run_phpunit(extra=None):
    cmd = ['php', 'artisan', 'test', TEST]
    if extra:
        cmd += ['--filter', extra]
    return subprocess.run(cmd, cwd=ROOT, capture_output=True, text=True).returncode


def run():
    results = []
    for label, edits, proves_new in MUTANTS:
        saved, applied = [], True
        for rel, mutate in edits:
            path = os.path.join(ROOT, rel)
            original = open(path, encoding='utf-8').read()
            saved.append((path, original, os.stat(path)))
            mutated = mutate(original)
            if mutated == original:
                applied = False
                break
            open(path, 'w', encoding='utf-8').write(mutated)
            st = saved[-1][2]
            os.utime(path, (st.st_atime, st.st_mtime + 1))
        try:
            if not applied:
                results.append((label, 'NOT APPLIED — re-point this mutation'))
                continue
            caught = run_phpunit() != 0
            verdict = 'CAUGHT' if caught else '*** SURVIVED ***'
            if caught and proves_new:
                old_green = run_phpunit(OLD_CASES) == 0
                verdict += ' (old cases still green)' if old_green \
                    else ' (but an OLD case caught it too)'
            results.append((label, verdict))
        finally:
            for path, original, st in saved:
                open(path, 'w', encoding='utf-8').write(original)
                os.utime(path, (st.st_atime, st.st_mtime))
    for label, verdict in results:
        print(f'{verdict:38} {label}')
    return 0 if all(v.startswith('CAUGHT') for _, v in results) else 1


if __name__ == '__main__':
    sys.exit(run())
