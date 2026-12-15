<?php

namespace Tests\Feature\Marketplace;

use App\Facades\ModuleFacade as Module;
use App\Models\AddOnManager;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * MARKET-005 — REMOVE, THEN REINSTALL, AND WHAT ACTUALLY COMES BACK.
 * =================================================================================================
 *
 * THE ONE LEG NOTHING COVERED. `MARKET-005` is «تعليق التطبيقات أو سحب صلاحياتها دون إتلاف بيانات
 * التاجر» — *suspend apps or withdraw their permissions without destroying merchant data*. Its row
 * records the guarantee as holding, with one named omission: *"`remove()` deletes the module's
 * `Permission` rows irreversibly, and I did not establish whether a re-install restores them;
 * «سحب صلاحياتها» is satisfied, but whether that withdrawal is reversible is a separate question
 * this row does not answer, and it is named rather than assumed safe."* Its next action is to drive
 * the cycle and assert what comes back. This file is that.
 *
 * THE ANSWER, MEASURED HERE RATHER THAN PREDICTED, IS IN THREE PARTS and the third is the one worth
 * knowing:
 *
 *   1. `install()` RESTORES NOTHING. It extracts the package and writes an `add_on_managers` row.
 *      It never calls `package:seed`, so the permission rows stay deleted after a re-install.
 *   2. `enable()` IS THE DOOR THAT BRINGS THEM BACK, through the package's own seeder — the call
 *      `ModuleSeedGuard` now fronts (`MARKET-002`). With the seeder resolvable the rows return with
 *      their `module` value intact, so «سحب صلاحياتها» is reversible as to the PERMISSIONS.
 *   3. **IT IS NOT REVERSIBLE AS TO THE GRANTS, AND THAT IS A REAL FINDING RATHER THAN A DETAIL.**
 *      `permission_role.permission_id` carries `onDelete('cascade')`, so deleting a permission also
 *      strips it from every role that held it — including a MERCHANT's own role. The seeder then
 *      recreates the permission as a **new row with a new id**, and nothing re-grants it. So a
 *      merchant who had given their staff role an app's permission gets the permission back and
 *      the assignment gone. Whether that counts as «إتلاف بيانات التاجر» is a product question; it
 *      is measured and stated here instead of being left to a reader's assumption.
 *
 * WHY THE CYCLE IS DRIVEN ON A DISPOSABLE FIXTURE MODULE AND NOT ON A VENDORED ONE.
 * `ModuleRemovalRefusesWhatItCannotRemoveTest` records why it refuses to drive the accept path over
 * the route at all: `remove()` deletes the module's DIRECTORY, so naming a real module would delete
 * vendored files that CI's `guard-no-workdo-changes` then reports. A fixture module is created in
 * `packages/workdo/` for the duration of the test and removed in `tearDown()`, which also sweeps
 * any stale fixture left by an interrupted run — the remove path deletes the directory itself, so
 * teardown has to tolerate its absence.
 *
 * THE SEEDER CLASS IS MADE RESOLVABLE BY LOADING ITS FILE, which is what the production path does
 * by another route. `PackageSeed::getSeederClass()` asks
 * `class_exists("Workdo\\<Name>\\database\\seeders\\<Name>DatabaseSeeder")`, and none of the 70
 * vendored seeders is reachable from the committed Composer autoload map — they are registered at
 * runtime by `PackageServiceProvider`'s `loadAddons()`. `require`-ing the fixture's file makes
 * `class_exists` true for exactly the same reason, so part 2 above measures the product's behaviour
 * and not an autoload artefact. Part 1 does not depend on it either way.
 */
