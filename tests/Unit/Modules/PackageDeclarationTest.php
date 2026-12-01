<?php

namespace Tests\Unit\Modules;

use App\Support\Modules\PackageDeclaration;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * MARKET-002 — the review inputs, read from a package WITHOUT RUNNING IT.
 *
 * Every reader here is a static text read, which is the whole constraint: the facts a reviewer needs
 * are inside code that MARKET-004 forbids executing. `ModuleController::enable()` obtains the same
 * permission names by `Artisan::call('package:seed <Module>')`, which runs the package — that is the
 * thing this exists to avoid.
 *
 * TWO CASES READ A REAL VENDORED MODULE, so the recogniser is pinned against the shape all 70
 * actually use rather than against a fixture written to match it. The rest use fixtures, because the
 * interesting cases (a string version, a missing version, no seeder at all) do not occur among the
 * 70 and a test that could not reach them would be asserting nothing.
 */
class PackageDeclarationTest extends TestCase
{
    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = sys_get_temp_dir() . '/p6-market-decl-' . uniqid();
        mkdir($this->fixtures, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->fixtures);

        parent::tearDown();
    }

    private function rmrf(string $path): void
    {
        if (is_file($path) || is_link($path)) {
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

    private function package(string $name, ?array $manifest, ?string $seeder = null): string
    {
        $dir = $this->fixtures . '/' . $name;
        mkdir($dir . '/src/database/seeders', 0777, true);

        if ($manifest !== null) {
            file_put_contents($dir . '/module.json', json_encode($manifest));
        }

        if ($seeder !== null) {
            file_put_contents($dir . '/src/database/seeders/PermissionTableSeeder.php', $seeder);
        } else {
            $this->rmrf($dir . '/src/database/seeders');
        }

        return $dir;
    }

    /**
     * MARKET-002 — THE PERMISSION REVIEW INPUT REPORTED **ZERO** FOR TEN MODULES THAT DECLARE 59.
     * =============================================================================================
     *
     * `MARKET-002` is «مراجعات أمنية وتوافق وإصدارات وصلاحيات» — security, compatibility, versioning
     * and **permission** reviews — and `declaredPermissions()` is the permission input. Its docblock
     * claimed *"It recognises the shape all 70 vendored modules use (`$permissions = [ 'Manage X',
     * … ];` inside a `PermissionTableSeeder`)"*.
     *
     * **THAT CLAIM WAS FALSE, AND MEASURABLY SO.** The vendored tree uses **six** spellings for the
     * array that holds the names: `$permissions` (29 files), `$permission` (8), plus
     * `$superadminPermissions`, `$superadmin_permissions`, `$company_permissions` and
     * `$companyPermissiom` — the last a typo in the vendored source, which is exactly why a reader
     * keyed on a spelling cannot be complete. Measured over all 70 modules with a seeder:
     *
     *     names the reader reported     : 114
     *     names the seeders declare     : 173
     *     MISSED                        :  59, across 10 modules
     *
     * **AND IT MISSED THEM IN THE WORST POSSIBLE WAY.** Every one of those ten came back as `[]`,
     * not `null` — and this class's own contract makes `[]` mean *"a seeder was read and declared
     * nothing"*. So the review record stated that `Marketing` asks for **no permissions** when it
     * asks for 23, and `Helpdesk` likewise when it asks for 18. That is the same false reassurance
     * as the unreadable-seeder branch (`MARKET-004`'s third survivor, closed above): a reviewer is
     * told a package wants nothing, and approves it.
     *
     * **THE FIX IS KEYED ON THE UNION OF TWO QUESTIONS, NOT ON A LONGER LIST OF SPELLINGS.** CLAUDE
     * .md §3: a list of dangerous spellings is always short by the one nobody thought of, and a
     * sixth spelling with a typo in it is the proof. So a variable is a permission list when its
     * NAME looks like one **or** it is `foreach`ed with `Permission::` inside the loop — i.e. by
     * what it is called **or** by what it is used for. Measured, neither key alone suffices:
     * keyed only on the use, `Campaigns` and `GoogleAuthentication` drop out; keyed only on the
     * name, `Helpdesk` and `SidebarCustomization` do.
     */
    #[Test]
    public function test_a_seeder_that_names_its_permission_array_differently_is_still_read(): void
    {
        $marketing = PackageDeclaration::declaredPermissions(base_path('packages/workdo/Marketing'));

        $this->assertIsArray($marketing,
            'premise: `Marketing` has a readable seeder, so a null here is a different failure');

        $this->assertNotSame([], $marketing,
            '`Marketing` declares 23 permissions in a `$permission = [ … ];` array and the reader '
            . 'reported NONE. An empty list means "read and declared nothing" in this class\'s own '
            . 'contract, so the review record stated that this app asks for no permissions at all.');

        /* A NAME READ FROM THE SEEDER, NOT GUESSED. The first form of this assertion looked for
           `Manage Marketing`, which the module does not declare -- it declares `Manage Marketing
           Contact`. The reader found 23 names and the assertion failed on my invention rather than
           on the code, which is the same mistake this file keeps catching elsewhere. */
        $this->assertContains('Manage Marketing Contact', $marketing,
            'the names the reader found are not the ones the seeder declares');

        $this->assertCount(23, $marketing,
            '`Marketing` declares 23 distinct permission names across its `$permission` array; a '
            . 'different count means the vendored seeder changed and the figures in '
            . '`PackageDeclaration` and its census need re-measuring.');
    }

    /**
     * THE OTHER TWO SHAPES, so the fix is not a special case for one spelling.
     *
     * `Helpdesk` splits its names across `$superadminPermissions` and `$companyPermissiom` — the
     * second a typo in the vendored source — and `SidebarCustomization` across
     * `$superadmin_permissions` and `$company_permissions`. Neither is reachable by a reader keyed
     * on `$permission`/`$permissions`, and both are reachable by the use-keyed half.
     */
    #[Test]
    public function test_the_split_and_misspelled_permission_arrays_are_read_too(): void
    {
        $helpdesk = PackageDeclaration::declaredPermissions(base_path('packages/workdo/Helpdesk'));
        $sidebar = PackageDeclaration::declaredPermissions(base_path('packages/workdo/SidebarCustomization'));

        $this->assertNotSame([], $helpdesk,
            '`Helpdesk` declares 18 names across `$superadminPermissions` and `$companyPermissiom` '
            . '(a typo in the vendored source) and the reader reported none.');

        $this->assertNotSame([], $sidebar,
            '`SidebarCustomization` declares 4 across `$superadmin_permissions` and '
            . '`$company_permissions` and the reader reported none.');
    }

    /**
     * AND THE CONTRACT THE WIDENING MUST NOT BREAK: `null` still means NOTHING COULD BE READ, and a
     * seeder that genuinely declares nothing still answers `[]`.
     *
     * This is the distinction the whole review input rests on, and widening a reader is exactly the
     * change that could collapse it — if the union key started matching something in every file,
     * `[]` would stop being reachable and the reader could no longer say "declared nothing".
     */
    #[Test]
    public function test_the_widening_preserves_the_null_versus_empty_distinction(): void
    {
        $dir = $this->fixtures . '/QuietSeeder';
        mkdir($dir . '/src/database/seeders', 0777, true);

        file_put_contents($dir . '/src/database/seeders/PermissionTableSeeder.php', <<<'PHP'
            <?php
            class PermissionTableSeeder {
                public function run() {
                    $somethingElse = ['not', 'permissions'];
                    foreach ($somethingElse as $x) { Setting::create(['name' => $x]); }
                }
            }
            PHP);

        $this->assertSame([], PackageDeclaration::declaredPermissions($dir),
            'a seeder that declares no permissions must still answer `[]` -- read, declared '
            . 'nothing -- and the widened key must not read an unrelated array as a permission '
            . 'list.');

        $this->assertNull(
            PackageDeclaration::declaredPermissions($this->fixtures . '/NoSuchPackageAtAll'),
            'premise: null still means nothing could be read'
        );
    }

    /**
     * MARKET-004 — THE THIRD MUTATION SURVIVOR, AND IT IS NOT UNREACHABLE AFTER ALL.
     * =============================================================================================
     *
     * `PHASE-06-MARKETPLACE-FINDINGS.md` §7 records this requirement's third survivor as "one
     * unreachable branch in `PackageDeclaration::declaredPermissions()` (a seeder file that exists
     * but cannot be read)". **Measured: it IS reachable, and by the one thing an uploaded zip can
     * carry that nothing else here can.**
     *
     * WHAT DOES NOT REACH IT, measured rather than assumed, because the obvious two do not work:
     *
     *   - A DIRECTORY named `X.php`. `glob('*.php')` matches it, but on this platform
     *     `file_get_contents()` on a directory returns the empty STRING, not `false`, so the
     *     branch is skipped and the file reads as declaring nothing.
     *   - A file with its read bit cleared. The suite runs as **uid 0** (measured), and root
     *     ignores permission bits, so the read succeeds.
     *
     * WHAT DOES: a **broken symbolic link** named `*.php`. `glob()` matches it and
     * `file_get_contents()` returns `false`. And it is not a contrivance -- `ModuleController
     * ::install()` extracts an operator-supplied zip into `packages/workdo/<name>`, a zip can
     * carry a symlink, and this repository already treats that as a live concern
     * (`RecursiveDeleteDoesNotFollowSymlinksTest`). So the branch is on the real upload path.
     *
     * AND THE DISTINCTION IT PROTECTS IS THE ONE A REVIEWER DEPENDS ON. `declaredPermissions()`
     * returns `null` for "no seeder source could be read at all" and `[]` for "a seeder was read
     * and declared nothing". Without the `continue`, an unreadable seeder would set `$read = true`
     * -- `false` is not `=== false` after the guard goes -- and a package whose only seeder cannot
     * be read would report `[]`: *reviewed, declares no permissions*, which is the opposite of the
     * truth and exactly the kind of false reassurance `MARKET-002`'s review record must not carry.
     */
    #[Test]
    public function test_a_seeder_that_cannot_be_read_is_not_a_seeder_that_declared_nothing(): void
    {
        $dir = $this->fixtures . '/Unreadable';
        mkdir($dir . '/src/database/seeders', 0777, true);

        $link = $dir . '/src/database/seeders/PermissionTableSeeder.php';
        symlink($dir . '/no/such/target', $link);

        /* PREMISE, because the whole case rests on it and it is platform-dependent: `glob` sees
           the link and the read fails. Without this the assertions below would pass for a package
           with no seeder at all, which is a different branch. */
        $this->assertSame(
            [$link],
            glob($dir . '/src/database/seeders/*.php') ?: [],
            'premise: glob matches the broken link, so the reader really does try to read it.'
        );
        $this->assertFalse(@file_get_contents($link),
            'premise: the read returns false on this platform. If it returns "" instead, this '
            . 'case is measuring the wrong branch and the survivor is back.');

        $this->assertNull(PackageDeclaration::declaredPermissions($dir),
            'A package whose only seeder cannot be read must come back as `null` -- NOTHING COULD '
            . 'BE READ -- and never as `[]`, which a reviewer reads as "declares no permissions".');
    }

    /**
     * THE OTHER HALF OF THE SAME BRANCH: it CONTINUES rather than abandoning the package.
     *
     * `continue` and `return null` would both satisfy the case above on a one-seeder package. A
     * package with a readable seeder beside the unreadable one tells them apart, and the readable
     * one's names must still come back -- a review input that silently drops what it did manage to
     * read is worse than one that reports less.
     */
    #[Test]
    public function test_an_unreadable_seeder_does_not_hide_a_readable_one_beside_it(): void
    {
        $dir = $this->fixtures . '/Mixed';
        mkdir($dir . '/src/database/seeders', 0777, true);

        /* `A` sorts before `P`, so the unreadable one is reached FIRST: an implementation that
           abandoned the package on the first failure would return null here. */
        symlink($dir . '/no/such/target', $dir . '/src/database/seeders/ABrokenSeeder.php');

        file_put_contents($dir . '/src/database/seeders/PermissionTableSeeder.php', <<<'PHP'
            <?php
            class PermissionTableSeeder {
                public function run() {
                    $permissions = [ 'Manage Widget', 'Create Widget' ];
                }
            }
            PHP);

        $this->assertSame(
            ['Create Widget', 'Manage Widget'],
            PackageDeclaration::declaredPermissions($dir),
            'The unreadable seeder must be skipped, not fatal to the whole package: the names the '
            . 'readable seeder declares are what a reviewer has to be shown.'
        );
    }

    /**
     * THE SAME BRANCH IN `declaredRoleDependencies()`, which `ModuleSeedGuard` calls before
     * running `package:seed`. It carries the identical `if ($source === false) { continue; }`, and
     * there the consequence is sharper: a package whose seeder cannot be read would declare no
     * role dependency, so the guard's preflight would find nothing missing and let the seeder run.
     */
    #[Test]
    public function test_an_unreadable_seeder_declares_no_role_dependency_and_does_not_abort_the_read(): void
    {
        $dir = $this->fixtures . '/Roles';
        mkdir($dir . '/src/database/seeders', 0777, true);

        symlink($dir . '/no/such/target', $dir . '/src/database/seeders/ABrokenSeeder.php');

        file_put_contents($dir . '/src/database/seeders/PermissionTableSeeder.php', <<<'PHP'
            <?php
            class PermissionTableSeeder {
                public function run() {
                    $role = Role::where('name', 'super admin')->first();
                }
            }
            PHP);

        $this->assertSame(['super admin'], PackageDeclaration::declaredRoleDependencies($dir),
            'The readable seeder\'s role must still be found with an unreadable one sorted before '
            . 'it; otherwise ModuleSeedGuard\'s preflight silently covers less than it claims.');
    }

    /**
     * A NUMBER COMES BACK AS A LABEL. All 70 vendored manifests write `version` as a JSON NUMBER
     * (`"version":1.6`), so this is the real case, and the column is a string because
     * `module/index.blade.php` prints the value through `sprintf('%.1f')` -- a semantic version
     * would be rounded to nonsense by that view, and keeping the label verbatim costs nothing.
     */
    #[Test]
    public function test_a_numeric_version_is_read_as_its_label(): void
    {
        $dir = $this->package('Numeric', ['name' => 'Numeric', 'version' => 1.6]);

        $this->assertSame('1.6', PackageDeclaration::declaredVersion($dir));
    }

    #[Test]
    public function test_a_string_version_survives_verbatim(): void
    {
        $dir = $this->package('Semver', ['name' => 'Semver', 'version' => '2.0.1-beta']);

        $this->assertSame('2.0.1-beta', PackageDeclaration::declaredVersion($dir));
    }

    /**
     * NULL AND '1.0' ARE DIFFERENT ANSWERS. `App\Classes\Module::find()` substitutes `1.0` for a
     * missing version, which makes an undeclared version indistinguishable from a declared 1.0 on
     * the module screen. A reviewer must be able to tell them apart, so nothing is substituted here.
     */
    #[Test]
    public function test_a_missing_version_is_null_and_not_a_default(): void
    {
        $dir = $this->package('NoVersion', ['name' => 'NoVersion']);

        $this->assertNull(PackageDeclaration::declaredVersion($dir));
    }

    #[Test]
    public function test_a_package_with_no_manifest_declares_nothing(): void
    {
        $dir = $this->package('Bare', null);

        $this->assertSame([], PackageDeclaration::manifest($dir));
        $this->assertNull(PackageDeclaration::declaredVersion($dir));
        $this->assertSame([], PackageDeclaration::declaredDependencies($dir));
    }

    #[Test]
    public function test_dependencies_come_from_the_parent_module_list_and_are_deduplicated(): void
    {
        $dir = $this->package('Dep', [
            'name' => 'Dep',
            'parent_module' => ['Api', ' ProductReview ', 'Api', '', 123],
        ]);

        $this->assertSame(
            ['Api', 'ProductReview'],
            PackageDeclaration::declaredDependencies($dir),
            'Whitespace is trimmed, duplicates collapse, and a non-string entry is dropped rather than coerced.'
        );
    }

    #[Test]
    public function test_permission_names_are_read_out_of_the_seeder_source(): void
    {
        $dir = $this->package('Perms', ['name' => 'Perms'], <<<'SEEDER'
<?php
class PermissionTableSeeder
{
    public function run()
    {
        $module = 'Perms';
        $permissions  = [
            'Manage Perms',
            'Create Perms',
            'Delete Perms',
        ];
    }
}
SEEDER);

        $this->assertSame(
            ['Create Perms', 'Delete Perms', 'Manage Perms'],
            PackageDeclaration::declaredPermissions($dir),
            'Sorted, so a reviewer reads the same order every time.'
        );
    }

    /**
     * NULL MEANS "NOTHING COULD BE READ"; `[]` MEANS "A SEEDER WAS READ AND DECLARED NOTHING".
     * A reviewer must be able to tell those apart -- the first is a gap in the measurement, the
     * second is a fact about the package.
     */
    #[Test]
    public function test_no_seeder_at_all_is_null_rather_than_an_empty_list(): void
    {
        $dir = $this->package('NoSeeder', ['name' => 'NoSeeder']);

        $this->assertNull(PackageDeclaration::declaredPermissions($dir));
    }

    #[Test]
    public function test_a_seeder_that_declares_no_permissions_is_an_empty_list(): void
    {
        $dir = $this->package('Empty', ['name' => 'Empty'], "<?php\nclass PermissionTableSeeder { public function run() {} }\n");

        $this->assertSame([], PackageDeclaration::declaredPermissions($dir));
    }

    /**
     * THE RECOGNISER AGAINST A REAL VENDORED MODULE, so it is pinned to the shape that actually
     * ships rather than to a fixture written to match it.
     */
    #[Test]
    public function test_a_real_vendored_module_is_read_correctly(): void
    {
        $dir = base_path('packages/workdo/ProductReview');

        $this->assertDirectoryExists($dir, 'premise');
        $this->assertSame('1.6', PackageDeclaration::declaredVersion($dir));
        $this->assertSame([], PackageDeclaration::declaredDependencies($dir));
        $this->assertSame(
            ['Create Product Review', 'Delete Product Review', 'Edit Product Review', 'Manage Product Review'],
            PackageDeclaration::declaredPermissions($dir)
        );
    }

    /**
     * NO VENDORED MODULE DECLARES A DEPENDENCY, which is a MARKET-002 finding and not an aside.
     *
     * MEASURED over all 70 manifests: **zero** carry a non-empty `parent_module`. So
     * `ModuleController::Check_Parent_Module()` -- the ONLY compatibility check the platform has,
     * and the one that refuses to enable a module whose prerequisites are inactive -- never fires
     * for any module that ships. The dependency half of MARKET-002's "compatibility" is therefore
     * structurally present and untested by the product itself, which is why
     * `PackageDeclaration::declaredDependencies()` records the list at upload time: a third-party
     * package is the first one that could ever declare one.
     *
     * THIS IS A RATCHET, NOT A PROHIBITION. If an upstream module update introduces a
     * `parent_module`, this fails -- correctly, because the enable-time check becomes live for the
     * first time and somebody should look at it before it ships.
     */
    #[Test]
    public function test_no_vendored_module_declares_a_dependency_today(): void
    {
        $manifests = glob(base_path('packages/workdo/*/module.json')) ?: [];

        $this->assertGreaterThan(60, count($manifests), 'premise: the vendored catalogue is really being read.');

        $declaring = [];

        foreach ($manifests as $manifest) {
            if (PackageDeclaration::declaredDependencies(dirname($manifest)) !== []) {
                $declaring[] = basename(dirname($manifest));
            }
        }

        $this->assertSame(
            [],
            $declaring,
            'A vendored module now declares parent_module, so ModuleController::Check_Parent_Module() '
            . 'is live for the first time. Read it before this ships: it recurses, and its failure '
            . 'branch refuses the enable with the parent list in the message.'
        );
    }
}
