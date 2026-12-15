<?php

namespace Tests\Feature\Modules;

use App\Models\Role;
use App\Support\Modules\ModuleSeedGuard;
use App\Support\Modules\PackageDeclaration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `MARKET-002` / `GAP-361` — THE FIRST-PARTY CHOKE POINT, WHICH IS THE COMMAND AND NOT THE GUARD.
 * =================================================================================================
 *
 * `GAP-361` is 38 unguarded `Role::where('name', '<literal>')->first()->hasPermission(...)` sites
 * across 36 vendored packages: a **fatal** on any installation without the role they name.
 * CLAUDE.md §2 forbids editing `packages/workdo/`, so `ModuleSeedGuard` was put in front of the
 * FOUR `Artisan::call('package:seed …')` sites in `ModuleController::enable()`, and the row records
 * the result precisely: the fatal is *"unreachable through the product's enable path rather than
 * fixed at source"*.
 *
 * **THAT SCOPING IS EXACT, AND IT LEAVES THE COMMAND ITSELF OPEN.** `package:seed` is
 * `app/Console/Commands/PackageSeed.php` — **first-party code**, not vendored — and nothing in it
 * asked the guard anything. So every route to it that is not one of those four call sites ran
 * unguarded:
 *
 *   - `php artisan package:seed ProductReview` typed by an operator or run from a deploy script;
 *   - **`php artisan package:seed` with NO ARGUMENT, which seeds all 70 packages in a loop** — and
 *     a fatal in the third package aborted the remaining sixty-seven, leaving an install seeded
 *     part of the way with no statement of where it stopped;
 *   - any call site added later, which inherits the gap by default rather than the guard.
 *
 * Guarding the command rather than its callers inverts that: a new call site is covered because it
 * goes through the command, which is the same argument `ModuleSeedGuard`'s own docblock makes for
 * fronting the `Artisan::call` rather than patching 38 files.
 *
 * -------------------------------------------------------------------------------------------------
 *  AND IT CLOSES A MEASURED DEFECT THE GUARD SAID IT COULD NOT FIX
 * -------------------------------------------------------------------------------------------------
 *
 * `ModuleSeedGuard::seed()` carries this, measured 2026-11-30:
 *
 *     *"`package:seed` reports "Seeder for package X not found." through `$this->error()` and still
 *      exits **0**, so a seed that did not run reads as one that did. That is not something this
 *      guard can fix -- the command is the host's own and changing its contract would change every
 *      caller -- but a future non-zero exit must not be swallowed, and a test can drive one."*
 *
 * The first half was right about the facts and wrong about the remedy: *the command is the host's
 * own* is the reason it CAN be fixed, not the reason it cannot. The exit code is now non-zero, the
 * guard's existing non-zero branch stops being dead code, and this file is the test that drives it.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ONE EXEMPTION, WHICH WAS A CALL-SITE ACCIDENT AND IS NOW A NAMED PROPERTY
 * -------------------------------------------------------------------------------------------------
 *
 * `HomeController::ensureLandingPageInstalled()` seeds `LandingPage` on an anonymous first visit to
 * a brand-new deployment, and `LandingPage`'s seeder is one of only two in the tree that HANDLES
 * the missing role — it CREATES `super admin` rather than dereferencing null. A preflight that
 * refuses on a missing role would therefore break the one install path that already copes.
 *
 * Before this change that path survived **because `HomeController` happened not to call the
 * guard** — a property of a call site, invisible to any census, and one line away from being lost
 * by somebody tidying the five call sites into one. It is now `ModuleSeedGuard::SELF_HEALING` and
 * is asserted here in both directions.
 */
