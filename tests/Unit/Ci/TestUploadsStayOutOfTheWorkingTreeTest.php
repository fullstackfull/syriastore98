<?php

namespace Tests\Unit\Ci;

use Illuminate\Support\Facades\Storage;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\StripsSourceComments;
use Tests\Support\TestStorageIsolation;
use Tests\TestCase;

/**
 * THE SUITE MUST NOT WRITE GENERATED UPLOADS INTO THE REPOSITORY.
 * =================================================================================================
 *
 * WHAT WAS HAPPENING, measured on this branch from a clean tree before the fix:
 *
 *   `tests/Feature/Commerce/BackorderChoiceIsExplicitTest`        ->  12 artefacts
 *   `+ tests/Feature/Security/ProductShippingClassOwnershipTest`  ->  18 (six more)
 *
 * in two shapes, which is two distinct call sites and not one:
 *
 *   `uploads/2/<id>_<ts>_cover.jpg`
 *   `uploads/uploads/2/<id>_<ts>_one.jpg`      <- the prefix really is doubled
 *
 * They landed beside the **443 tracked merchant files** owner Decision 11 protects, which is why
 * this matters beyond tidiness: a `git add -A` in that state commits them, and a careless `git
 * clean` removes merchant files. The money workstream's own history carries a commit titled
 * *"Remove the 12 upload artefacts my own GAP-390 commit committed"* -- it has already happened.
 *
 * THE OWNER CHOSE THIS REMEDY OVER A `.gitignore` RULE. So a blanket ignore of `uploads/` is not an
 * acceptable alternative here and would hide the next real one.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THE FIX IS, AND WHY IT CANNOT CHANGE PRODUCTION BEHAVIOUR
 * -------------------------------------------------------------------------------------------------
 *
 * `Tests\TestCase::setUp()` calls `Storage::fake('theme')`. The `theme` disk is the one whose
 * PRODUCTION root is the repository (`config/filesystems.php`: `'root' => base_path('')`), and every
 * platform upload writes through it. Faking it re-roots those writes to
 * `storage/framework/testing/disks/theme`, which is gitignored.
 *
 * NOTHING IN `app/` CHANGED. The handlers still call the same facade with the same relative paths;
 * only the disk's ROOT differs, and only inside a test process. That is the whole reason this
 * remedy is safe, and it is asserted below rather than asserted in prose.
 */
class TestUploadsStayOutOfTheWorkingTreeTest extends TestCase
{
    use StripsSourceComments;

    /**
     * THE PROBE DIRECTORY, SWEPT IN `tearDown()` WHATEVER THE CASE DID.
     *
     * A GUARD AGAINST SOILING THE CHECKOUT MUST NOT SOIL THE CHECKOUT WHEN IT FIRES, and this file
     * did. MEASURED 2026-12-01 while recovering the unintegrated half of this change: the mutation
     * run that removes `Storage::fake()` from `Tests\TestCase::setUp()` left
     *
     *     ?? uploads/__ratchet__/af9c28157fcb.txt
     *
     * behind -- a file under exactly the path `.github/scripts/guard-no-new-root-uploads.sh`
     * refuses, written by the case BELOW that exists to stop such files appearing. Nothing removed
     * it: the write goes through the disk, so on the unfaked disk it lands in the working tree and
     * `tearDown()` had nothing to sweep it with. The next `git add -A` is the accident this whole
     * change is about, which is how 443 tracked files became 455 once already.
     *
     * So the probe path is FIXED rather than random-per-run, and removed here pass or fail.
     */
    private const PROBE_DIRECTORY = 'uploads/__ratchet__';

    protected function tearDown(): void
    {
        /*
         * The REAL tree, not the disk: the whole point is the case where the redirect is gone and
         * the write landed in the checkout. On a working redirect this directory never exists here
         * and the sweep is a no-op.
         */
        $probe = base_path(self::PROBE_DIRECTORY);

        if (is_dir($probe)) {
            foreach (glob($probe . DIRECTORY_SEPARATOR . '*') ?: [] as $leftover) {
                @unlink($leftover);
            }

            @rmdir($probe);
        }

        parent::tearDown();
    }

