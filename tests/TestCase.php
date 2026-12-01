<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ComposerClassLoaderGuard;
use Tests\Support\TestDatabaseGuard;

abstract class TestCase extends BaseTestCase
{
    /**
     * THE DISK WHOSE PRODUCTION ROOT IS THE REPOSITORY WORKING TREE.
     *
     * `config/filesystems.php`: `'theme' => ['driver' => 'local', 'root' => base_path('')]` --
     * read, not remembered. Every upload the platform takes goes through it, and the callers build
     * `$path` as `uploads/<store id>`, so an upload driven by a test landed in the REPOSITORY, beside
     * the 443 tracked merchant files owner Decision 11 protects.
     *
     * MEASURED on this branch before the fix, from a clean tree:
     *   `tests/Feature/Commerce/BackorderChoiceIsExplicitTest`          -> 12 artefacts
     *   `+ tests/Feature/Security/ProductShippingClassOwnershipTest`    -> 18 (six more)
     * in two shapes, which is two distinct call sites rather than one:
     *   `uploads/2/<id>_<ts>_cover.jpg`
     *   `uploads/uploads/2/<id>_<ts>_one.jpg`   <- the prefix really is doubled
     *
     * THE DOUBLED PREFIX IS NOT A NEW FINDING AND IS NOT FIXED HERE. `.gitignore:30-32` already
     * records the mechanism -- `Utility::upload_file()` and `keyWiseUpload_file()` prepend
     * `uploads/` to a `$dir` their callers already build as `uploads/<store id>` -- so it is
     * PRODUCTION upload behaviour that this change is forbidden from altering.
     *
     * AND THAT SAME FILE EXPLAINS WHY THE OWNER CHOSE THIS REMEDY OVER A `.gitignore` RULE.
     * `.gitignore` carries targeted rules for the DEV FIXTURE's store ids (`/uploads/1/`,
     * `/uploads/uploads/1/`, `/uploads/p3fixt/`, `/uploads/987321/`, `/uploads/987654/`) and states
     * in writing: *"THERE IS DELIBERATELY NO `/uploads/2/` RULE, and adding one would be a
     * defect"* -- store 2 is a REAL store id with 188 tracked files at `uploads/2/` and 84 at
     * `uploads/uploads/2/`. The artefacts measured above were at exactly those two paths, which is
     * why they were visible at all, and why ignoring them was never available as an answer.
     *
     * THE OWNER CHOSE THIS REMEDY OVER A `.gitignore` RULE, so a blanket ignore of `uploads/` is
     * not an acceptable substitute and would hide the next real one.
     */
    private const DISK_ROOTED_AT_THE_REPOSITORY = 'theme';

    /**
     * Set to true ONLY by a test whose subject reads or unlinks `base_path('uploads')` DIRECTLY,
     * outside the `Storage` facade, so the disk and the files must be the same tree.
     *
     * Such a class owns the consequence: it must remove whatever it and the handler it drives put
     * there. The set of classes declaring it is ratcheted by
     * `Tests\Unit\Ci\TestUploadsStayOutOfTheWorkingTreeTest`, so a new one gets read rather than
     * absorbed silently.
     *
     * WHY MOST TESTS DO NOT NEED IT: the readers and deleters of a stored upload
     * (`App\Services\StoredUpload`, `StoredPathPolicy`) work through `base_path()` and `File::`
     * with the `Storage` facade nowhere in their path, so faking the disk cannot change what they
     * answer -- only where a WRITE lands.
     */
    protected bool $usesTheRealThemeDisk = false;

    /**
     * DEFENCE IN DEPTH ONLY -- this is NOT the primary isolation control.
     *
     * The primary control is tests/bootstrap.php (Layer 0), which runs before the
     * framework and before any trait hook. This assertion runs AFTER parent::setUp(),
     * and parent::setUp() is where setUpTraits() invokes RefreshDatabase -> migrate:fresh.
     * So by the time this line executes, a destructive refresh has ALREADY happened.
     * It is kept because it costs nothing and because it also covers test classes that
     * do not use RefreshDatabase at all.
     *
     * Do NOT move the assertion above parent::setUp() (config() does not exist yet),
     * do NOT relocate it into afterApplicationCreated() (dispatched from inside
     * parent::setUp(), so late for the same reason), and do NOT declare a
     * refreshDatabase() override here: a method brought in by `use RefreshDatabase`
     * shadows one inherited from this parent, so such an override would never run in
     * any of the 8 classes that actually use the trait. Verified directly with PHP.
     *
     * See docs/development/phase-1/05-REGRESSION-TEST-PLAN.md §1.3.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $connection = config('database.default');

        TestDatabaseGuard::assertSqliteInMemory(
            $connection,
            config("database.connections.{$connection}.database")
        );

        // PROCESS-GLOBAL POLLUTION, CLEARED PER TEST. Composer's ClassLoader caches NEGATIVE
        // lookups, and `Workdo\` is not in composer.json -- a module's prefix is registered at
        // runtime by PackageServiceProvider::loadAddons(). So one test that asks class_exists()
        // for a module model before that call makes the class PERMANENTLY unresolvable for every
        // later test in the process, whatever addPsr4() they then run.
        //
        // MEASURED: `php artisan test tests/Feature/Tenancy tests/Feature/Security` reported
        // 5 failures that each file alone and the full Feature suite did not -- all five POSITIVE
        // controls, all five on HTTP 500 rather than 403, all five
        // `Class "Workdo\AuctionProduct\app\Models\AuctionProductSetting" not found`. 23 of the
        // 184 cached misses were `Workdo\`; clearing them took the request from 500 to 302.
        //
        // See Tests\Support\ComposerClassLoaderGuard for the full derivation. It changes no
        // production behaviour -- production registers every prefix at boot, before any
        // application code can ask -- and it weakens nothing: class_exists() still answers false
        // for a prefix nobody registered.
        //
        // The position relative to parent::setUp() does NOT matter, measured both ways: what this
        // clears is what the PREVIOUS test left behind, and this test's own boot re-primes nothing
        // because RefreshDatabase has rolled the add_on_managers rows back. It sits here only to
        // keep the isolation assertion above it first.
        ComposerClassLoaderGuard::forgetWorkdoMisses();

        // THE UPLOAD ISOLATION. `Storage::fake()` re-binds the disk to
        // `storage/framework/testing/disks/theme`, which is gitignored, so every write through
        // `Storage::disk('theme')` lands there instead of in the repository. Production behaviour is
        // untouched: nothing in `app/` changes, and the handlers still write through the same facade
        // to the same relative paths.
        //
        // AFTER parent::setUp() of necessity -- the container does not exist before it, and
        // `Storage::fake()` needs the container. That is safe here because the writes this guards
        // happen inside a test BODY, never during setUp.
        if (! $this->usesTheRealThemeDisk) {
            Storage::fake(self::DISK_ROOTED_AT_THE_REPOSITORY);
        }
    }
}
