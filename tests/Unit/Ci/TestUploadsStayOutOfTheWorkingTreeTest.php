<?php

namespace Tests\Unit\Ci;

use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * THE SUITE USED TO DEPOSIT REAL JPEGs INTO THE REPOSITORY, AT THE ONE PATH A CI GUARD REFUSES.
 * =================================================================================================
 *
 * WHAT WAS MEASURED, not reasoned about. On a clean worktree:
 *
 *     php artisan test tests/Feature/Commerce/BackorderChoiceIsExplicitTest.php
 *     git status --porcelain
 *     ?? uploads/2/42_1796058860_cover.jpg          (six of these)
 *     ?? uploads/uploads/2/14_1796058861_one.jpg    (six of these)
 *
 * Thirteen tests, twelve files, every run, from ONE test file. Swept by hand four times across
 * different worktrees before anybody looked at the mechanism.
 *
 * WHY IT IS NOT TIDINESS. `.github/scripts/guard-no-new-root-uploads.sh` -- a REQUIRED CI job,
 * P1-OWN-10 / OWNER DECISION 11 -- fails if one of these is committed, and it says why in its own
 * words: the tracked `.htaccess` rewrites `/uploads/...` to `public/uploads/...` only when the file
 * does NOT exist at the root, so a file that DOES exist there is served directly by the webserver
 * with no application and no authorisation. A commit of one is a new unauthenticated disclosure
 * path. It has already happened once -- `d55524d46` swept twelve of them in through `git add -A`,
 * taking the tracked set from 443 to 455; it was caught by another workstream reading the branch
 * history, not by the author, and fixed forward in `bcb23ad2e`.
 *
 * THE MECHANISM, which is one line of configuration and not a defect in any test.
 *
 *     config/filesystems.php   'theme' => ['driver' => 'local', 'root' => base_path('')]
 *
 * The `theme` disk's root IS THE REPOSITORY WORKING TREE. `Utility::upload_file()` and
 * `Utility::keyWiseUpload_file()` -- the two forms every product-image caller goes through -- write
 * with `Storage::disk('theme')->putFileAs($path, ...)` where `$path` is `uploads/<store id>`. So any
 * test that POSTs a product with a cover or gallery image writes a real file into the checkout, and
 * no fixture had to be wrong for that to happen. It is the default, and a test had to opt OUT of it.
 *
 * THE FIX IS DEFAULT-DENY, IN THE TEST HARNESS ONLY. `Tests\TestCase::setUp()` fakes the `theme`
 * disk for every test, so the redirect is a property of the environment rather than a list of test
 * classes that remembered. `config/filesystems.php` is NOT changed: production still writes where
 * it writes, which is P1-OWN-10's subject and the owner's to decide, and this file pins that so a
 * reader cannot mistake the test redirect for a product change.
 *
 * WHY A CENSUS OF TEST FILES WOULD NOT HAVE DONE. A list of "tests that upload" is keyed on
 * spelling -- `UploadedFile::fake()`, `new UploadedFile`, a raw array, a route that resizes an image
 * it fetched -- and CLAUDE.md records eight occasions where such a list was short by the one nobody
 * thought of. The question asked here is instead about the SAFE SET: every local-driver disk a test
 * can resolve, and whether its root can reach version-controlled ground. A disk added later is
 * unsafe BY DEFAULT and fails `test_no_local_disk_can_write_into_the_version_controlled_tree`.
 *
 * This file needs no database.
 */
class TestUploadsStayOutOfTheWorkingTreeTest extends TestCase
{
    use StripsSourceComments;

    /**
     * The one disk whose production root is the working tree, and the only one this harness
     * redirects. Named so the premise test below can state what it is pinning.
     */
    private const REDIRECTED_DISK = 'theme';

    /**
     * The probe path, removed from the REAL tree in tearDown whatever the case did.
     *
     * A guard against soiling the checkout must not soil the checkout when it fails. Without this,
     * every mutation run of `test_a_write_through_the_theme_disk_lands_outside_the_working_tree`
     * leaves `uploads/zz-theme-probe/probe.txt` behind -- a file under exactly the path a required
     * CI job refuses -- and the next `git add -A` is the accident this whole change is about.
     */
    private const PROBE_DIRECTORY = 'uploads/zz-theme-probe';

    protected function tearDown(): void
    {
        $probe = base_path(self::PROBE_DIRECTORY);

        if (is_dir($probe)) {
            @unlink($probe . DIRECTORY_SEPARATOR . 'probe.txt');
            @rmdir($probe);
        }

        parent::tearDown();
    }