    /**
     * The classes that opt OUT, by declaring `$usesTheRealThemeDisk = true`.
     *
     * **THE FIRST ENTRY WAS MEASURED BY MUTATION RATHER THAN BY RUNNING THE SUITE.** The second one
     * (2026-12-22) asserts that a refused product's pictures are deleted again. The deleter works on
     * the repository itself, so on the fake disk it finds nothing and no such claim can be made.
     *
     * THIS LIST SAID `[]` UNTIL 2026-12-01, on the evidence that "623 tests passed and the working
     * tree stayed clean". That is a FALSE READING of a real run, and the correction is worth
     * keeping here because the shape recurs: *the suite still passing* is a different question from
     * *whether an assertion can still fail*. `CLAUDE.md` §3 lists it as one of the four ways a test
     * passes for the wrong reason.
     *
     * WHAT SEPARATED THEM. One mutation in `CategoryController::update()` -- an unconditional
     * `Utility::upload_file(...)` inserted immediately ABOVE the ownership guard, which is the
     * "guard placed too late" shape the assertion exists to catch -- driven twice against
     * `MerchantCategoryOwnershipTest::test_a_cross_store_update_with_an_image_unlinks_nothing_and_debits_nobody`
     * with nothing else changed:
     *
     *     fake disk (the harness default)   -> 1 passed, 6 assertions  <- THE DEFECT IS INVISIBLE
     *     real disk (the declaration below) -> 1 FAILED, 5 assertions, naming
     *                                          uploads/1/31_..._attacker.jpg
     *
     * So at that time exactly one class in the suite held an assertion the fake makes vacuous, which
     * is the figure the unintegrated half of this change reported and this half had overwritten.
     *
     * A class added here must remove whatever it and the handler it drives write, pass or fail.
     * `MerchantCategoryOwnershipTest` does: on the FAILING run above, `find uploads -type f` stayed
     * at 443 and `git status --short uploads/` was empty.
     */
    private const DECLARED_REAL_DISK_USERS = [
        'tests/Feature/Security/MerchantCategoryOwnershipTest.php',
        'tests/Feature/Saas/TwoRequestsForTheLastPlaceTest.php',
    ];

    /**
     * The one disk whose production root is the working tree, and the only one this harness
     * redirects. Named so the cases below can state what they are pinning rather than spelling
     * `'theme'` eight times.
     */
    private const REDIRECTED_DISK = 'theme';

    /**
     * PREMISE: the disk this guards really is the one rooted at the repository.
     *
     * If somebody re-roots `theme` in `config/filesystems.php`, the fake above stops being the
     * control it is described as, and every assertion below would still pass while guarding
     * nothing. So the premise is asserted first and names the config key.
     */
    public function test_premise_the_theme_disk_is_the_one_rooted_at_the_repository(): void
    {
        $this->assertSame(
            base_path(''),
            config('filesystems.disks.theme.root'),
            'PREMISE FAILED: `theme` is no longer rooted at the repository, so faking it is not '
            . 'what keeps uploads out of the working tree. Find which disk is, and re-point '
            . 'Tests\TestCase::DISK_ROOTED_AT_THE_REPOSITORY and this test together.'
        );
    }

    /**
     * THE CONTROL ITSELF: a write through the facade does NOT reach the repository.
     *
     * Driven rather than inspected. A test that only read `TestCase` for the string
     * `Storage::fake` would pass against a call that had been commented out or moved below a
     * `return`.
     */
    public function test_a_write_through_the_theme_disk_does_not_reach_the_repository(): void
    {
        $relative = self::PROBE_DIRECTORY . '/' . bin2hex(random_bytes(6)) . '.txt';

        Storage::disk('theme')->put($relative, 'generated by the suite');

        $this->assertTrue(Storage::disk('theme')->exists($relative),
            'PREMISE: the write must actually have happened, or the absence below proves nothing.');

        $this->assertFileDoesNotExist(
            base_path($relative),
            'A write through `Storage::disk(\'theme\')` reached the REPOSITORY at ' . $relative
            . '. That is the defect this file exists for: the suite is writing generated uploads '
            . 'beside the 443 tracked merchant files.'
        );

        $this->assertStringStartsWith(
            storage_path('framework/testing/disks'),
            Storage::disk('theme')->path($relative),
            'The faked disk must root under storage/framework/testing/disks, which is gitignored.'
        );
    }

