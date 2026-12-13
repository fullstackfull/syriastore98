<?php

namespace Tests\Unit\Ci;

use Tests\TestCase;

/**
 * A RUN CAN MEASURE A DIFFERENT CHECKOUT THAN THE ONE IT IS EDITING, AND NOTHING SAID SO.
 * =================================================================================================
 *
 * MEASURED 2026-12-13, in the eleven-worktree layout of that day's session. Three worktrees --
 * `wt/a-foundation`, `wt/d-storefront` and `wt/k-parity` -- carried `vendor` as a SYMLINK to the
 * main checkout's `vendor/`, and that shared autoloader's optimised classmap and its `App\` PSR-4
 * rule both read
 *
 *     $baseDir = dirname(dirname($vendorDir)).'/wt/d-storefront';
 *
 * because somebody had run `composer dump-autoload` from that worktree. So in the other two
 * worktrees every first-party class resolved to **d-storefront's** copy. Measured by reflection,
 * not inferred:
 *
 *     App\Http\Controllers\WoocomCategoryController -> /home/user/wt/d-storefront/app/...
 *     App\Services\SafeRemoteFetch                  -> /home/user/wt/d-storefront/app/...
 *
 * **AND THE RUN LOOKS COMPLETELY NORMAL, BECAUSE THE TEST FILES ARE THE LOCAL ONES.** PHPUnit loads
 * a test file by PATH from `phpunit.xml`'s own directories, so the class is declared before any
 * autoloader is consulted; only the `App\` classes under test come from elsewhere. The result is a
 * hybrid: today's test driving yesterday's -- or a sibling's -- application. A fix made in the
 * worktree changes nothing the suite can see, and a defect another lane has already fixed reads as
 * fixed here. Both directions were observed in one sitting: a fix that measured as absent, and a
 * red that measured as pre-existing.
 *
 * THE SECOND HALF, WHICH THE OBVIOUS REMEDY INTRODUCES. Rebuilding `vendor/` as a directory of
 * SYMLINKS to the shared packages fixes the resolution and silently breaks every census that walks
 * `vendor/`: `RecursiveDirectoryIterator` does not descend a symlinked directory unless
 * `FilesystemIterator::FOLLOW_SYMLINKS` is passed, and none of this repository's censuses pass it.
 * Measured on the same machine, same walk, two layouts: **81** PHP files visible under a symlink
 * farm against **37,450** under real directories, `Request.php` **0** against **18**. That emptied
 * `CitedMethodsExistTest`'s safe-set step -- the one its own docblock describes suppressing
 * yajra's `Request::searchableColumnIndex()` -- and the census reported **8 citations that are
 * correct**, in a REQUIRED Unit gate. Eight correct citations were one decision away from being
 * "repaired" to satisfy a broken instrument, which is the failure that docblock exists to forbid.
 * A hardlink copy (`cp -al`, 1.7 seconds, no second copy of the bytes) has neither problem: real
 * directories, real files, one inode each.
 *
 * WHAT THIS ASSERTS, and why each half is here rather than one of them:
 *
 *   1. the application classes a test drives are THIS checkout's;
 *   2. `vendor/` is walkable, so a census that enumerates a safe set from it is not silently empty.
 *
 * Neither can fail in a sane installation -- a normal `composer install` under the repository root
 * satisfies both -- so this is a guard against a pathological environment, not a style rule. It is
 * deliberately NOT a check on composer's internals: it asks the question through
 * `ReflectionClass::getFileName()`, which is what actually decides whose code runs.
 */
class AutoloaderResolvesThisWorktreeTest extends TestCase
{
    /**
     * Three first-party classes that no environment may resolve outside this checkout: a
     * controller, a service and a model, so a classmap, a PSR-4 rule and a model namespace are each
     * represented. Spelled as strings rather than `::class` so a missing one is a failure of this
     * test rather than a fatal in the autoloader.
     *
     * @var list<string>
     */
    private const FIRST_PARTY = [
        'App\Http\Controllers\WoocomCategoryController',
        'App\Services\SafeRemoteFetch',
        'App\Models\Setting',
    ];

    public function test_every_first_party_class_resolves_inside_this_checkout(): void
    {
        $root = realpath(base_path());

        $this->assertIsString($root, 'base_path() does not exist, so nothing below can be judged');

        $elsewhere = [];

        foreach (self::FIRST_PARTY as $class) {
            $this->assertTrue(class_exists($class), "the premise: {$class} is a first-party class and must load");

            $file = (new \ReflectionClass($class))->getFileName();

            if (! is_string($file) || ! str_starts_with(realpath($file) ?: $file, $root . DIRECTORY_SEPARATOR)) {
                $elsewhere[] = $class . ' -> ' . var_export($file, true);
            }
        }

        $this->assertSame([], $elsewhere, implode("\n", [
            'A first-party class resolved OUTSIDE this checkout, so this run is measuring another',
            'tree while editing this one. The usual cause is a `vendor` symlinked to a shared',
            'install whose optimised classmap was dumped from a different directory; read this',
            'file\'s docblock for the measurement and the remedy (a HARDLINK copy, `cp -al`, plus a',
            'local `composer dump-autoload -o`, never a directory of symlinks -- that breaks the',
            'second case below). Repository root: ' . $root,
        ]));
    }

