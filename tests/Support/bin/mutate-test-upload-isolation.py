#!/usr/bin/env python3
r"""
THE MUTATION GROUP for "the suite stops depositing real uploads in the repository".

WHAT WAS MEASURED FIRST, because a mutation group is only evidence about a defect that was real.
On a clean worktree, before any of this existed:

    php artisan test tests/Feature/Commerce/BackorderChoiceIsExplicitTest.php
    git status --porcelain
    ?? uploads/2/42_1796058860_cover.jpg          (six)
    ?? uploads/uploads/2/14_1796058861_one.jpg    (six)

Twelve real JPEGs from one test file, every run. The `theme` disk's root is `base_path('')`, so a
product POST with an image writes into the checkout BY DEFAULT.

Every row below is a revert of something this change added, or an inversion of a premise it depends
on -- never an invented defect. Two rows mutate code OUTSIDE the test harness and say so.

 1. THE WHOLE FIX, REVERTED -- `Tests\TestCase::setUp()` stops faking the disk. Three rows, because
    the three cases that must notice are in two suites and ask different questions: the disk-level
    write, the configuration census over every local disk, and the real product POST. A group that
    only drove the first would not know whether the end-to-end case was decoration.
 2. THE OPT-OUT, LEFT ON -- `$usesTheRealThemeDisk` defaults to true. This is the shape a future
    workstream would really produce (a class opting out, or somebody flipping the default while
    debugging), and it is the row that proves the flag is READ rather than merely declared. It must
    also be caught by the declaration ratchet, which is a different test, so it is listed twice.
 3. THE PER-PROCESS ROOT, REMOVED -- `tests/bootstrap.php` stops setting `TEST_TOKEN`. Faking a disk
    for every test would otherwise take the measured cross-worktree-process collision (CLAUDE.md §3,
    `GAP-314`) from "the twenty classes that fake something" to "all of them". The claim that this
    change does not make that collision worse is load-bearing for every other workstream's parallel
    runs, so it gets a mutant.
 4. THE PREMISE, INVERTED (`config/filesystems.php`, NOT the harness) -- the `theme` disk is rooted
    somewhere harmless. Then "nothing landed in the tree" is true whether or not the harness
    redirects anything, and the premise test is what must say so. This is the vacuous-pass shape
    CLAUDE.md calls "the test cannot tell the two readings apart".
 5. A NEW LOCAL DISK IN THE TREE (`config/filesystems.php`, NOT the harness) -- a second disk rooted
    at the repository-root `uploads/`. This is the census's whole purpose: it enumerates the SAFE
    set (local disks rooted outside the tree or under `storage/`) instead of hunting for the
    dangerous spellings, so a disk nobody thought of is unsafe by default. A test keyed on the name
    `theme` would pass this.
 6. THE DOUBLED PREFIX, REMOVED (`app/Models/Utility.php`, NOT the harness) --
    `keyWiseUpload_file()` stops prepending `uploads/`. The product gallery then stores at
    `uploads/<store id>/` like the cover. This is PRODUCT behaviour and this change does not touch
    it; the row exists because the Feature case PINS it as a premise, and a premise nobody can break
    is decoration. If this ever becomes a deliberate product change, that premise assertion is the
    place it gets read.

NOT COVERED, stated rather than implied:

  * `TestStorageIsolation` leaving an already-set `TEST_TOKEN` alone. Nothing here runs under a real
    parallel runner, so no test can distinguish "respects the runner's token" from "never had one to
    respect". Reading the framework is the only evidence offered for that branch.
  * The chokepoint census (`test_only_the_project_base_class_extends_the_frameworks_testing_base`)
    cannot be mutated by replacing text: its mutant is a NEW FILE extending the framework's testing
    base. Run by hand; see the commit message for the result.
"""

from __future__ import annotations

import sys

sys.path.insert(0, __import__('os').path.dirname(__file__))

from mutate import Mutation, run  # noqa: E402

UNIT = 'tests/Unit/Ci/TestUploadsStayOutOfTheWorkingTreeTest.php'
FEATURE = 'tests/Feature/Commerce/ProductUploadStaysOutOfTheWorkingTreeTest.php'

FAKE_CALL = '            Storage::fake(self::DISK_ROOTED_AT_THE_REPOSITORY);'
FAKE_GONE = '            /* mutation 1: the disk is not faked */'

MUTATIONS = [
    Mutation(
        name='1a the disk is not faked -- the disk-level write',
        path='tests/TestCase.php',
        old=FAKE_CALL,
        new=FAKE_GONE,
        test_file=UNIT,
        filter='test_a_write_through_the_theme_disk_lands_outside_the_working_tree',
    ),
    Mutation(
        name='1b the disk is not faked -- the local-disk census',
        path='tests/TestCase.php',
        old=FAKE_CALL,
        new=FAKE_GONE,
        test_file=UNIT,
        filter='test_no_local_disk_can_write_into_the_version_controlled_tree',
    ),
    Mutation(
        name='1c the disk is not faked -- a real product POST',
        path='tests/TestCase.php',
        old=FAKE_CALL,
        new=FAKE_GONE,
        test_file=FEATURE,
        filter='test_a_product_created_with_images_leaves_the_working_tree_untouched',
    ),
    Mutation(
        name='2a the opt-out is left on -- the disk-level write',
        path='tests/TestCase.php',
        old='    protected bool $usesTheRealThemeDisk = false;',
        new='    protected bool $usesTheRealThemeDisk = true;',
        test_file=UNIT,
        filter='test_a_write_through_the_theme_disk_lands_outside_the_working_tree',
    ),
    Mutation(
        name='2b the opt-out is left on -- the declaration ratchet',
        path='tests/TestCase.php',
        old='    protected bool $usesTheRealThemeDisk = false;',
        new='    protected bool $usesTheRealThemeDisk = true;',
        test_file=UNIT,
        filter='test_the_set_of_classes_that_keep_the_real_theme_disk_is_declared',
    ),
    Mutation(
        name='3 the per-process fake root is removed',
        path='tests/bootstrap.php',
        old='TestStorageIsolation::isolateFakeDisksPerProcess(dirname(__DIR__));',
        new='/* mutation 3 */ TestStorageIsolation::class;',
        test_file=UNIT,
        filter='test_a_faked_disk_roots_somewhere_of_this_processs_own',
    ),
    Mutation(
        name='4 the premise inverted: the theme disk is not rooted at the repository',
        path='config/filesystems.php',
        old="'root' => base_path(''),",
        new="'root' => storage_path('app/mutation-4'),",
        test_file=UNIT,
        filter='test_the_production_configuration_still_roots_the_theme_disk_at_the_repository',
    ),
    Mutation(
        name='5 a NEW local disk rooted in the working tree',
        path='config/filesystems.php',
        old="        's3' => [",
        new="        'mutation5' => [\n"
            "            'driver' => 'local',\n"
            "            'root' => base_path('uploads'),\n"
            "            'throw' => false,\n"
            "        ],\n"
            "\n"
            "        's3' => [",
        test_file=UNIT,
        filter='test_no_local_disk_can_write_into_the_version_controlled_tree',
    ),
    Mutation(
        name='6 PRODUCT: keyWiseUpload_file stops prepending uploads/',
        path='app/Models/Utility.php',
        old="                        $path = 'uploads/' . $path . '/';",
        new="                        $path = $path . '/';",
        test_file=FEATURE,
        filter='test_a_product_created_with_images_leaves_the_working_tree_untouched',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