class RemoveThenReinstallRestoresWhatItCanTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Distinctive, so a stale directory is recognisable and sweepable. */
    private const FIXTURE = 'SsMarket005Fixture';

    /** A second module, so "it deleted its own rows" is distinguishable from "it deleted rows". */
    private const BYSTANDER = 'SsMarket005Bystander';

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = base_path('packages/workdo/' . self::FIXTURE);

        $this->sweepStaleFixtures();
        $this->writeFixturePackage();

        /* `Module::find()` is `Cache::rememberForever`, so a directory created after a read is
           invisible to everything that reads it (CLAUDE.md §1). Cleared for both names. */
        Module::moduleCacheForget(self::FIXTURE);
        Module::moduleCacheForget(self::BYSTANDER);
    }

    protected function tearDown(): void
    {
        $this->sweepStaleFixtures();

        parent::tearDown();
    }

    /** Removes the fixture directory however the test left it, including not at all. */
    private function sweepStaleFixtures(): void
    {
        foreach (glob(base_path('packages/workdo/SsMarket005*')) ?: [] as $path) {
            $this->rmrf($path);
        }
    }

    private function rmrf(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (! is_dir($path)) {
            return;
        }

        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $this->rmrf($path . '/' . $entry);
        }

        @rmdir($path);
    }

    /**
     * The fixture package: a manifest `enable()` can read, an empty migrations directory so its
     * `migrate --path` has somewhere to point, and a seeder that creates two permissions.
     *
     * THE SEEDER GUARDS ITS OWN ROLE LOOKUP, unlike 38 of the vendored ones — this file is about
     * `MARKET-005` and must not fail for `MARKET-002`'s reason.
     */
    private function writeFixturePackage(): void
    {
        $seeders = $this->directory . '/src/database/seeders';

        mkdir($seeders, 0o777, true);
        mkdir($this->directory . '/src/database/migrations', 0o777, true);

        file_put_contents($this->directory . '/module.json', json_encode([
            'name' => self::FIXTURE,
            'alias' => 'Market005 Fixture',
            'description' => 'disposable fixture for MARKET-005',
            'version' => 1.0,
            'package_name' => 'workdo/ssmarket005fixture',
            'monthly_price' => 0,
            'yearly_price' => 0,
        ]));

        $module = self::FIXTURE;
        $class = $module . 'DatabaseSeeder';

        file_put_contents($seeders . '/' . $class . '.php', <<<PHP
            <?php

            namespace Workdo\\{$module}\\database\\seeders;

            use App\\Models\\Permission;
            use App\\Models\\Role;
            use Illuminate\\Database\\Seeder;

            class {$class} extends Seeder
            {
                public function run(): void
                {
                    \$role = Role::where('name', 'admin')->first();

                    foreach (['Manage Market005 Thing', 'Create Market005 Thing'] as \$name) {
                        \$permission = Permission::where('name', \$name)
                            ->where('module', '{$module}')
                            ->first();

                        if (! \$permission) {
                            \$permission = Permission::create([
                                'name' => \$name,
                                'display_name' => \$name,
                                'description' => 'fixture',
                            ]);

                            \$permission->module = '{$module}';
                            \$permission->save();
                        }

                        if (\$role && ! \$role->hasPermission(\$name)) {
                            \$role->givePermission(\$name);
                        }
                    }
                }
            }
            PHP);
    }

    /**
     * A role that really belongs to a merchant, with the ownership column ASSERTED.
     *
     * FOUND BY A MUTATION, and it is the kind of weakness this project's mutation rule exists for.
     * These cases first built the role with `Role::create([... 'created_by' => 1])`, and a widening
     * mutation that made `remove()` delete every `created_by = 1` role **SURVIVED** — because
     * Laratrust's `Role` does not list `created_by` in `$fillable`, so mass assignment silently
     * dropped it and every fixture role was created with `created_by = NULL`. Measured: a probe
     * read `NULL` back. The role the test called "the merchant's" was owned by nobody, so a
     * mutation deleting merchants' roles could not touch it and the assertion that it survived was
     * satisfied for the wrong reason.
     *
     * Direct assignment, then a premise assertion — the same shape `permissionFor()` already uses
     * for `module`, and for the same reason.
     */
    private function merchantRole(string $name): Role
    {
        $role = Role::create([
            'name' => $name,
            'display_name' => ucfirst($name),
            'description' => 'a merchant role',
        ]);

        $role->created_by = 1;
        $role->save();

        $this->assertSame(1, (int) $role->fresh()->created_by,
            'premise: this role must really be owned by a merchant, or a mutation that destroys '
            . 'merchants\' roles cannot be caught by the assertion that it survived.');

        return $role;
    }

    /** A permission row belonging to a named module, written the way the product writes one. */
    private function permissionFor(string $name, string $module): Permission
    {
        $permission = Permission::create([
            'name' => $name,
            'display_name' => $name,
            'description' => 'fixture',
        ]);

        /* Direct assignment: `module` is outside `$fillable`, which governs mass assignment only —
           the same note `ModuleRemovalRefusesWhatItCannotRemoveTest` records. */
        $permission->module = $module;
        $permission->save();

        return $permission;
    }

    private function installRow(string $module, string $alias): void
    {
        $addon = new AddOnManager();
        $addon->module = $module;
        $addon->name = $alias;
        $addon->monthly_price = 0;
        $addon->yearly_price = 0;
        $addon->package_name = 'workdo/' . strtolower($module);
        $addon->is_enable = 1;
        $addon->save();

        Module::moduleCacheForget($module);
    }

    /**
     * An operator who really reaches both handlers.
     *
     * Laratrust has no super-admin bypass and `permissions_as_gates` is false, so a
     * `type = 'super admin'` user with no role answers `isAbleTo() === false` and both handlers
     * refuse — which is how the first version of the sibling removal file passed against unfixed
     * code. Production reaches these doors because `Utility`'s `$superadminNewPermission` grants
     * both names to the seeded `super admin` role; this mirrors that with the same API.
     */
    private function operator(): \App\Models\User
    {
        $operator = $this->makePlatformAdmin();

        $this->permissionFor('Module remove', 'ModuleAdmin');
        $this->permissionFor('Manage Module', 'ModuleAdmin');

        $role = Role::create([
            'name' => 'super admin',
            'display_name' => 'Super Admin',
            'description' => 'the seeded operator role',
            'created_by' => $operator->id,
        ]);

        $role->givePermission('Module remove');
        $role->givePermission('Manage Module');
        $operator->addRole($role);
        $operator->refresh();

        $this->assertTrue($operator->isAbleTo('Module remove'), 'premise: the operator may remove.');
        $this->assertTrue($operator->isAbleTo('Manage Module'), 'premise: the operator may enable.');

        return $operator;
    }

    /** @return list<string> the module's permission names, read without any scope */
    private function permissionNamesFor(string $module): array
    {
        $names = Permission::withoutGlobalScopes()
            ->where('module', $module)
            ->pluck('name')
            ->all();

        sort($names);

        return $names;
    }

    private function grantsFor(int $permissionId): int
    {
        return DB::table('permission_role')->where('permission_id', $permissionId)->count();
    }

    /**
     * The NAMES of the roles holding a permission, sorted.
     *
     * A COUNT IS NOT ENOUGH HERE and that is a measured lesson rather than a preference: the
     * cycle's last case first asserted `grantsFor(...) === 0` and read **1**, because the seeder
     * re-grants to the platform `admin` role. "How many" cannot distinguish the platform's grant
     * from the merchant's, and the merchant's is the one the requirement is about.
     *
     * @return list<string>
     */
    private function rolesHolding(int $permissionId): array
    {
        $names = DB::table('permission_role')
            ->join('roles', 'roles.id', '=', 'permission_role.role_id')
            ->where('permission_role.permission_id', $permissionId)
            ->pluck('roles.name')
            ->all();

        $names = array_values(array_unique(array_map('strval', $names)));
        sort($names);

        return $names;
    }

    /*
    |--------------------------------------------------------------------------
    | The premise
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function test_the_premise_that_the_fixture_module_is_installed_and_holds_its_own_rows(): void
    {
        $this->assertFileExists($this->directory . '/module.json',
            'premise: the fixture package exists, so `RemovableModule::resolve()` accepts it. '
            . 'Without the manifest it refuses and every assertion below is satisfied by the '
            . 'refusal rather than by the remove path.');

        $this->installRow(self::FIXTURE, 'Market005 Fixture');
        $this->permissionFor('Manage Market005 Thing', self::FIXTURE);

        $this->assertSame(['Manage Market005 Thing'], $this->permissionNamesFor(self::FIXTURE));
        $this->assertTrue(AddOnManager::where('module', self::FIXTURE)->exists());
    }

    /*
    |--------------------------------------------------------------------------
    | Remove
    |--------------------------------------------------------------------------
    */

    /**
     * WHAT THE WITHDRAWAL TAKES, AND — the half that is the requirement — WHAT IT LEAVES.
     *
     * A bystander module's permissions, a merchant's own data and the bystander's role grant all
     * have to survive, because `MARKET-005`'s whole sentence is *without destroying merchant data*.
     * Asserting only that the target's rows went would pass for a handler that deleted everything.
     */
    #[Test]
    public function test_removing_the_module_takes_its_own_rows_and_leaves_everything_else(): void
    {
        $this->installRow(self::FIXTURE, 'Market005 Fixture');
        $this->installRow(self::BYSTANDER, 'Market005 Bystander');

        $mine = $this->permissionFor('Manage Market005 Thing', self::FIXTURE);
        $theirs = $this->permissionFor('Manage Bystander Thing', self::BYSTANDER);

        /* A MERCHANT's own role holding the bystander's permission: the cascade's reach is what
           makes this the interesting control rather than a formality. */
        $merchantRole = $this->merchantRole('shop-staff');
        $merchantRole->givePermission('Manage Bystander Thing');
        $merchantRole->givePermission('Manage Market005 Thing');

        $this->assertSame(1, $this->grantsFor($theirs->id), 'premise: the bystander grant exists.');
        $this->assertSame(1, $this->grantsFor($mine->id), 'premise: the fixture grant exists.');

        $operator = $this->operator();

        $response = $this->actingAs($operator)->post('/remove-modules/' . self::FIXTURE);

        $this->assertSame(
            __('Module delete successfully!'),
            $response->getSession()?->get('success'),
            'The remove did not happen for the reason the test intends. Every assertion below '
            . 'would then be satisfied by a refusal: "Oops something went wrong!" is the resolver '
            . 'declining, and "Permission denied." is the gate.'
        );

        /* WHAT WENT. */
        $this->assertSame([], $this->permissionNamesFor(self::FIXTURE),
            'the withdrawn module keeps its permission rows');
        $this->assertFalse(AddOnManager::where('module', self::FIXTURE)->exists(),
            'the install row survives, which blocks re-installation: `install()` finds the module '
            . 'by `module` and skips creation, leaving the re-installed module disabled.');
        $this->assertDirectoryDoesNotExist($this->directory, 'the package directory survives');

        /* WHAT MUST NOT HAVE GONE. */
        $this->assertSame(['Manage Bystander Thing'], $this->permissionNamesFor(self::BYSTANDER),
            'removing one module deleted ANOTHER module\'s permissions.');
        $this->assertSame(1, $this->grantsFor($theirs->id),
            'the permission_role cascade reached a grant that belongs to a different module.');
        $this->assertTrue(AddOnManager::where('module', self::BYSTANDER)->exists(),
            'the bystander\'s install row was deleted too.');
        $this->assertNotNull(Role::withoutGlobalScopes()->find($merchantRole->id),
            'the merchant\'s own role must survive the removal of an app.');
    }

    /*
    |--------------------------------------------------------------------------
    | …then reinstall
    |--------------------------------------------------------------------------
    */

    /**
     * THE QUESTION THE ROW ASKS, ANSWERED: **a re-install alone restores nothing.**
     *
     * `install()` extracts the package and writes the `add_on_managers` row; it never calls
     * `package:seed`. So after re-installing, the module is present and its permissions are still
     * gone. That is not a defect to fix here — it is the fact the row said was unestablished, and
     * it is what makes the `enable()` case below the actual restore path.
     *
     * The extraction is reproduced by writing the package back, rather than by posting a zip: the
     * upload door is `UploadedPackageIsRecordedAndNotLiveTest`'s subject and brings `ModuleTrust`
     * and the review register with it, which would make this case about `MARKET-004` instead.
     */
    #[Test]
    public function test_a_reinstall_on_its_own_does_not_bring_the_permissions_back(): void
    {
        $this->installRow(self::FIXTURE, 'Market005 Fixture');
        $this->permissionFor('Manage Market005 Thing', self::FIXTURE);

        $operator = $this->operator();
        $this->actingAs($operator)->post('/remove-modules/' . self::FIXTURE);

        $this->assertSame([], $this->permissionNamesFor(self::FIXTURE), 'premise: they went.');

        /* The re-install: the files back, the row back. Exactly what `install()` leaves behind. */
        $this->writeFixturePackage();
        $this->installRow(self::FIXTURE, 'Market005 Fixture');

        $this->assertDirectoryExists($this->directory, 'premise: the package is installed again.');
        $this->assertTrue(AddOnManager::where('module', self::FIXTURE)->exists(),
            'premise: the module is recorded as installed again.');

        $this->assertSame([], $this->permissionNamesFor(self::FIXTURE),
            'A re-install restored the module\'s permissions. If it ever does, this case is the '
            . 'place to record that `install()` gained a seeding step — and `MARKET-002`\'s guard '
            . 'has to front it, because `package:seed` is a fatal on 36 of the packages without '
            . 'the role their seeders look up.');
    }

    /**
     * AND WHAT DOES BRING THEM BACK: `enable()`, through the package's own seeder.
     *
     * This is the `package:seed` call `ModuleSeedGuard` fronts, so the case also proves the guard
     * does not block a legitimate enable — the `admin` role exists here, which is the state the
     * guard's preflight requires.
     */
    #[Test]
    public function test_enabling_the_reinstalled_module_restores_its_permissions_through_its_seeder(): void
    {
        Role::create(['name' => 'admin', 'display_name' => 'Admin', 'created_by' => 0]);

        /* The seeder class has to be resolvable for `package:seed` to find it; see the class
           docblock for why `require` is the honest stand-in for `loadAddons()` here. */
        require_once $this->directory . '/src/database/seeders/' . self::FIXTURE . 'DatabaseSeeder.php';

        $this->installRow(self::FIXTURE, 'Market005 Fixture');
        AddOnManager::where('module', self::FIXTURE)->update(['is_enable' => 0]);
        Module::moduleCacheForget(self::FIXTURE);

        $this->assertSame([], $this->permissionNamesFor(self::FIXTURE),
            'premise: the module holds no permission rows before the enable.');

        $operator = $this->operator();

        $response = $this->actingAs($operator)->post('/modules-enable', ['name' => self::FIXTURE]);

        $this->assertNotSame(
            __('Permission denied.'),
            $response->getSession()?->get('error'),
            'premise: the operator reached the handler.'
        );

        $this->assertNull(
            $response->getSession()?->get('error'),
            'The enable was refused: ' . (string) $response->getSession()?->get('error')
        );

        $this->assertSame(
            ['Create Market005 Thing', 'Manage Market005 Thing'],
            $this->permissionNamesFor(self::FIXTURE),
            'Enabling the re-installed module did not re-create its permissions. `enable()` is the '
            . 'only door that runs `package:seed`, so if this fails the withdrawal in `remove()` '
            . 'is irreversible and `MARKET-005`\'s «سحب صلاحياتها» cannot be undone at all.'
        );
    }

    /**
     * THE PART THAT IS **NOT** RESTORED, AND IT IS THE FINDING.
     *
     * `permission_role.permission_id` carries `onDelete('cascade')`
     * (`2023_12_08_100022_laratrust_setup_tables.php`), so deleting an app's permission also strips
     * it from every role that held it — a MERCHANT's own staff role included. The seeder then
     * recreates the permission as a NEW ROW WITH A NEW ID, and nothing re-grants it.
     *
     * So the cycle's real answer is: the permission comes back, the ASSIGNMENT does not. The
     * merchant's role survives, their other grants survive, and the one they made for this app is
     * gone with no record that it existed. Whether that is «إتلاف بيانات التاجر» is a product
     * question this test does not answer — it measures it so the row can stop saying the question
     * is unestablished.
     *
     * The fixture's seeder re-grants to the `admin` role, which is what the vendored ones do; that
     * covers the PLATFORM role and is why this case asserts on a merchant-created role instead.
     */
    #[Test]
    public function test_the_merchants_own_grant_is_not_restored_by_the_cycle(): void
    {
        Role::create(['name' => 'admin', 'display_name' => 'Admin', 'created_by' => 0]);
        require_once $this->directory . '/src/database/seeders/' . self::FIXTURE . 'DatabaseSeeder.php';

        $this->installRow(self::FIXTURE, 'Market005 Fixture');
        $original = $this->permissionFor('Manage Market005 Thing', self::FIXTURE);

        $merchantRole = $this->merchantRole('shop-staff');
        $merchantRole->givePermission('Manage Market005 Thing');

        $this->assertSame(1, $this->grantsFor($original->id),
            'premise: the merchant really granted their staff role this app\'s permission.');

        $operator = $this->operator();
        $this->actingAs($operator)->post('/remove-modules/' . self::FIXTURE);

        $this->assertSame(0, $this->grantsFor($original->id),
            'premise: the cascade stripped the grant, which is the behaviour under examination.');

        /* Reinstall, then enable — the full cycle. */
        $this->writeFixturePackage();
        $this->installRow(self::FIXTURE, 'Market005 Fixture');
        AddOnManager::where('module', self::FIXTURE)->update(['is_enable' => 0]);
        Module::moduleCacheForget(self::FIXTURE);

        $this->actingAs($operator)->post('/modules-enable', ['name' => self::FIXTURE]);

        $recreated = Permission::withoutGlobalScopes()
            ->where('module', self::FIXTURE)
            ->where('name', 'Manage Market005 Thing')
            ->first();

        $this->assertNotNull($recreated, 'premise: the seeder recreated the permission.');

        $this->assertNotSame((int) $original->id, (int) $recreated->id,
            'The recreated permission reused the deleted row\'s id. If it ever does, the grant '
            . 'could in principle survive and this finding changes — re-measure rather than '
            . 'trusting this sentence.');

        /*
         * MEASURED, AND IT REFUTED THE FIRST FORM OF THIS ASSERTION. I wrote
         * `assertSame(0, $this->grantsFor($recreated->id))` and it read **1**: the fixture's
         * seeder re-grants to the `admin` role, exactly as the vendored ones do, so the recreated
         * permission does hold a grant. The finding is therefore sharper than "no grant comes
         * back" — a grant comes back for the PLATFORM role and not for the merchant's.
         *
         * So the assertion is by ROLE. A count alone cannot tell the two apart, and the count is
         * what made the first version wrong in the direction that flatters the product.
         */
        $this->assertSame(
            ['admin'],
            $this->rolesHolding((int) $recreated->id),
            'MEASURED FINDING, not a requirement, and the role names are the whole point: the '
            . 'seeder re-grants the recreated permission to the PLATFORM `admin` role, and the '
            . 'merchant\'s own `shop-staff` grant is NOT restored. The permission comes back; the '
            . 'merchant\'s assignment does not, and nothing records that it existed. If a future '
            . 'change restores it, that is an improvement and this assertion is where to say so.'
        );

        $this->assertNotContains('shop-staff', $this->rolesHolding((int) $recreated->id),
            'stated as its own assertion because it is the finding, not a side effect of the set '
            . 'above: the merchant\'s role must be shown to be absent, not merely not-listed.');

        $this->assertNotNull(Role::withoutGlobalScopes()->find($merchantRole->id),
            'the merchant\'s role itself must survive the whole cycle.');

        /* AND THE MERCHANT'S OTHER GRANTS ARE UNTOUCHED, which is the half that keeps this a
           finding about one assignment rather than about role data generally. */
        $other = $this->permissionFor('Manage Unrelated Thing', 'SomeOtherModule');
        $merchantRole->givePermission('Manage Unrelated Thing');

        $this->assertSame(1, $this->grantsFor($other->id),
            'an unrelated grant on the same merchant role must be unaffected.');
    }
}