    /**
     * The test suite's own classes must be local too. The hybrid above is invisible precisely
     * because this half is normally true whatever the autoloader says -- PHPUnit loads a test by
     * path -- so asserting it states the premise rather than adding cover: if THIS ever fails, the
     * run is not even reading this worktree's tests and every other assertion in the suite is about
     * somebody else's file.
     */
    public function test_this_test_file_is_the_one_in_this_checkout(): void
    {
        $file = (new \ReflectionClass(static::class))->getFileName();

        $this->assertIsString($file);
        $this->assertSame(
            realpath(base_path('tests/Unit/Ci/AutoloaderResolvesThisWorktreeTest.php')),
            realpath($file),
            'the running copy of this test is not the one in this checkout'
        );
    }

    /**
     * Three installed dependencies, from three different vendors, whose files the autoloader
     * resolves -- and the walk every census here uses must be able to FIND each of them.
     *
     * @var list<string>
     */
    private const INSTALLED_DEPENDENCIES = [
        'Illuminate\Http\Request',
        'Laravel\Sanctum\PersonalAccessToken',
        'Yajra\DataTables\DataTables',
    ];

    /**
     * `vendor/` is walkable by the iterator every census in this repository uses.
     *
     * THE INSTRUMENT IS A COMPARISON, NOT A THRESHOLD, and the first draft of this case taught me
     * why. It asserted a floor of 1,000 PHP files, chosen as far below a real install (37,450,
     * measured) and far above a symlink farm (81, measured). Then the farm it was written against
     * PASSED it: that farm kept ONE package subtree real (`vendor/phpunit`, so the test runner
     * itself would start), and the walk over it saw 2,441 PHP files -- two and a half times the
     * floor, from a vendor tree in which every dependency was invisible. A count cannot tell "the
     * walk reaches the dependencies" from "the walk reaches one directory", which is the safe-set
     * lesson of CLAUDE.md §3 arriving in a test written to defend a safe set.
     *
     * So this asks the question the censuses actually need answered: resolve three dependencies
     * through the autoloader, then require the walk to arrive at each of those same files.
     * Comparison by `realpath`, because a symlinked package resolves to the shared tree while the
     * walk yields the local path -- and the two disagreeing is precisely the fault.
     */
    public function test_the_vendor_tree_is_walkable_by_the_iterator_the_censuses_use(): void
    {
        $vendor = base_path('vendor');

        $this->assertDirectoryExists($vendor, 'the premise: a census that enumerates classes from vendor needs it to be there');

        $wanted = [];

        foreach (self::INSTALLED_DEPENDENCIES as $class) {
            $this->assertTrue(class_exists($class), "the premise: {$class} is an installed dependency");

            $file = (new \ReflectionClass($class))->getFileName();
            $this->assertIsString($file, "the premise: {$class} is declared in a file");

            $real = realpath($file) ?: $file;
            $this->assertStringNotContainsString(
                DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR,
                $real,
                "the premise: {$class} is a dependency, not first-party code"
            );

            $wanted[$real] = $class;
        }

        $found = [];
        $seen = 0;

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($vendor, \FilesystemIterator::SKIP_DOTS)
        ) as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }

            $seen++;
            $real = realpath($file->getPathname()) ?: $file->getPathname();

            if (isset($wanted[$real])) {
                $found[$real] = $wanted[$real];
            }
        }

        $missing = array_values(array_diff_key($wanted, $found));

        $this->assertSame([], $missing, implode("\n", [
            'The walk did not reach a dependency the autoloader resolves, so vendor/ is (at least',
            'partly) invisible to it. RecursiveDirectoryIterator does not descend a SYMLINKED',
            'directory without FilesystemIterator::FOLLOW_SYMLINKS, and no census in this',
            'repository passes it -- so a safe-set step built from this walk is silently EMPTY and',
            'a census whose job is to suppress correct citations reports them instead. Measured',
            'symptom: CitedMethodsExistTest reporting 8 citations that are CORRECT, in a required',
            'Unit gate. Remedy: a hardlink copy (cp -al), never a directory of symlinks.',
            'PHP files the walk saw: ' . $seen . '. Unreached: ' . implode(', ', $missing),
        ]));
    }
}