    /**
     * AND THE REPOSITORY'S OWN `uploads/` IS NOT VISIBLE THROUGH THE FAKE either, which is the
     * second half of the same property: a test cannot accidentally READ a tracked merchant file
     * through the disk and then believe it wrote it.
     */
    public function test_the_tracked_merchant_files_are_not_reachable_through_the_fake(): void
    {
        $this->assertNotEmpty(
            glob(base_path('uploads/*')) ?: [],
            'PREMISE: the repository really does carry files under uploads/ (Decision 11 protects 443).'
        );

        $this->assertSame(
            [],
            Storage::disk('theme')->files('uploads'),
            'The faked `theme` disk is listing files from the repository, so it is not actually '
            . 'faked and a write through it would land in the working tree.'
        );
    }

    /**
     * THE OPT-OUT SET IS DECLARED, IN BOTH DIRECTIONS.
     *
     * A class that opts out keeps the power to write into the repository, so the set may not grow
     * silently -- and an entry that no longer opts out must be removed, or the record becomes a lie
     * in the same way `.github/known-test-outcomes.json` would.
     */
    public function test_the_set_of_classes_that_keep_the_real_theme_disk_is_declared(): void
    {
        $found = [];

        /*
         * TWO THINGS THIS SCAN LEARNED THE HARD WAY, both on its own first run.
         *
         * 1. COMMENTS ARE STRIPPED. CLAUDE.md records this trap EIGHT times: a census that reads
         *    comments can be satisfied -- or broken -- by prose ABOUT the thing it measures. Half
         *    this file is prose naming the property.
         * 2. IT MATCHES A PROPERTY DECLARATION, NOT THE NAME. Its first draft looked for the name
         *    followed by `= true` anywhere, and reported THIS FILE, because the pattern string
         *    itself is source code and comment-stripping cannot help with that. The real opt-out is
         *    a typed property assignment, which a regex literal is not.
         */
        $declaration = '/(?:protected|public|private)\s+bool\s+\$usesTheRealThemeDisk\s*=\s*true\s*;/';

        foreach ($this->testClassFiles() as $relative => $absolute) {
            if (preg_match($declaration, $this->sourceWithoutComments($relative)) === 1) {
                $found[] = $relative;
            }
        }

        sort($found);
        $declared = self::DECLARED_REAL_DISK_USERS;
        sort($declared);

        $this->assertSame($declared, $found, sprintf(
            "The set of test classes keeping the REAL `theme` disk has changed.\n"
            . "  declared: %s\n  found:    %s\n\n"
            . 'A class that keeps the real disk can write into the repository beside the 443 '
            . 'tracked merchant files, so it is declared here deliberately and owns removing what '
            . 'it writes. Add it with that undertaking, or remove a stale entry -- do not widen '
            . 'this to make a run green.',
            $declared === [] ? '(none)' : implode(', ', $declared),
            $found === [] ? '(none)' : implode(', ', $found)
        ));
    }

    /**
     * THE FAKE IS NOT APPLIED BY ACCIDENT: the parent must still OFFER the opt-out, or a class that
     * genuinely needs the real disk would have no way to ask and would quietly get the fake.
     */
    public function test_the_opt_out_mechanism_still_exists_on_the_parent(): void
    {
        $property = new ReflectionClass(TestCase::class);

        $this->assertTrue($property->hasProperty('usesTheRealThemeDisk'),
            'Tests\TestCase no longer offers `$usesTheRealThemeDisk`, so a test whose subject reads '
            . 'base_path(\'uploads\') directly has no way to ask for the real disk.');

        /*
         * READ BY REFLECTION, not by instantiating a subclass: a PHPUnit `TestCase` constructor
         * requires a test name, so `new ...()` raises ArgumentCountError -- which this case did on
         * its first run. The default is what matters, so read the default.
         */
        $default = (new ReflectionProperty(TestCase::class, 'usesTheRealThemeDisk'))
            ->getDefaultValue();

        $this->assertFalse(
            $default,
            'The opt-out must default to FALSE, or the isolation is off for every test that does '
            . 'not explicitly turn it on.'
        );
    }

