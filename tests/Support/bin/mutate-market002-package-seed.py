#!/usr/bin/env python3
"""
`MARKET-002` / `GAP-361` — MUTATIONS FOR THE FIRST-PARTY CHOKE POINT (`package:seed`).

Eight one-change mutations, each applied alone, run, and reverted.

WHY THIS SLICE NEEDED A FIRST-PARTY SEAM AT ALL. The obvious remedy for `GAP-361` is a null check
in each of 38 vendored seeders, which CLAUDE.md section 2 forbids and no owner has authorised. The
guard in front of `ModuleController::enable()`'s four `Artisan::call` sites was the previous answer,
and `MARKET-002`'s row scoped it exactly: the fatal became *"unreachable through the product's
enable path"*. `app/Console/Commands/PackageSeed.php` is FIRST-PARTY, and it is where every route
to a vendored seeder meets -- including the ones the guard never saw.

  1-2.  THE PREFLIGHT. (1) removes it, which is the shipped state restored: `package:seed X` typed
        by an operator ran a seeder that dereferences a role that is not there. (2) exempts every
        package from it, the same hole reached through the exemption rather than through its
        absence -- worth a separate mutation because an exemption list is the thing a later edit
        widens.
  3.    THE EXEMPTION IS NOT EMPTY EITHER. Removing `LandingPage` from `SELF_HEALING` refuses the
        anonymous first-visit install path, which is the one install path that already copes. The
        mutation is caught by the exemption's own both-directions case, so the list cannot drift in
        either direction.
  4-5.  THE TWO VERDICTS THAT WERE ONE. (4) makes a package whose seeder class will not load read
        as a SUCCESS -- the measured defect: *"a seed that did not run reads as one that did"*.
        (5) makes a package with no seeder file read as a FAILURE, which is the regression the
        first version of this slice really shipped: it reddened `ModuleCompatibilityGateTest` two
        files away, because that test's fixture is a synthetic package directory with no seeder and
        `enable()` reported "its installer failed" for a module that was fine.
  6.    THE LOOP STOPS AT THE FIRST FAILURE AGAIN, which is the worst shape of `GAP-361`: one fatal
        in seventy packages abandoning the remaining sixty-nine and leaving an install seeded part
        of the way, with nothing saying where it stopped.
  4, 8. BOTH SURVIVED THE FIRST RUN AND BOTH WERE INSTRUMENT WEAKNESSES, repaired rather than
        reclassified. (4) was driven by a package that is not installed at all, so the DIRECTORY
        check refused it one step earlier and the branch under mutation was never reached -- a
        synthetic directory with a real seeder FILE and no loadable class now drives it. (8)
        asserted only exit 1, and seeding all seventy ALSO exits 1 because some are refused, so the
        assertion held for the opposite fact; what discriminates is that a refusal names no
        package.
  7.    THE NAME CHECK. A traversal or a namespace-shaped value reaching `base_path()` and a
        constructed class name that `class_exists()` autoloads.
  8.    `package:seed ''` MEANS "ALL" AGAIN -- the truthiness test the signature invites, where a
        script whose variable was never set seeds all seventy packages instead of failing.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

CMD = 'app/Console/Commands/PackageSeed.php'
GUARD = 'app/Support/Modules/ModuleSeedGuard.php'
TEST = 'tests/Feature/Modules/PackageSeedCommandGuardTest.php'
COMPAT_TEST = 'tests/Feature/Modules/ModuleCompatibilityGateTest.php'

MUTATIONS = [
    Mutation(
        name='1. the command stops preflighting the roles a package needs',
        path=CMD,
        old='        if (! ModuleSeedGuard::isSelfHealing($packageName)) {',
        new='        if (false) {',
        test_file=TEST,
        filter='test_the_command_refuses_a_package_whose_seeder_needs_a_role_that_does_not_exist',
    ),
    Mutation(
        name='2. every package is treated as self-healing, so nothing is preflighted',
        path=GUARD,
        old='        return in_array($module, self::SELF_HEALING, true);',
        new='        return true;',
        test_file=TEST,
        filter='test_only_the_package_that_creates_its_own_role_is_exempt_from_the_preflight',
    ),
    Mutation(
        name='3. the one package that creates its own role loses its exemption',
        path=GUARD,
        old="    public const SELF_HEALING = ['LandingPage'];",
        new='    public const SELF_HEALING = [];',
        test_file=TEST,
        filter='test_only_the_package_that_creates_its_own_role_is_exempt_from_the_preflight',
    ),
    Mutation(
        name='4. a seeder class that will not load reads as a successful seed',
        path=CMD,
        old="""        if ($seederClass === null) {
            /* NOW A NON-ZERO EXIT. See the class docblock: this printed an error and exited 0. */""",
        new="""        if ($seederClass === null) {
            return 0;
        }

        if (false) {""",
        test_file=TEST,
        filter='test_a_seeder_file_whose_class_will_not_load_exits_non_zero',
    ),
    Mutation(
        name='5. a package that declares no seeder reads as a failure',
        path=CMD,
        old="""        if (! $this->hasSeederFile($packageName)) {
            $this->info("Package {$packageName} declares no database seeder; nothing to seed.");

            return 0;
        }""",
        new="""        if (! $this->hasSeederFile($packageName)) {
            $this->error("Package {$packageName} declares no database seeder.");

            return 1;
        }""",
        test_file=TEST,
        filter='test_a_package_directory_with_no_seeder_file_succeeds',
    ),
    Mutation(
        name='5b. the same mutation, measured where it really landed: two files away',
        path=CMD,
        old="""            $this->info("Package {$packageName} declares no database seeder; nothing to seed.");

            return 0;""",
        new="""            $this->error("Package {$packageName} declares no database seeder.");

            return 1;""",
        test_file=COMPAT_TEST,
        filter='test_a_manifest_declaring_a_string_dependency_does_not_throw',
    ),
    Mutation(
        name='6. seeding every package stops at the first failure again',
        path=CMD,
        old="""            if ($this->seedOne($package) !== 0) {
                $failed[] = $package;
            }""",
        new="""            if ($this->seedOne($package) !== 0) {
                $failed[] = $package;

                break;
            }""",
        test_file=TEST,
        filter='test_seeding_every_package_reports_each_one_and_does_not_stop_at_the_first_failure',
    ),
    Mutation(
        name='7. the package name is not checked before it reaches a path and a class name',
        path=CMD,
        old="        if (preg_match('/^[A-Za-z0-9_]+$/', $packageName) !== 1) {",
        new='        if (false) {',
        test_file=TEST,
        filter='test_a_name_that_is_not_a_module_name_is_refused',
    ),
    Mutation(
        name="8. an empty argument means \"all packages\" again",
        path=CMD,
        old="""        return $packageName !== null
            ? $this->seedOne((string) $packageName)
            : $this->seedAllPackages();""",
        new="""        return $packageName
            ? $this->seedOne((string) $packageName)
            : $this->seedAllPackages();""",
        test_file=TEST,
        filter='test_an_empty_package_name_is_refused_rather_than_meaning_every_package',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
