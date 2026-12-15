<?php

namespace App\Support\Modules;

use App\Models\Role;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * MARKET-002 — RUNNING A PACKAGE'S SEEDER WITHOUT THE RE-ENABLE BEING ABLE TO KILL THE REQUEST.
 * =================================================================================================
 *
 * WHAT WAS MEASURED. `MARKET-002` records it in one line: *"`packages/workdo/ProductReview/.../
 * PermissionTableSeeder.php` does `Role::where('name','admin')->first()` then calls
 * `hasPermission()` with **no null check**, so `ModuleController::enable()`'s re-enable branch
 * (`Artisan::call('package:seed …')`) is a **fatal error on any install without a role named
 * `admin`**."*
 *
 * IT IS THIRTY-SIX MODULES, NOT ONE. Measured over all 217 vendored seeder files with comments
 * stripped by PHP's own tokenizer, and every figure is asserted against the tree by
 * `tests/Unit/Modules/VendoredSeederRoleLookupCensusTest`:
 *
 *     `Role::where('name', '<literal>')->first()` sites : 40, in 38 files
 *     UNGUARDED (dereferenced with no existence test)   : 38, in 36 modules
 *     the names looked up                              : `admin` 35, `super admin` 4, `company` 1
 *
 * `Helpdesk` and `SidebarCustomization` carry two each. A guard written for `ProductReview`, or for
 * the name `admin`, would have been short by 35 modules and two names.
 *
 * **THE FIRST VERSION OF THIS PARAGRAPH SAID "39 unguarded in 38 files ... 36 `admin`" AND BOTH
 * HALVES WERE WRONG**, from a census that appended comment tokens instead of dropping them and
 * that read `if (! $role->hasPermission($x))` -- the dereference itself -- as a null check. The
 * corrected census, and the two ways it was wrong, are in that test's docblock.
 *
 * THE VENDORED TREE CONTAINS THE CORRECT SHAPE TOO, which is the evidence that the 38 are an
 * oversight rather than a convention: exactly two of the 40 sites test the lookup first --
 * `LandingPage` (`super admin`, and it CREATES the role when absent) and first-party `LynomiaChat`.
 *
 * WHY THE GUARD IS HOST-SIDE. CLAUDE.md §2 forbids editing vendored `packages/workdo/` and no
 * authorisation to patch it has been given, so the 38 sites are read and not touched. Everything
 * here is first-party code in front of the `Artisan::call`.
 *
 * TWO LIMBS, AND THE FIRST IS THE ONE THAT MATTERS:
 *
 *   1. A PREFLIGHT. `PackageDeclaration::declaredRoleDependencies()` reads, statically, every role
 *      name the package's seeders look up; this asks the database which of them exist and REFUSES
 *      before running anything when one does not. The refusal names the role, so an operator is
 *      told the cause instead of meeting a 500.
 *   2. A BACKSTOP. The call is wrapped in `catch (\Throwable)`, because the preflight can only
 *      cover the failure mode it knows: a seeder can fail for reasons this cannot predict (a
 *      missing table, a unique-key collision, a `module.json` a reviewer has not seen), and a
 *      half-run seeder behind a rendered stack trace is the worst of the available outcomes.
 *
 * WHAT IT DOES NOT DO, deliberately. IT CREATES NO ROLE. A role is a permission-bearing record and
 * `LandingPage`'s seeder creating one is exactly the kind of decision a guard must not take on an
 * operator's behalf: which permissions a new `admin` role would carry is a business rule, and
 * inventing it here would grant access nobody asked for. It refuses and says what is missing.
 *
 * IT ALSO DOES NOT DECIDE WHETHER THE MODULE MAY RUN AT ALL. That is `ModuleTrust` (MARKET-004 /
 * `EX-010`), which gates EXECUTION of an unreviewed upload and runs while the container is
 * assembling. This runs inside a request, after authorization, and only makes a seeder's failure
 * legible.
 *
 * WHICH CALL SITES USE IT, AND THE ONE THAT DELIBERATELY DOES NOT. `package:seed` is reached from
 * first-party code in **five** places: the four branches of `ModuleController::enable()`, which all
 * go through this guard, and `HomeController::ensureLandingPageInstalled()`, which does not. That
 * exclusion is reasoned, not an oversight: it runs on an anonymous first visit to the root route of
 * a brand-new deployment, it seeds `LandingPage`, and `LandingPage` is one of the only two seeders
 * in the tree that HANDLES the missing role -- it creates `super admin` rather than dereferencing
 * null. Routing it through a guard whose first limb REFUSES on a missing role would break the one
 * install path that already copes, and `AnonymousLandingCacheFlushTest::
 * test_a_fresh_install_is_still_seeded_on_the_first_visit` asserts that path. The census test pins
 * `LandingPage` as guarded, so if that ever stops being true this reasoning fails loudly.
 *
 * **AND SINCE 2026-12-06 THAT EXCLUSION NO LONGER DEPENDS ON A CALL SITE NOT CALLING THIS CLASS.**
 * `MARKET-002` recorded the fatal as *"unreachable through the product's enable path rather than
 * fixed at source"*, and that scoping was exact: `package:seed` is first-party
 * ({@see \App\Console\Commands\PackageSeed}) and it asked this guard nothing, so a manual run, a
 * deploy script, and above all `package:seed` with NO ARGUMENT -- which loops all 70 packages and
 * used to abandon the rest on the first fatal -- were all unguarded. The command now preflights,
 * which makes this guard's own `Artisan::call` double-check: one extra `exists()` query, and the
 * price of a choke point that does not trust its callers. The exemption moved with the check, into
 * {@see SELF_HEALING}.
 */
final class ModuleSeedGuard
{
    /**
     * PACKAGES WHOSE OWN SEEDERS CREATE THE ROLE THEY LOOK UP, and which a role preflight must
     * therefore NOT refuse.
     *
     * **THIS WAS A PROPERTY OF A CALL SITE UNTIL 2026-12-06, WHICH IS WHY IT IS A CONSTANT NOW.**
     * `HomeController::ensureLandingPageInstalled()` seeds `LandingPage` on an anonymous first
     * visit to a brand-new deployment, and it survived the preflight *because it happened not to
     * call this guard* — an exemption no census could see, one tidy-up away from being lost by
     * somebody routing the five `package:seed` call sites through one helper. Now that
     * {@see \App\Console\Commands\PackageSeed} preflights the COMMAND, every caller reaches the
     * check, so the exemption has to be stated where the check is.
     *
     * `LandingPage` IS HERE AND `LynomiaChat` IS NOT, and the difference is the whole criterion.
     * Both are among the only two of the tree's 40 role lookups that test the lookup before
     * dereferencing it (`VendoredSeederRoleLookupCensusTest` measures that). But `LandingPage`
     * **creates** `super admin` when it is absent, so refusing it would break the one install path
     * that already copes; `LynomiaChat` tests and skips, so refusing it costs an operator one
     * sentence and exempting it would run a seeder whose role is missing for no gain.
     * `PackageSeedCommandGuardTest` asserts both directions, and asserts from the vendored source
     * that `LandingPage` really does still create a role — so if the vendor changes that seeder the
     * exemption fails loudly instead of quietly admitting a package that would now dereference
     * null.
     *
     * @var list<string>
     */
    public const SELF_HEALING = ['LandingPage'];

    /**
     * Whether a package's own seeders handle a missing role, so the preflight must not refuse it.
     *
     * Case-sensitive, because a package name is a directory name and a namespace segment on a
     * case-sensitive filesystem, and a case-insensitive match here would exempt `landingpage` —
     * a name that resolves to no package at all on Linux.
     */
    public static function isSelfHealing(string $module): bool
    {
        return in_array($module, self::SELF_HEALING, true);
    }

    /**
     * The role names this package's seeders expect to find, that do not exist.
     *
     * `Role` is one of the models CLAUDE.md lists as NOT `Cachable`, so this is a live read and
     * a role created a moment ago by another request is visible. That matters here: a cached miss
     * on "does this role exist" would refuse an install that is in fact fine.
     *
     * @return list<string> sorted, deduplicated; empty when nothing is missing
     */
    public static function missingRoles(string $module): array
    {
        $declared = PackageDeclaration::declaredRoleDependencies(
            base_path('packages/workdo/' . $module)
        );

        $missing = [];

        foreach ($declared as $role) {
            if (! Role::where('name', $role)->exists()) {
                $missing[] = $role;
            }
        }

        return $missing;
    }

    /**
     * Run `package:seed` for one module, or say in words why it was not run.
     *
     * @return string|null null when the seeder ran without throwing; otherwise the message to show
     */
    public static function seed(string $module): ?string
    {
        /*
         * THE NAME IS CHECKED BEFORE IT REACHES A PATH OR A COMMAND LINE, although every caller
         * today has already checked `Module::has()`. `base_path('packages/workdo/' . $module)` and
         * `'package:seed ' . $module` are both built from it, so a traversal or an argument-shaped
         * value must not get this far on the strength of a caller's discipline.
         */
        if (preg_match('/^[A-Za-z0-9_]+$/', $module) !== 1) {
            Log::warning('Refused to seed a package whose name is not a plain module name', [
                'module' => $module,
            ]);

            return __('That module could not be prepared. Its name is not one this platform recognises.');
        }

        $missing = self::missingRoles($module);

        if ($missing !== []) {
            Log::warning('Refused to seed a package whose seeders require a role that does not exist', [
                'module' => $module,
                'missing_roles' => $missing,
            ]);

            return __('This module could not be enabled: its installer expects the role :roles to already exist on this platform, and it does not. Nothing has been changed. Create the role, or ask whoever administers this platform to, and try again.', [
                'roles' => implode(', ', $missing),
            ]);
        }

        try {
            $exit = Artisan::call('package:seed ' . $module);

            /*
             * A NON-ZERO EXIT IS A FAILURE TOO, and it is handled here rather than ignored because
             * the thrown case is not the only way a seed does not happen.
             *
             * MEASURED 2026-11-30: `package:seed` reports "Seeder for package X not found." through
             * `$this->error()` and still exits **0**, so a seed that did not run reads as one that
             * did. That is not something this guard can fix -- the command is the host's own and
             * changing its contract would change every caller -- but a future non-zero exit must
             * not be swallowed, and a test can drive one. No output is inspected for error WORDS: a
             * list of failure spellings is always short by the one nobody thought of (CLAUDE.md §3),
             * and the output of a vendored seeder is not a vocabulary this code can enumerate.
             */
            if ($exit !== 0) {
                Log::error('A package seeder exited non-zero while enabling a module', [
                    'module' => $module,
                    'exit_code' => $exit,
                ]);

                return __('This module could not be enabled: its installer failed. Nothing further has been changed. The details are in the platform log.');
            }
        } catch (\Throwable $e) {
            /*
             * THE MESSAGE IS NOT SHOWN TO THE OPERATOR, and that is not timidity: a seeder's
             * exception message can carry a SQL statement and column values, and this screen is
             * reachable by a permission-holder rather than only by the platform owner. The log
             * carries the detail; the screen carries the fact and the name of the module.
             */
            Log::error('A package seeder failed while enabling a module', [
                'module' => $module,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            return __('This module could not be enabled: its installer failed. Nothing further has been changed. The details are in the platform log.');
        }

        return null;
    }
}