    // ═════════════════════════════════════════════════════════ 1. THE PREMISE: THE HAZARD IS REAL

    /**
     * IF THIS FAILS, EVERY OTHER CASE HERE IS MEASURING NOTHING.
     *
     * The redirect below is only interesting because the configured root is the repository. Were
     * `config/filesystems.php` changed to point the `theme` disk somewhere else, the next case would
     * pass whether or not `Tests\TestCase` still redirected anything -- the vacuous-pass shape the
     * tenancy skill's §6 calls "the test cannot tell the two readings apart".
     *
     * It is also the statement that this change is test-only. Moving the production root is a
     * product change to where every merchant's media lands and to what `.htaccess` serves; that is
     * P1-OWN-10 and the owner's call, not a side effect of cleaning the suite.
     */
    #[Test]
    public function test_the_production_configuration_still_roots_the_theme_disk_at_the_repository(): void
    {
        $configured = config('filesystems.disks.' . self::REDIRECTED_DISK . '.root');

        $this->assertSame(
            $this->canonical(base_path('')),
            $this->canonical((string) $configured),
            'config/filesystems.php no longer roots the `' . self::REDIRECTED_DISK . '` disk at the '
            . 'repository. If that was deliberate it is a PRODUCT change -- it moves where every '
            . 'upload lands and what the webserver serves directly (P1-OWN-10, owner decision 11) '
            . '-- and the test redirect in Tests\\TestCase is then no longer what keeps the working '
            . 'tree clean, so re-derive these cases instead of re-pointing this assertion.'
        );
    }

    // ═══════════════════════════════════════════════════════════════ 2. THE REDIRECT, AND IT WRITES

    /**
     * The disk a test resolves is NOT the repository, and a write through it really happens.
     *
     * The liveness half matters as much as the absence half: "no file appeared in the working tree"
     * is also what a disk that refuses every write produces, and `theme` carries `throw => false`,
     * so a silently failing write would read exactly like a clean tree.
     */
    #[Test]
    public function test_a_write_through_the_theme_disk_lands_outside_the_working_tree(): void
    {
        $relative = self::PROBE_DIRECTORY . '/probe.txt';

        $this->assertFalse(
            file_exists(base_path($relative)),
            'premise: the probe path already exists in the working tree, so this case cannot tell '
            . 'a new file from an old one.'
        );

        $written = Storage::disk(self::REDIRECTED_DISK)->put($relative, 'ss-probe');

        $this->assertTrue(
            $written,
            'liveness: the write through the `' . self::REDIRECTED_DISK . '` disk FAILED, so '
            . '"nothing landed in the tree" would hold for the wrong reason. The disk carries '
            . '`throw => false`, which is exactly how a failing write looks like a clean tree.'
        );
        $this->assertSame(
            'ss-probe',
            Storage::disk(self::REDIRECTED_DISK)->get($relative),
            'liveness: the bytes are not readable back off the disk the uploader writes to.'
        );

        $this->assertFileDoesNotExist(
            base_path($relative),
            'A WRITE THROUGH THE `' . self::REDIRECTED_DISK . '` DISK LANDED IN THE REPOSITORY '
            . 'WORKING TREE. That is the defect this file exists for: the suite deposits real '
            . 'uploads under the repository-root `uploads/`, a `git add -A` commits them, and '
            . '.github/scripts/guard-no-new-root-uploads.sh then fails a required CI job because '
            . 'such a file is served by the webserver with no application and no authorisation. '
            . 'Restore the `Storage::fake()` of this disk in Tests\\TestCase::setUp().'
        );
    }

    // ════════════════════════════════════ 3. AND THE REDIRECT DOES NOT TRADE ONE COLLISION FOR ANOTHER

