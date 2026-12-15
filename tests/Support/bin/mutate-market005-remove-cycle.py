#!/usr/bin/env python3
"""
MARKET-005 — MUTATIONS FOR THE REMOVE-THEN-REINSTALL CYCLE.

`MARKET-005` is «تعليق التطبيقات أو سحب صلاحياتها دون إتلاف بيانات التاجر» and its one open leg was
*whether the withdrawal is reversible*, which nothing covered. The new cases measure the cycle; these
mutations prove they measure it rather than agreeing with it.

The widening mutations matter as much as the narrowing ones here. A test that only asserts "the
module's own rows went" passes for a handler that deleted everything, which is the opposite of what
this requirement protects — so two of these mutations make `remove()` take MORE, not less.

Run from the repository root:  python3 tests/Support/bin/mutate-market005-remove-cycle.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/ModuleController.php'
TEST = 'tests/Feature/Marketplace/RemoveThenReinstallRestoresWhatItCanTest.php'

TRANSACTION = (
    "            DB::transaction(function () use ($removable) {\n"
    "                Permission::where('module', $removable->name)->delete();\n"
    "                AddOnManager::where('module', $removable->name)->delete();\n"
    "            });"
)

MUTATIONS = [
    Mutation(
        name='remove() stops withdrawing the permissions at all (the withdrawal is the requirement)',
        path=CONTROLLER,
        old=TRANSACTION,
        new=(
            "            DB::transaction(function () use ($removable) {\n"
            "                AddOnManager::where('module', $removable->name)->delete();\n"
            "            });"
        ),
        test_file=TEST,
        filter='test_removing_the_module_takes_its_own_rows_and_leaves_everything_else',
    ),
    Mutation(
        name='remove() leaves the install row, which blocks re-installation',
        path=CONTROLLER,
        old=TRANSACTION,
        new=(
            "            DB::transaction(function () use ($removable) {\n"
            "                Permission::where('module', $removable->name)->delete();\n"
            "            });"
        ),
        test_file=TEST,
        filter='test_removing_the_module_takes_its_own_rows_and_leaves_everything_else',
    ),
    Mutation(
        name='WIDENED: remove() deletes EVERY module\'s permissions, not just this one\'s',
        path=CONTROLLER,
        old="                Permission::where('module', $removable->name)->delete();",
        new="                Permission::query()->delete();",
        test_file=TEST,
        filter='test_removing_the_module_takes_its_own_rows_and_leaves_everything_else',
    ),
    Mutation(
        name='WIDENED: remove() deletes every install row, so every app is uninstalled',
        path=CONTROLLER,
        old="                AddOnManager::where('module', $removable->name)->delete();",
        new="                AddOnManager::query()->delete();",
        test_file=TEST,
        filter='test_removing_the_module_takes_its_own_rows_and_leaves_everything_else',
    ),
    Mutation(
        name='WIDENED: remove() deletes the merchant\'s roles as well',
        path=CONTROLLER,
        old="                AddOnManager::where('module', $removable->name)->delete();",
        new=(
            "                AddOnManager::where('module', $removable->name)->delete();\n"
            "                \\App\\Models\\Role::query()->where('created_by', 1)->delete();"
        ),
        test_file=TEST,
        filter='test_removing_the_module_takes_its_own_rows_and_leaves_everything_else',
    ),
    Mutation(
        name='the directory is left behind, so the removal is not a removal',
        path=CONTROLLER,
        old="            $this->deleteDirectory($removable->directory);",
        new="            // $this->deleteDirectory($removable->directory);",
        test_file=TEST,
        filter='test_removing_the_module_takes_its_own_rows_and_leaves_everything_else',
    ),
    Mutation(
        name='enable() stops seeding, so the withdrawal becomes irreversible',
        path=CONTROLLER,
        old=(
            "                    if ($seedRefusal = \\App\\Support\\Modules\\ModuleSeedGuard::seed($request->name)) {\n"
            "                        return redirect()->back()->with('error', $seedRefusal);\n"
            "                    }\n"
            "                    $module->enable();\n"
            "                    Module::moduleCacheForget($request->name);"
        ),
        new=(
            "                    $module->enable();\n"
            "                    Module::moduleCacheForget($request->name);"
        ),
        test_file=TEST,
        filter='test_enabling_the_reinstalled_module_restores_its_permissions_through_its_seeder',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