    /**
     * EVERY FAKED DISK ROOTS SOMEWHERE OF THIS PROCESS'S OWN.
     *
     * This matters because of what the fix above would otherwise COST. `Storage::fake()` roots at
     * `storage/framework/testing/disks/<disk>` and EMPTIES it on every call; `CLAUDE.md` §3 and
     * `GAP-314` record the measured consequence of two PHPUnit processes in one worktree sharing
     * that path -- `PlatformUploaderTypeTest`'s `assertSame([], $this->stored())` failing exactly
     * like a regression while green run alone. Faking a disk for EVERY test, which is what
     * `Tests\TestCase::setUp()` now does, would have taken that collision from "the twenty classes
     * that fake something" to "all of them".
     *
     * So `tests/bootstrap.php` sets the framework's own `TEST_TOKEN`, which `Storage::fake()`
     * appends to the root with no `inParallel()` condition -- the mechanism
     * `php artisan test --parallel` uses for its workers. The sharing is REMOVED rather than
     * widened. `Tests\Support\TestStorageIsolation` carries the derivation and the framework
     * reading behind it.
     *
     * THIS DOES NOT CLAIM `GAP-314` IS CLOSED. That row is owned elsewhere and its rule
     * ("one worktree per concurrent run") also covers a `git merge` under a running suite, which
     * no token can help with. What is asserted here is narrower and is the only part this change
     * is responsible for: the fake-disk roots of this process are not shared.
     */
    public function test_a_faked_disk_roots_somewhere_of_this_processs_own(): void
    {
        $token = (string) ($_SERVER['TEST_TOKEN'] ?? '');

        $this->assertNotSame(
            '',
            $token,
            'NO TEST_TOKEN IS IN FORCE, so every PHPUnit process in this worktree fakes its disks '
            . 'at the same directory and `Storage::fake()` empties it out from under the others -- '
            . 'the collision CLAUDE.md §3 and GAP-314 record, where PlatformUploaderTypeTest failed '
            . 'exactly like a regression while green run alone. '
            . 'Tests\Support\TestStorageIsolation::isolateFakeDisksPerProcess(), called from '
            . 'tests/bootstrap.php, is what sets it.'
        );

        /*
         * WHAT IS ASSERTED IS NOT THE SHAPE OF THE TOKEN, it is that THIS process's fake roots are
         * its own. Under `php artisan test --parallel` the runner sets a per-worker token of its
         * own ('1', '2', ...) and `TestStorageIsolation` deliberately leaves it alone, because the
         * runner is the authority on which worker this is. Asserting `pid<n>` unconditionally would
         * fail on the very mechanism this change defers to.
         */
        $ours = TestStorageIsolation::tokenWeSet();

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
            'the faked `' . self::REDIRECTED_DISK . '` disk does not carry the token in its root, '
            . 'so `Storage::fake()` is no longer appending it and the roots are shared again.'
        );
        $this->assertNotSame(
            $shared,
            $mine,
            'THE FAKED DISK IS AT THE SHARED ROOT. A second `php artisan test` in this worktree '
            . 'would empty it mid-run.'
        );