    /**
     * EVERY FAKED DISK ROOTS SOMEWHERE OF THIS PROCESS'S OWN.
     *
     * This matters because of what the fix above would otherwise cost. `Storage::fake()` roots at
     * `storage/framework/testing/disks/<disk>` and EMPTIES it on every call; CLAUDE.md §3 records
     * the measured consequence of two PHPUnit processes in one worktree sharing that path --
     * `PlatformUploaderTypeTest`'s `assertSame([], $this->stored())` failing exactly like a
     * regression (`GAP-314`). Faking a disk for EVERY test would have taken that collision from
     * "the twenty classes that fake something" to "all of them".
     *
     * So `tests/bootstrap.php` sets the framework's own `TEST_TOKEN`, which `Storage::fake()`
     * appends to the root with no `inParallel()` condition -- the mechanism
     * `php artisan test --parallel` uses for its workers. The sharing is removed rather than
     * widened. `Tests\Support\TestStorageIsolation` carries the derivation.
     */
    #[Test]
    public function test_a_faked_disk_roots_somewhere_of_this_processs_own(): void
    {
        $token = (string) ($_SERVER['TEST_TOKEN'] ?? '');

        $this->assertNotSame(
            '',
            $token,
            'NO TEST_TOKEN IS IN FORCE, so every PHPUnit process in this worktree fakes its disks at '
            . 'the same directory and `Storage::fake()` empties it out from under the others -- the '
            . 'collision CLAUDE.md §3 and GAP-314 record, where PlatformUploaderTypeTest failed '
            . 'exactly like a regression while green run alone. '
            . 'Tests\\Support\\TestStorageIsolation::isolateFakeDisksPerProcess(), called from '
            . 'tests/bootstrap.php, sets it.'
        );

        /*
         * WHOSE TOKEN IT IS DECIDES WHAT CAN BE ASSERTED ABOUT ITS SHAPE -- and the thing being
         * measured is not the shape, it is that THIS process's fake roots are its own. Under
         * `php artisan test --parallel` the runner sets a per-worker token of its own ('1', '2',
         * ...) and `TestStorageIsolation` deliberately leaves it alone, because the runner is the
         * authority on which worker this is. Asserting `pid<n>` unconditionally would fail on the
         * very mechanism this change defers to.
         */
        $ours = \Tests\Support\TestStorageIsolation::tokenWeSet();

        if ($ours !== null) {
            $this->assertSame(
                'pid' . getmypid(),
                $ours,
                'TestStorageIsolation set a token that does not identify this process, so two '
                . 'concurrent PHPUnit processes in this worktree could still collide.'
            );
            $this->assertSame($ours, $token, 'the token it set is not the one in force.');
        }

        $shared = $this->canonical(storage_path('framework/testing/disks/' . self::REDIRECTED_DISK));
        $mine = $this->canonical((string) Storage::disk(self::REDIRECTED_DISK)->path(''));

        $this->assertSame(
            $shared . '_test_' . $token,
            $mine,
            'the faked `' . self::REDIRECTED_DISK . '` disk does not carry the token in its root, so '
            . '`Storage::fake()` is no longer appending it and the roots are shared again.'
        );
        $this->assertNotSame(
            $shared,
            $mine,
            'THE FAKED DISK IS AT THE SHARED ROOT. A second `php artisan test` in this worktree '
            . 'would empty it mid-run.'
        );

        /*
         * AND THE ROOT IS REALLY WRITABLE AND REALLY SEPARATE. Without this the case above is
         * satisfied by a path string: a root that no adapter can create would still spell correctly.
         */
        Storage::disk(self::REDIRECTED_DISK)->put('zz-root-probe.txt', 'mine');

        $this->assertFileExists(
            $mine . DIRECTORY_SEPARATOR . 'zz-root-probe.txt',
            'liveness: the per-process root is a path this process cannot actually write into.'
        );
        $this->assertFileDoesNotExist(
            $shared . DIRECTORY_SEPARATOR . 'zz-root-probe.txt',
            'the write landed in the SHARED root after all, which is the collision this removes.'
        );
    }

    // ══════════════════════════════════════════════════ 4. THE SAFE SET, SO A NEW DISK IS CAUGHT

