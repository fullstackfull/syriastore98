#!/usr/bin/env python3
"""
MARKET-002 — MUTATIONS FOR THE HOST-SIDE `package:seed` GUARD.

Run from the repository root:  python3 tests/Support/bin/mutate-market002-seed-guard.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

GUARD = 'app/Support/Modules/ModuleSeedGuard.php'
READER = 'app/Support/Modules/PackageDeclaration.php'
CONTROLLER = 'app/Http/Controllers/ModuleController.php'
TEST = 'tests/Feature/Modules/ModuleSeedGuardTest.php'

MUTATIONS = [
    Mutation(
        name='the preflight is dropped, so the seeder runs against a missing role (the defect)',
        path=GUARD,
        old="        if ($missing !== []) {",
        new="        if (false) {",
        test_file=TEST,
        filter='test_the_guard_refuses_naming_the_role_and_runs_no_seeder',
    ),
    Mutation(
        name='the refusal stops naming the missing role',
        path=GUARD,
        old="            return __('This module could not be enabled: its installer expects the role :roles to already exist on this platform, and it does not. Nothing has been changed. Create the role, or ask whoever administers this platform to, and try again.', [\n                'roles' => implode(', ', $missing),\n            ]);",
        new="            return __('This module could not be enabled: its installer failed. Nothing further has been changed. The details are in the platform log.');",
        test_file=TEST,
        filter='test_the_guard_refuses_naming_the_role_and_runs_no_seeder',
    ),
    Mutation(
        name='the throwable backstop is removed',
        path=GUARD,
        old="        } catch (\\Throwable $e) {",
        new="        } catch (\\DomainException $e) {",
        test_file=TEST,
        filter='test_a_throwing_seeder_becomes_a_refusal_rather_than_a_fatal',
    ),
    Mutation(
        name="the exception's own message is shown on screen",
        path=GUARD,
        old="            return __('This module could not be enabled: its installer failed. Nothing further has been changed. The details are in the platform log.');\n        }\n\n        return null;",
        new="            return $e->getMessage();\n        }\n\n        return null;",
        test_file=TEST,
        filter='test_the_refusal_does_not_leak_the_exception_text',
    ),
    Mutation(
        name='a non-zero exit is ignored',
        path=GUARD,
        old="            if ($exit !== 0) {",
        new="            if (false) {",
        test_file=TEST,
        filter='test_a_non_zero_exit_is_a_refusal',
    ),
    Mutation(
        name='the module name is no longer checked before it reaches a path',
        path=GUARD,
        old="        if (preg_match('/^[A-Za-z0-9_]+$/', $module) !== 1) {",
        new="        if (false) {",
        test_file=TEST,
        filter='test_a_module_name_that_is_not_a_plain_name_is_refused_without_touching_the_filesystem',
    ),
    Mutation(
        name='the reader counts a commented-out role lookup (the defect the first version shipped)',
        path=READER,
        old="                if (is_array($token)) {\n                    if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {\n                        $code .= ' ';\n\n                        continue;\n                    }\n\n                    $code .= $token[1];\n\n                    continue;\n                }\n\n                $code .= $token;",
        new="                $code .= is_array($token) ? $token[1] : $token;",
        test_file=TEST,
        filter='test_a_commented_out_role_lookup_is_not_a_dependency',
    ),
    # ---------------------------------------------------------------------------------------------
    # A MEASURED, EXPECTED SURVIVOR — recorded rather than deleted, and NOT a test gap.
    #
    # The same comment-stripping mutation as above, aimed at the cross-check that drives the
    # production reader over the REAL vendored tree, SURVIVES. Measured: of the 70 packages,
    # **zero** have a role SET that changes when comments are read. The only commented-out mention
    # in the tree is `LynomiaChat`'s NOTE docblock, it names `admin`, the same file names `admin`
    # in live code, and `declaredRoleDependencies()` deduplicates — so the extra site cannot reach
    # the method's output. The defect is real (it shipped, and it is fixed) but on today's tree it
    # is observable only through a fixture, which is what
    # `ModuleSeedGuardTest::test_a_commented_out_role_lookup_is_not_a_dependency` is for, and that
    # mutation IS caught above.
    #
    # It is left in this file as a comment rather than as a running mutation because a run that
    # prints one survivor every time trains the reader to ignore survivors.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="the census goes back to reading `if (! $r->hasPermission())` as a null check",
        path='tests/Unit/Modules/VendoredSeederRoleLookupCensusTest.php',
        old="                    \"/(if\\s*\\(\\s*!?\\s*\\(?\\s*{$variable}\\s*(\\)|&&|\\|\\||!==|===|!=|==|\\?)\"",
        new="                    \"/(if\\s*\\(\\s*!?\\s*\\(?\\s*{$variable}\\s*(.|&&|\\|\\||!==|===|!=|==|\\?)\"",
        test_file='tests/Unit/Modules/VendoredSeederRoleLookupCensusTest.php',
        filter='test_the_unguarded_sites_are_the_ones_the_host_side_guard_is_for',
    ),
    Mutation(
        name='the branch an operator actually reaches loses its guard (the fatal, end to end)',
        path=CONTROLLER,
        old="                    if ($seedRefusal = \\App\\Support\\Modules\\ModuleSeedGuard::seed($request->name)) {\n                        return redirect()->back()->with('error', $seedRefusal);\n                    }\n\n                    $filePath = base_path('packages/workdo/' . $request->name . '/module.json');",
        new="                    Artisan::call('package:seed ' . $request->name);\n\n                    $filePath = base_path('packages/workdo/' . $request->name . '/module.json');",
        test_file=TEST,
        filter='test_an_operator_enabling_a_module_gets_a_readable_refusal_and_no_half_install',
    ),
    Mutation(
        name='one of the four controller sites loses its guard',
        path=CONTROLLER,
        old="                    if ($seedRefusal = \\App\\Support\\Modules\\ModuleSeedGuard::seed($request->name)) {\n                        return redirect()->back()->with('error', $seedRefusal);\n                    }\n                    $module->enable();\n                    Module::moduleCacheForget($request->name);",
        new="                    Artisan::call('package:seed ' . $request->name);\n                    $module->enable();\n                    Module::moduleCacheForget($request->name);",
        test_file=TEST,
        filter='test_the_controller_calls_package_seed_only_through_the_guard',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
