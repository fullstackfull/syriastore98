<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ComposerClassLoaderGuard;
use Tests\Support\TestDatabaseGuard;

abstract class TestCase extends BaseTestCase
{
    /**
     * The disk whose PRODUCTION root is the repository working tree.
     *
     * `config/filesystems.php`: `'theme' => ['driver' => 'local', 'root' => base_path('')]`. Every
     * upload the platform takes goes through it -- `Utility::upload_file()`,
     * `keyWiseUpload_file()`, `jsonUpload_file()`, helper.php's `multi_upload_file()` -- with a
     * `$path` their callers build as `uploads/<store id>`.
     */
    private const DISK_ROOTED_AT_THE_REPOSITORY = 'theme';

    /**
     * Set to true ONLY by a test whose subject reads or writes `base_path('uploads')` directly,
     * outside the `Storage` facade, so that the disk and the files have to be the same tree.
     *
     * Such a test owns the consequence: it must remove in `tearDown()` whatever it and the handler
     * it drives put there, pass or fail. The set of classes that declare it is ratcheted by
     * `Tests\Unit\Ci\TestUploadsStayOutOfTheWorkingTreeTest::test_the_set_of_classes_that_keep_the_real_theme_disk_is_declared()`,
     * so a new one is read rather than absorbed.
     *
     * ONE CLASS NEEDS IT, found by auditing every test that both carries a file and names
     * `base_path()` -- 26 classes by the search recorded in
     * `Tests\Unit\Ci\TestUploadsStayOutOfTheWorkingTreeTest`, and the whole set is RUN rather
     * than reasoned about. The other 25 are unaffected because the readers and deleters of a
     * stored upload -- `App\Services\StoredUpload`, `StoredPathPolicy` -- work on `base_path()` and
     * `File::`, with the `Storage` facade nowhere in their path, so faking the disk cannot make
     * them answer differently).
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

        /*
         * THE SUITE DOES NOT WRITE UPLOADS INTO THE CHECKOUT. Default-deny, for every test.
         *
         * MEASURED on a clean worktree, before this line existed:
         *
         *     php artisan test tests/Feature/Commerce/BackorderChoiceIsExplicitTest.php
         *     git status --porcelain
         *     ?? uploads/2/42_1796058860_cover.jpg          (six)
         *     ?? uploads/uploads/2/14_1796058861_one.jpg    (six)
         *
         * Twelve real JPEGs from thirteen tests, every run, and nothing in that file is wrong: the
         * `theme` disk's root IS the repository, so a product POST with an image writes into the
         * checkout by DEFAULT and a test had to opt out to avoid it. Four hand sweeps across
         * worktrees preceded anybody reading the mechanism, and `d55524d46` committed twelve of
         * them through a `git add -A` (443 tracked files became 455; fixed forward in `bcb23ad2e`).
         * A committed one fails the required CI job
         * `.github/scripts/guard-no-new-root-uploads.sh`, because a file that EXISTS under the
         * repository-root `uploads/` is served directly by the webserver with no application and no
         * authorisation -- P1-OWN-10, owner decision 11.
         *
         * WHY IN THE BASE CLASS AND NOT IN THE TESTS THAT UPLOAD. A list of "tests that upload" is
         * keyed on spelling, and CLAUDE.md records eight censuses that were short by the one
         * spelling nobody thought of; this one would have to cover `UploadedFile::fake()`, a real
         * `new UploadedFile`, a raw array, a route that fetches and resizes a remote image, and
         * whatever the next surface does. The root of a disk is not a per-test decision at all --
         * it is a property of the environment -- so it is set once, here, where no new test can
         * forget it.
         *
         * `Tests\Support\MakesKycFixtures` states the opposite preference for the `kyc` disk, and
         * it is right about that one: a test that ASSERTS ABOUT a disk's contents should show that
         * it faked it. This disk is not asserted about by the tests that soil it; they do not know
         * it exists.
         *
         * It is also idempotent with an explicit `Storage::fake('theme')` in a test's own setUp --
         * twenty classes have one and they keep working -- because the fake replaces the resolved
         * disk rather than mutating the configuration. `config/filesystems.php` IS NOT TOUCHED:
         * production still writes where it writes, which is P1-OWN-10's subject and the owner's
         * decision, not a side effect of cleaning the suite.
         */
        if (! $this->usesTheRealThemeDisk) {
            Storage::fake(self::DISK_ROOTED_AT_THE_REPOSITORY);
        }
    }
}