    /**
     * EVERY local-driver disk, asked about the one property that matters -- not a list of the
     * dangerous ones.
     *
     * A root is acceptable when it is outside the repository altogether, or inside `storage/`,
     * whose CONTENTS `.gitignore` excludes (`/storage/*` with `.gitkeep` re-admitted). Anything
     * else is version-controlled ground and fails. A disk added to `config/filesystems.php`
     * tomorrow is judged by this without anybody editing a list.
     *
     * Remote drivers (`s3`, `wasabi`) are skipped by DRIVER, read from the configuration rather
     * than by name, so a renamed bucket disk is not silently exempted; resolving them would also
     * need credentials this suite does not have.
     */
    #[Test]
    public function test_no_local_disk_can_write_into_the_version_controlled_tree(): void
    {
        $disks = (array) config('filesystems.disks');
        $local = array_keys(array_filter(
            $disks,
            static fn ($config): bool => is_array($config) && ($config['driver'] ?? null) === 'local'
        ));

        $this->assertNotEmpty(
            $local,
            'premise: no local-driver disk was found at all, so this census read nothing. '
            . 'config/filesystems.php has changed shape.'
        );
        $this->assertContains(
            self::REDIRECTED_DISK,
            $local,
            'premise: the `' . self::REDIRECTED_DISK . '` disk -- the one whose production root IS '
            . 'the working tree -- is not among the local disks, so this census cannot see the '
            . 'hazard it was written for.'
        );

        $tree = $this->canonical(base_path(''));
        $ignored = $this->canonical(base_path('storage'));
        $offenders = [];

        foreach ($local as $name) {
            $root = $this->canonical((string) Storage::disk($name)->path(''));

            if (! str_starts_with($root . DIRECTORY_SEPARATOR, $tree . DIRECTORY_SEPARATOR)) {
                continue;                                        // outside the repository entirely
            }

            if (str_starts_with($root . DIRECTORY_SEPARATOR, $ignored . DIRECTORY_SEPARATOR)) {
                continue;                        // under storage/, whose contents .gitignore drops
            }

            $offenders[$name] = $root;
        }

        $this->assertSame(
            [],
            $offenders,
            "A LOCAL DISK IS ROOTED IN THE VERSION-CONTROLLED WORKING TREE DURING TESTS, so anything "
            . "written through it shows up in `git status` and can be committed by a `git add -A`. "
            . "Offending roots: " . json_encode($offenders) . ". Either fake the disk for every test "
            . "in Tests\\TestCase::setUp(), as the `" . self::REDIRECTED_DISK . "` disk is, or root "
            . "it under storage/, whose contents .gitignore excludes."
        );
    }

    // ════════════════════════════════════════════ 5. THE OPT-OUT IS A DECLARATION, NOT A HABIT

    /**
     * WHICH TEST CLASSES KEEP THE REAL `theme` DISK, declared rather than counted after the fact.
     *
     * `Tests\TestCase::$usesTheRealThemeDisk` exists for a test whose own ASSERTION needs the disk
     * and the working tree to be one place -- not for a test that merely happens to upload.
     *
     * THE LIST HAS ONE ENTRY, and it is a measured result rather than a guess. Every test class
     * that both carries a file and names `base_path()` was read -- 26 by
     * `grep -rl 'UploadedFile\|->image(\|multi_upload\|->file(' tests/ --include=*Test.php`
     * intersected with `grep -l 'base_path('`, a figure that MOVES with the spelling of the
     * search, which is why the set is RUN and not merely counted -- of which exactly one
     * holds an assertion the fake would make VACUOUS. The other 21 are unaffected because the
     * readers and deleters of a stored upload -- `App\Services\StoredUpload`,
     * `App\Services\StoredPathPolicy` -- work on `base_path()` and `File::` with the `Storage`
     * facade nowhere in their path, so faking the disk cannot change what they answer; and
     * `Tests\Unit\Media\ImageVariantGenerationTest` fakes the disk itself and still writes real
     * files, because its subject resolves through `realpath(base_path(...))` and `gd`.
     *
     * A second entry is therefore surprising, and this case fails until somebody writes down why.
     *
     * Comments are stripped first: this docblock names the property.
     */
    #[Test]
    public function test_the_set_of_classes_that_keep_the_real_theme_disk_is_declared(): void
    {
        $declared = [
            /*
             * The one assertion in the suite that a faked `theme` disk would make vacuous.
             * `MerchantCategoryOwnershipTest::test_a_cross_store_update_with_an_image_unlinks_nothing_and_debits_nobody()`
             * reads `base_path('uploads/<store A id>')` to prove the REFUSED cross-store update did
             * not leave the attacker's image in their own media tree; faked, nothing ever appears
             * there and the assertion passes against the live defect. The class sweeps whatever the
             * handler wrote in `tearDown()` whatever the outcome, so it leaves nothing behind.
             */
            'tests/Feature/Security/MerchantCategoryOwnershipTest.php',
        ];

        $found = [];

        foreach ($this->testFiles() as $file) {
            $source = $this->sourceWithoutComments($file);

            if (preg_match('/usesTheRealThemeDisk\s*=\s*true/i', $source) === 1) {
                $found[] = str_replace(base_path('') . DIRECTORY_SEPARATOR, '', $file);
            }
        }

        sort($found);

        $this->assertSame(
            $declared,
            $found,
            'A TEST CLASS KEEPS THE REAL `' . self::REDIRECTED_DISK . '` DISK, whose root is the '
            . 'repository working tree, and this list does not say so. Every upload that class '
            . 'drives lands in the checkout and can be committed by a `git add -A`, which has '
            . 'happened once already (443 tracked files became 455). If the class genuinely needs '
            . 'the disk and the files to be one tree -- its subject resolving through base_path() '
            . 'rather than the Storage facade -- add it to $declared here with the reason, and make '
            . 'sure it removes what it writes in tearDown(). Found: ' . implode(', ', $found)
        );
    }

