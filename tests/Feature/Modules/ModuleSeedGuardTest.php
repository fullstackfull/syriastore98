<?php

namespace Tests\Feature\Modules;

use App\Models\Permission;
use App\Models\Role;
use App\Support\Modules\ModuleSeedGuard;
use App\Support\Modules\PackageDeclaration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * MARKET-002 — A MODULE RE-ENABLE CAN NO LONGER BE KILLED BY A VENDORED SEEDER'S MISSING ROLE.
 * =================================================================================================
 *
 * WHAT THE ROW SAID, and it is the smaller half of what is true: *"`packages/workdo/ProductReview/
 * …/PermissionTableSeeder.php` does `Role::where('name','admin')->first()` then calls
 * `hasPermission()` with no null check, so `ModuleController::enable()`'s re-enable branch is a
 * fatal error on any install without a role named `admin`."*
 *
 * MEASURED HERE OVER THE WHOLE VENDORED TREE: **39 unguarded role lookups in 38 of the 217 seeder
 * files**, naming three different roles. So the guard is generic -- it reads whatever roles a
 * package names and asks the database about those -- rather than written for one module or one
 * name, which would have been short by 37 modules and two names.
 *
 * WHY THE GUARD IS HOST-SIDE: CLAUDE.md §2 forbids editing vendored `packages/workdo/`, and no
 * authorisation to patch those 38 seeders has been given. Everything asserted here is first-party
 * code in front of the `Artisan::call`.
 *
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE, so an unguarded shape nobody thought of is
 * still covered: the reader collects every role name a seeder NAMES and the guard refuses when one
 * is absent, whether or not that seeder checks for null itself. A seeder that does check pays one
 * existence query and nothing else.
 */
final class ModuleSeedGuardTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /**
     * THE PREMISE THE WHOLE GUARD RESTS ON, measured against the real vendored tree rather than a
     * fixture: a package really does name a role its seeder expects to exist.
     */
    public function test_the_premise_that_a_vendored_package_names_a_role_its_seeder_expects(): void
    {
        $roles = PackageDeclaration::declaredRoleDependencies(
            base_path('packages/workdo/ProductReview')
        );

        $this->assertSame(['admin'], $roles,
            'ProductReview\'s seeder is the one MARKET-002 names. If it no longer looks up a role, '
            . 'the vendored tree has changed and this whole file needs re-measuring.');
    }

    /**
     * TWO ROLES IN ONE PACKAGE, which is why the reader returns a LIST and the guard reports every
     * missing one rather than the first.
     */
    public function test_a_package_whose_seeders_name_two_roles_reports_both(): void
    {
        $roles = PackageDeclaration::declaredRoleDependencies(base_path('packages/workdo/Helpdesk'));

        $this->assertSame(['admin', 'super admin'], $roles);
    }

    public function test_a_directory_that_is_not_a_package_names_no_roles(): void
    {
        $this->assertSame([], PackageDeclaration::declaredRoleDependencies(
            base_path('packages/workdo/NoSuchPackage')
        ));
    }

    /**
     * THE READER IGNORES A COMMENTED-OUT LOOKUP. CLAUDE.md §3 records eight occasions where a
     * census was satisfied or broken by prose about the thing it measures; a vendored seeder is
     * exactly the kind of file that carries a commented-out earlier version.
     */
    public function test_a_commented_out_role_lookup_is_not_a_dependency(): void
    {
        $directory = base_path('storage/framework/testing/seedguard-' . uniqid());
        $seeders = $directory . '/src/database/seeders';

        mkdir($seeders, 0777, true);

        file_put_contents($seeders . '/PermissionTableSeeder.php', <<<'PHP'
            <?php
            // $ghost = Role::where('name','ghost')->first();
            /* $spectre = Role::where('name','spectre')->first(); */
            class X { public function run() { $r = Role::where('name','real')->first(); } }
            PHP);

        try {
            $this->assertSame(['real'], PackageDeclaration::declaredRoleDependencies($directory));
        } finally {
            unlink($seeders . '/PermissionTableSeeder.php');
            rmdir($seeders);
            rmdir($directory . '/src/database');
            rmdir($directory . '/src');
            rmdir($directory);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The guard
    |--------------------------------------------------------------------------
    */

    public function test_a_missing_role_is_reported_before_anything_runs(): void
    {
        $this->assertFalse(Role::where('name', 'admin')->exists(),
            'premise: this test database has no role named `admin`, which is the installation '
            . 'state MARKET-002 describes.');

        $missing = ModuleSeedGuard::missingRoles('ProductReview');

        $this->assertSame(['admin'], $missing);
    }

    public function test_the_guard_refuses_naming_the_role_and_runs_no_seeder(): void
    {
        $before = Permission::where('module', 'ProductReview')->count();

        $refusal = ModuleSeedGuard::seed('ProductReview');

        $this->assertNotNull($refusal,
            'the guard let a seeder run that would call hasPermission() on a null role — the fatal '
            . 'MARKET-002 records.');

        $this->assertStringContainsString('admin', $refusal,
            'the refusal does not name the role that is missing, so an operator cannot act on it.');

        $this->assertSame($before, Permission::where('module', 'ProductReview')->count(),
            'the guard refused and the seeder ran anyway: rows were written for the module.');
    }

    /**
     * WITH THE ROLE PRESENT THE GUARD STOPS REFUSING FOR THAT REASON.
     *
     * It does not assert the seeder SUCCEEDS, and the distinction is the honest one: whether
     * `package:seed` can resolve a vendored seeder class at all depends on the module being loaded,
     * which under the suite needs an `add_on_managers` row (CLAUDE.md §1 — "no WorkDo module loads
     * in any test run unless the test inserts one"). What this case holds is the guard's own
     * decision: the role limb no longer fires.
     */
    public function test_with_the_role_present_the_guard_no_longer_refuses_for_a_missing_role(): void
    {
        Role::create(['name' => 'admin', 'created_by' => 0]);

        $this->assertSame([], ModuleSeedGuard::missingRoles('ProductReview'));

        $refusal = ModuleSeedGuard::seed('ProductReview');

        if ($refusal !== null) {
            $this->assertStringNotContainsString('expects the role', $refusal,
                'the role limb fired although the role exists: ' . $refusal);
        } else {
            $this->assertNull($refusal);
        }
    }

    /**
     * THE BACKSTOP: a seeder that throws for a reason the preflight cannot know becomes a refusal
     * and not a rendered stack trace.
     *
     * DRIVEN BY REPLACING THE COMMAND, and the first attempt is worth recording because it proved
     * nothing. Calling the guard with a module name that resolves to no package looked like it
     * would make `package:seed`'s own `$module->name` throw; measured, the command prints
     * *"Seeder for package X not found."* through `$this->error()` and **exits 0**, so the guard
     * returned null and `assertNotNull` failed against correct code. Worse, the sibling
     * no-leak case then passed VACUOUSLY on `(string) null`. So the throwing path is driven by
     * registering a `package:seed` closure that throws — the only way to exercise a catch whose
     * trigger lives in 38 vendored files this test may not edit — and the no-leak case uses the
     * same seam.
     */
    private function makePackageSeedThrow(): void
    {
        \Illuminate\Support\Facades\Artisan::command(
            'package:seed {packageName?}',
            function (): void {
                throw new \RuntimeException(
                    "SQLSTATE[23000]: Call to a member function hasPermission() on null in vendor/x"
                );
            }
        );
    }

    public function test_a_throwing_seeder_becomes_a_refusal_rather_than_a_fatal(): void
    {
        Role::create(['name' => 'admin', 'created_by' => 0]);
        $this->makePackageSeedThrow();

        $refusal = ModuleSeedGuard::seed('ProductReview');

        $this->assertNotNull($refusal,
            'a seeder failure escaped the guard. The whole point is that a re-enable cannot be '
            . 'fatal: a half-run seeder behind a 500 is the worst available outcome.');

        $this->assertStringContainsString('installer failed', $refusal);
    }

    /**
     * THE REFUSAL CARRIES NO EXCEPTION DETAIL, which is a deliberate limit rather than timidity: a
     * seeder's message can carry a SQL statement and column values, and this screen is reachable by
     * a permission-holder rather than only by the platform owner. The fixture's exception message
     * carries all four leaks on purpose, so a refusal that merely interpolated it would fail here.
     */
    public function test_the_refusal_does_not_leak_the_exception_text(): void
    {
        Role::create(['name' => 'admin', 'created_by' => 0]);
        $this->makePackageSeedThrow();

        $refusal = ModuleSeedGuard::seed('ProductReview');

        $this->assertNotNull($refusal, 'premise: the seam really made the seed fail, so there is '
            . 'a refusal whose text can be examined. A null here makes every assertion below '
            . 'vacuous, which is how the first version of this case passed.');

        foreach (['SQLSTATE', 'hasPermission', 'Call to a member function', 'vendor/'] as $leak) {
            $this->assertStringNotContainsString($leak, (string) $refusal,
                'the refusal shown on screen carries exception detail: ' . $refusal);
        }
    }

    /**
     * A NON-ZERO EXIT IS A FAILURE TOO. Measured: `package:seed` reports a missing seeder through
     * `$this->error()` and exits 0, so that shape cannot be detected at all — but a command that
     * DOES exit non-zero must not read as a successful seed.
     */
    public function test_a_non_zero_exit_is_a_refusal(): void
    {
        Role::create(['name' => 'admin', 'created_by' => 0]);

        \Illuminate\Support\Facades\Artisan::command(
            'package:seed {packageName?}',
            fn (): int => 1
        );

        $refusal = ModuleSeedGuard::seed('ProductReview');

        $this->assertNotNull($refusal,
            'a seeder that exited non-zero was treated as a successful seed.');
        $this->assertStringContainsString('installer failed', $refusal);
    }

    public function test_a_module_name_that_is_not_a_plain_name_is_refused_without_touching_the_filesystem(): void
    {
        foreach (['../../etc', 'Product Review', 'Product;Review', ''] as $name) {
            $refusal = ModuleSeedGuard::seed($name);

            $this->assertNotNull($refusal, "`{$name}` was accepted as a module name.");
            $this->assertStringContainsString('not one this platform recognises', $refusal,
                "`{$name}` reached a later limb instead of being refused as a name.");
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Every call site goes through it
    |--------------------------------------------------------------------------
    */

    /**
     * THE CONTROLLER HAS NO UNGUARDED `package:seed` LEFT, asserted on source with comments
     * stripped — `ModuleController`'s own docblocks quote the call, which is the census-reads-prose
     * trap in its smallest form.
     *
     * A BOUND WOULD NOT DO HERE. This is an absence claim about a specific expression in one file,
     * and `enable()` has FOUR branches that each call it: a guard on three of them is a fatal on
     * the fourth, so the assertion is "none, anywhere in this file".
     */
    public function test_the_controller_calls_package_seed_only_through_the_guard(): void
    {
        $code = $this->sourceWithoutComments(base_path('app/Http/Controllers/ModuleController.php'));

        $this->assertStringContainsString('ModuleSeedGuard::seed', $code,
            'premise: the controller references the guard at all, so the stripper did not empty the file.');

        $this->assertSame(0, preg_match_all("/Artisan::call\(\s*'package:seed/", $code), sprintf(
            'ModuleController calls `package:seed` directly in %d place(s). 38 of the 70 vendored '
            . 'packages have a seeder that is a fatal error without a particular role, so an '
            . 'unguarded call is a 500 on a re-enable.',
            preg_match_all("/Artisan::call\(\s*'package:seed/", $code)
        ));

        $this->assertSame(4, substr_count($code, 'ModuleSeedGuard::seed'),
            'the four seed sites in enable() must each go through the guard; a different number '
            . 'means a branch was added or one lost its guard.');
    }
}