        /*
         * AND THE ROOT IS REALLY WRITABLE AND REALLY SEPARATE. Without this the case above is
         * satisfied by a path STRING: a root no adapter can create would still spell correctly.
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

    /**
     * EVERY local-driver disk, asked about the one property that matters -- not a list of the
     * dangerous ones.
     *
     * A root is acceptable when it is outside the repository altogether, or inside `storage/`,
     * whose CONTENTS `.gitignore` excludes. Anything else is version-controlled ground and fails. A
     * disk added to `config/filesystems.php` tomorrow is judged by this without anybody editing a
     * list -- which is the difference between this and the three cases above it, and the reason it
     * is here: `CLAUDE.md` records eight censuses that were short by the one spelling nobody
     * thought of, and the cure is to enumerate the SAFE set instead of the dangerous one.
     *
     * Remote drivers (`s3`, `wasabi`) are skipped BY DRIVER, read from the configuration rather
     * than by name, so a renamed bucket disk is not silently exempted; resolving them would also
     * need credentials this suite does not have.
     */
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
            'A LOCAL DISK IS ROOTED IN THE VERSION-CONTROLLED WORKING TREE DURING TESTS, so '
            . 'anything written through it shows up in `git status` and can be committed by a '
            . '`git add -A`. Offending roots: ' . json_encode($offenders) . '. Either fake the disk '
            . 'for every test in Tests\TestCase::setUp(), as the `' . self::REDIRECTED_DISK
            . '` disk is, or root it under storage/, whose contents .gitignore excludes.'
        );
    }

    /**
     * THE REDIRECT LIVES IN ONE PLACE, SO IT HAS TO BE THE ONLY WAY IN.
     *
     * `Tests\TestCase` is the single class extending the framework's testing base, and a class that
     * extended `Illuminate\Foundation\Testing\TestCase` itself would boot an application whose
     * `theme` disk root is the repository, with nothing to say so. The opt-out ratchet above cannot
     * see such a class at all -- it has no `$usesTheRealThemeDisk` to read.
     *
     * MEASURED on this tree rather than recalled: a raw `grep -rln` over `tests/` returns THREE
     * files -- `tests/TestCase.php`, `tests/bootstrap.php` and
     * `tests/Contract/AddCustomerPermissionRefusalContractTest.php` -- and the last two name the
     * class only in a DOCBLOCK (bootstrap.php:11 explaining where setUpTraits runs; the contract
     * test at :88 explaining why its helper is not called `post()`). So comment-stripping is
     * load-bearing here, not decoration: without it this case has two false positives on the
     * current tree. `CLAUDE.md` records eight censuses satisfied or broken by prose about the thing
     * they measure, and this docblock is a ninth candidate -- it names the class it hunts for.
     */
    public function test_only_the_project_base_class_extends_the_frameworks_testing_base(): void
    {
        $needle = 'Illuminate\\Foundation\\Testing\\TestCase';
        $found = [];

        foreach ($this->allPhpFilesUnderTests() as $relative) {
            if (str_contains($this->sourceWithoutComments($relative), $needle)) {
                $found[] = $relative;
            }
        }

        sort($found);

        $this->assertSame(
            ['tests/TestCase.php'],
            $found,
            'A TEST FILE OTHER THAN tests/TestCase.php NAMES THE FRAMEWORK TESTING BASE CLASS IN '
            . 'CODE. If a class extends it directly it boots an application whose `theme` disk root '
            . 'is the repository working tree, and every upload that test drives lands in the '
            . 'checkout -- the redirect in Tests\TestCase::setUp() never runs for it, and the '
            . 'opt-out ratchet cannot see it either. Extend Tests\TestCase instead. Found: '
            . implode(', ', $found)
        );
    }

    /**
     * Every `.php` file under `tests/`, as repository-relative paths.
     *
     * Distinct from `testClassFiles()` deliberately: that one answers "*Test.php", which cannot see
     * `tests/TestCase.php` itself, and the chokepoint census above is ABOUT that file.
     *
     * @return list<string>
     */
    private function allPhpFilesUnderTests(): array
    {
        $files = [];
        $prefix = base_path('') . DIRECTORY_SEPARATOR;

        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('tests'), \FilesystemIterator::SKIP_DOTS)
        ) as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = str_replace($prefix, '', $entry->getPathname());
            }
        }

        sort($files);

        $this->assertGreaterThan(100, count($files),
            'PREMISE FAILED: the scan found almost no PHP files under tests/, so an empty result '
            . 'below would mean the scan is broken rather than that nothing matches.');

        return $files;
    }

    /**
     * An absolute path with `.`/`..` resolved, WITHOUT requiring the path to exist.
     *
     * `realpath()` answers false for a directory a lazy local adapter has not created yet, and
     * comparing false against a prefix would read as "outside the repository" -- the SAFE answer
     * for the UNSAFE case. So existence is used when it is there and the collapse is lexical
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

    /** @return array<string, string> relative path => absolute path, for every test class file */
    private function testClassFiles(): array
    {
        $root = base_path('tests');
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
                $files[substr($file->getPathname(), strlen(base_path()) + 1)] = $file->getPathname();
            }
        }

        $this->assertGreaterThan(100, count($files),
            'PREMISE FAILED: the scan found almost no test files, so an empty result below would '
            . 'mean the scan is broken rather than that nothing opts out.');

        return $files;
    }
}