    // ══════════════════════════════════════ 6. THE CHOKEPOINT, SO A NEW BASE CLASS CANNOT BYPASS IT

    /**
     * The redirect lives in ONE place, so it has to be the only way in.
     *
     * `Tests\TestCase` is the single class extending the framework's testing base, and a class that
     * extended `Illuminate\Foundation\Testing\TestCase` itself would boot an application whose
     * `theme` disk root is the repository, with nothing to say so.
     *
     * MEASURED, by parsing the `extends` of every class under `tests/` and resolving it through the
     * file's own `use` statements, rather than by recollection -- an earlier draft of this docblock
     * said "713 through SecurityTestCase, 623 directly" and "three classes extend
     * `PHPUnit\Framework\TestCase`", and all three figures were wrong:
     *
     *     714  SecurityTestCase          -- itself a Tests\TestCase
     *     406  Tests\TestCase            -- directly
     *      15  PlanPaymentTestCase       -- itself a Tests\TestCase
     *     217  PHPUnit\Framework\TestCase
     *       1  BaseTestCase              -- tests/TestCase.php, the alias of the framework base
     *
     * So 1135 classes reach the redirect and 217 do not. THE 217 ARE HARMLESS, and that is checked
     * rather than assumed: not one of them names `Storage::`, `createApplication` or
     * `bootstrap/app.php`, so none boots an application or can resolve a disk -- the single hit for
     * that search is a sentence in a docblock. They read files off the filesystem directly.
     *
     * Comments are stripped before the search: this very docblock names the class it hunts for, and
     * CLAUDE.md records eight censuses satisfied or broken by prose about the thing they measure.
     */
    #[Test]
    public function test_only_the_project_base_class_extends_the_frameworks_testing_base(): void
    {
        $needle = 'Illuminate\\Foundation\\Testing\\TestCase';
        $found = [];

        foreach ($this->testFiles() as $file) {
            if (str_contains($this->sourceWithoutComments($file), $needle)) {
                $found[] = str_replace(base_path('') . DIRECTORY_SEPARATOR, '', $file);
            }
        }

        $this->assertSame(
            ['tests/TestCase.php'],
            $found,
            'A TEST FILE OTHER THAN tests/TestCase.php NAMES THE FRAMEWORK TESTING BASE CLASS. If a '
            . 'class extends it directly it boots an application whose `theme` disk root is the '
            . 'repository working tree, and every upload that test drives lands in the checkout -- '
            . 'the redirect in Tests\\TestCase::setUp() never runs for it. Extend Tests\\TestCase '
            . 'instead. Found: ' . implode(', ', $found)
        );
    }

    // ═══════════════════════════════════════════════════════════════════════════════════ helpers

    /** @return list<string> every PHP file under tests/ */
    private function testFiles(): array
    {
        $files = [];

        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('tests'), \FilesystemIterator::SKIP_DOTS)
        ) as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /**
     * An absolute path with `.`/`..` resolved, WITHOUT requiring the path to exist.
     *
     * `realpath()` answers false for a directory a lazy local adapter has not created yet, and
     * comparing false against a prefix would read as "outside the repository" -- the safe answer
     * for the unsafe case. So existence is used when it is there and the collapse is lexical
     * otherwise.
     */
    private function canonical(string $path): string
    {
        $resolved = realpath($path);

        if (is_string($resolved) && $resolved !== '') {
            return rtrim($resolved, DIRECTORY_SEPARATOR) ?: DIRECTORY_SEPARATOR;
        }

        $parts = [];

        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($parts);

                continue;
            }

            $parts[] = $segment;
        }

        return rtrim(DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts), DIRECTORY_SEPARATOR)
            ?: DIRECTORY_SEPARATOR;
    }
}