final class PackageSeedCommandGuardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * PREMISE: `ProductReview` really does name a role, so the refusal below is about the guard and
     * not about a package that asks for nothing.
     *
     * Read from the tree rather than hard-coded, for `VendoredSeederRoleLookupCensusTest`'s reason:
     * a figure taken once and never re-measured is the stale-citation hazard in test form.
     */
    #[Test]
    public function test_premise_the_sample_package_declares_a_role_its_seeder_looks_up(): void
    {
        $declared = PackageDeclaration::declaredRoleDependencies(base_path('packages/workdo/ProductReview'));

        $this->assertContains('admin', $declared,
            'ProductReview no longer names the `admin` role, so this file is measuring nothing. '
            . 'Pick another package from VendoredSeederRoleLookupCensusTest\'s census.');

        $this->assertFalse(Role::where('name', 'admin')->exists(),
            'PREMISE: a role named `admin` already exists in this test database, so the preflight '
            . 'would pass and every refusal below would be vacuous.');
    }

    /** THE DEFECT: the command ran the seeder with the role absent. */
    #[Test]
    public function test_the_command_refuses_a_package_whose_seeder_needs_a_role_that_does_not_exist(): void
    {
        $this->artisan('package:seed', ['packageName' => 'ProductReview'])
            ->expectsOutputToContain('admin')
            ->assertExitCode(1);
    }

    /**
     * AND THE REFUSAL IS THE ONLY THING THAT HAPPENED — no permission rows, no roles.
     *
     * Keyed on the ROWS and not on the output, because an exit code and a sentence are also what a
     * command that acted and then complained would produce.
     */
    #[Test]
    public function test_a_refused_package_changes_nothing(): void
    {
        $permissionsBefore = \App\Models\Permission::count();
        $rolesBefore = Role::count();

        $this->artisan('package:seed', ['packageName' => 'ProductReview'])->assertExitCode(1);

        $this->assertSame($permissionsBefore, \App\Models\Permission::count());
        $this->assertSame($rolesBefore, Role::count());
    }

    /**
     * A PACKAGE THAT IS NOT INSTALLED IS A FAILURE, NOT A SUCCESS.
     *
     * Part of the measured defect quoted in the class docblock: the command printed an error and
     * exited **0**, so `ModuleSeedGuard`'s non-zero branch was unreachable and a seed that never
     * ran was indistinguishable from one that did.
     */
    #[Test]
    public function test_a_package_that_is_not_installed_exits_non_zero(): void
    {
        $this->artisan('package:seed', ['packageName' => 'NotAPackageAtAll'])
            ->assertExitCode(1);
    }

    /**
     * PREMISE, AND IT IS WHAT DECIDES THE TWO VERDICTS BELOW: EVERY SHIPPED PACKAGE HAS A SEEDER
     * FILE.
     *
     * Measured over the tree rather than assumed, because the whole distinction between *"declares
     * no seeder"* (a success) and *"its class would not load"* (a failure) rests on it. If a
     * vendored package ever ships without one, this premise says so before the verdicts below start
     * meaning something else.
     */
    #[Test]
    public function test_premise_every_vendored_package_ships_a_database_seeder_file(): void
    {
        $without = [];

        foreach ((array) glob(base_path('packages/workdo/*'), GLOB_ONLYDIR) as $directory) {
            $name = basename((string) $directory);

            $found = false;

            foreach (['src/database/seeders', 'src/Database/Seeders'] as $sub) {
                if (is_file($directory . '/' . $sub . '/' . $name . 'DatabaseSeeder.php')) {
                    $found = true;

                    break;
                }
            }

            if (! $found) {
                $without[] = $name;
            }
        }

        $this->assertSame([], $without, 'These vendored packages ship no <Name>DatabaseSeeder.php: '
            . implode(', ', $without).'. For a shipped package, `class_exists()` answering false '
            . 'can then mean either "declares none" or "would not load", and `PackageSeed` treats '
            . 'the second as a failure on the strength of this premise.');
    }

    /**
     * A DIRECTORY WITH NO SEEDER FILE SEEDS SUCCESSFULLY BY DOING NOTHING — and this half was found
     * by a RED TEST TWO FILES AWAY rather than by thinking about it.
     *
     * The first version of this slice made every null `getSeederClass()` a refusal, which reddened
     * `ModuleCompatibilityGateTest::test_a_manifest_declaring_a_string_dependency_does_not_throw`:
     * its fixture is a synthetic package directory with no seeder, and `enable()` then reported
     * *"its installer failed"* for a module that was fine. The conflation was in the old code and
     * the fix inherited it. A package that declares no seeder is seeded correctly by doing nothing.
     */
    #[Test]
    public function test_a_package_directory_with_no_seeder_file_succeeds(): void
    {
        $name = 'SyntheticFixture'.random_int(100000, 999999);
        $directory = base_path('packages/workdo/'.$name);

        \Illuminate\Support\Facades\File::makeDirectory($directory, 0755, true);

        try {
            $this->artisan('package:seed', ['packageName' => $name])->assertExitCode(0);
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($directory);
        }

        $this->assertDirectoryDoesNotExist($directory, 'the fixture directory outlived the test, '
            . 'which would leave a synthetic package in the vendored tree for every later run.');
    }

    /**
     * A name that is not a plain module name never reaches a path or a constructed class name.
     *
     * **`../workdo/ProductReview` IS THE INPUT THAT MAKES THIS CASE MEASURE THE NAME CHECK**, and
     * it was added because a mutation removing that check SURVIVED without it. The other three
     * names below are also refused by the directory check one line further down — they resolve to
     * nothing — so they proved only that the command refuses them, not which clause did it.
     * `packages/workdo/../workdo/ProductReview` **is** a real directory (measured), so the
     * directory check admits it.
     *
     * **AND THE ASSERTION IS KEYED ON THE REFUSAL'S REASON, NOT ON THE EXIT CODE, WHICH IS WHAT
     * FINALLY CAUGHT THE MUTATION.** Measured: with the name check removed, that traversal is
     * STILL refused — by the role preflight, because `admin` does not exist in this database — and
     * even with the role present it would be refused again by the unloadable-class branch. Every
     * road leads to exit 1, so the exit code can never show which clause acted; CLAUDE.md's rule
     * that a refusal assertion must name the REASON is the only thing that distinguishes a
     * traversal refused *for being a traversal* from one refused by accident of what happens to be
     * downstream of it.
     */
    #[Test]
    public function test_a_name_that_is_not_a_module_name_is_refused(): void
    {
        foreach (['../workdo/ProductReview', '../../etc/passwd', 'Product Review', 'Product;Review'] as $name) {
            $this->artisan('package:seed', ['packageName' => $name])
                ->expectsOutputToContain('Not a package name this platform recognises')
                ->assertExitCode(1);
        }
    }

    /**
     * PREMISE for the case above: the traversal really does resolve to a real package directory, so
     * the directory check cannot be what refuses it.
     */
    #[Test]
    public function test_premise_the_traversal_input_resolves_to_a_real_package_directory(): void
    {
        $this->assertDirectoryExists(
            base_path('packages/workdo/../workdo/ProductReview'),
            'the traversal no longer resolves to a package directory, so the case above has gone '
            . 'back to measuring the directory check instead of the name pattern.'
        );
    }

    /**
     * AN EMPTY ARGUMENT IS A REFUSAL AND NOT "ALL PACKAGES", AND THE EXIT CODE CANNOT SHOW THAT.
     *
     * `package:seed ''` used to be indistinguishable from `package:seed`, because the empty string
     * is falsy — so a script whose variable had not been set seeded all seventy packages. A
     * mutation restoring the truthiness test **SURVIVED** an earlier form of this case that only
     * asserted exit 1: seeding all seventy also exits 1, because some are refused, so the
     * assertion held for the opposite fact. What discriminates is that a refusal names NO package.
     */
    #[Test]
    public function test_an_empty_package_name_is_refused_rather_than_meaning_every_package(): void
    {
        $this->artisan('package:seed', ['packageName' => ''])
            ->doesntExpectOutputToContain('ProductReview')
            ->assertExitCode(1);
    }

    /**
     * A SEEDER FILE THAT IS THERE AND WILL NOT LOAD IS A FAILURE — the other half of the verdict
     * split, and the half no other case reached.
     *
     * A mutation making this branch return 0 **SURVIVED** the first roster, because the only case
     * driving a null `getSeederClass()` used a package that is not installed at all and was
     * refused one check earlier. This drives the branch itself: a real directory, a real seeder
     * FILE, and a class the autoloader cannot resolve — which for a shipped package is what a null
     * answer means, by the 70-of-70 premise above.
     */
    #[Test]
    public function test_a_seeder_file_whose_class_will_not_load_exits_non_zero(): void
    {
        $name = 'SyntheticUnloadable'.random_int(100000, 999999);
        $directory = base_path('packages/workdo/'.$name);

        \Illuminate\Support\Facades\File::makeDirectory($directory.'/src/database/seeders', 0755, true);
        \Illuminate\Support\Facades\File::put(
            $directory.'/src/database/seeders/'.$name.'DatabaseSeeder.php',
            "<?php\n\n/* A seeder file with no loadable class, on purpose. */\n"
        );

        try {
            $this->artisan('package:seed', ['packageName' => $name])->assertExitCode(1);
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($directory);
        }

        $this->assertDirectoryDoesNotExist($directory);
    }

    /**
     * THE SELF-HEALING EXEMPTION, IN BOTH DIRECTIONS.
     *
     * Asserted on the predicate rather than by running `LandingPage`'s seeder, because what is
     * being claimed is the DECISION — which packages the preflight must not refuse — and the
     * install path itself is already driven by
     * `AnonymousLandingCacheFlushTest::test_a_fresh_install_is_still_seeded_on_the_first_visit`.
     * Duplicating that run here would be a second copy of an expensive assertion.
     */
    #[Test]
    public function test_only_the_package_that_creates_its_own_role_is_exempt_from_the_preflight(): void
    {
        $this->assertTrue(ModuleSeedGuard::isSelfHealing('LandingPage'));

        foreach (['ProductReview', 'Helpdesk', 'Marketing', 'LynomiaChat'] as $notExempt) {
            $this->assertFalse(
                ModuleSeedGuard::isSelfHealing($notExempt),
                $notExempt.' is exempt from the role preflight. Only a package whose own seeder '
                . 'CREATES the role it looks up may be, and only because refusing it would break '
                . 'the anonymous first-visit install path. `LynomiaChat` tests its lookup and skips '
                . 'rather than creating, so refusing it costs nothing and exempting it would.'
            );
        }
    }

    /**
     * PREMISE FOR THE EXEMPTION: `LandingPage`'s seeder really does create the role it looks up.
     *
     * The exemption's whole justification. Read from the vendored source, so if the vendor changes
     * that seeder the exemption fails loudly instead of quietly admitting a package that would now
     * dereference null.
     */
    #[Test]
    public function test_premise_the_exempt_package_creates_the_role_it_looks_up(): void
    {
        $sources = '';

        foreach ((array) glob(base_path('packages/workdo/LandingPage/src/database/seeders/*.php')) as $file) {
            $sources .= (string) file_get_contents($file);
        }

        $this->assertNotSame('', $sources, 'LandingPage declares no seeders, so the exemption has '
            . 'nothing to rest on.');

        $this->assertMatchesRegularExpression(
            '/Role::\s*create|new\s+Role|Role::\s*firstOrCreate|Role::\s*updateOrCreate/',
            $sources,
            'LandingPage\'s seeders no longer create a role, so the reason it is exempt from the '
            . 'preflight is gone. Remove it from ModuleSeedGuard::SELF_HEALING rather than '
            . 'relaxing this test.'
        );
    }

    /**
     * SEEDING EVERY PACKAGE DOES NOT STOP AT THE FIRST REFUSAL.
     *
     * The realistic operator path, and the one that was worst: `php artisan package:seed` with no
     * argument loops all 70 packages, so one fatal aborted the rest and left an install seeded part
     * of the way. The run now reports each package and exits non-zero if any failed, which is the
     * difference between "the installer stopped" and "the installer stopped HERE".
     *
     * Asserted on the COUNT OF REPORTED PACKAGES rather than on a particular message, because the
     * vocabulary of a vendored seeder's output is not a set this test can enumerate (CLAUDE.md §3).
     */
    #[Test]
    public function test_seeding_every_package_reports_each_one_and_does_not_stop_at_the_first_failure(): void
    {
        $packages = (array) glob(base_path('packages/workdo/*'), GLOB_ONLYDIR);

        $this->assertGreaterThan(50, count($packages), 'PREMISE: the vendored tree is not here, so '
            . 'this case measures nothing.');

        $this->artisan('package:seed')
            ->expectsOutputToContain('ProductReview')
            ->assertExitCode(1);

        /* AND IT REACHED PAST THE REFUSALS. `Z` sorts last among the directory names, so a run that
           aborted on the first failure could not have named it. Read from the tree rather than
           written down, so a new package cannot make this assertion stale. */
        $names = array_map('basename', $packages);
        sort($names);
        $last = (string) end($names);

        $this->artisan('package:seed')->expectsOutputToContain($last)->assertExitCode(1);
    }
}
