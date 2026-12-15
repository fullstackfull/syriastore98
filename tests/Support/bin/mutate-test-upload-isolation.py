#!/usr/bin/env python3
r"""
THE MUTATION GROUP for "the suite stops depositing real uploads in the repository".

WHAT WAS MEASURED FIRST, because a mutation group is only evidence about a defect that was real.
On this worktree, 2026-12-01, 443 files tracked under `uploads/` and a clean tree, with ONE line
removed from `Tests\TestCase::setUp()`:

    php artisan test tests/Feature/Commerce/BackorderChoiceIsExplicitTest.php \
                     tests/Feature/Security/ProductShippingClassOwnershipTest.php \
                     tests/Feature/Security/MerchantCategoryOwnershipTest.php \
                     tests/Feature/Security/PlatformUploaderTypeTest.php \
                     tests/Feature/Security/PlatformUploaderDoorsTest.php

    with the fake        267 passed    find uploads -type f: 443 -> 443   delta  0
    without the fake     267 passed    find uploads -type f: 443 -> 461   delta 18

    ?? uploads/2/12_1796166786_cover.jpg          (9)
    ?? uploads/uploads/2/19_1796166783_one.jpg    (9)

EIGHTEEN REAL JPEGs IN THE CHECKOUT, AND ALL 267 TESTS STILL PASSED. The `theme` disk's root is
`base_path('')`, so a product POST with an image writes into the working tree BY DEFAULT and a test
had to opt OUT to avoid it. The suite could not see it; that is what these cases are for.

Every row below is a revert of something this change added, or an inversion of a premise it depends
on -- never an invented defect. Three rows mutate code OUTSIDE the test harness and say so.

 1. THE WHOLE FIX, REVERTED -- `Tests\TestCase::setUp()` stops faking the disk. FOUR rows, because
    the cases that must notice are in two suites and ask different questions: the disk-level write,
    the repository's own files becoming visible through the "fake", the configuration census over
    every local disk, and the real product POST. A group that only drove the first would not know
    whether the end-to-end case was decoration.
 2. THE OPT-OUT, LEFT ON -- `Tests\TestCase::$usesTheRealThemeDisk` defaults to true. This is the
    shape a future workstream would really produce (somebody flipping the default while debugging),
    and it is the row that proves the flag is READ rather than merely declared.
    AND IT IS DELIBERATELY NOT POINTED AT THE DECLARATION RATCHET. Measured: that ratchet scans
    `testClassFiles()`, which is `*Test.php` only, and `tests/TestCase.php` does not end in
    `Test.php` -- so the ratchet cannot see this mutation at all, and filing it there would report
    a survivor that means nothing. `test_the_opt_out_mechanism_still_exists_on_the_parent` reads
    the DEFAULT by reflection, which is the case that can see it. Row 6 is the ratchet's own mutant.
 3. THE PER-PROCESS ROOT, REMOVED -- `tests/bootstrap.php` stops setting `TEST_TOKEN`. Faking a disk
    for every test would otherwise take the measured same-worktree collision (`CLAUDE.md` §3,
    `GAP-314`) from "the twenty classes that fake something" to "all of them". The claim that this
    change does not make that collision worse is load-bearing for every other workstream's runs, so
    it gets a mutant.
 4. THE PREMISE, INVERTED (`config/filesystems.php`, NOT the harness) -- the `theme` disk is rooted
    somewhere harmless. Then "nothing landed in the tree" is true whether or not the harness
    redirects anything, and the premise case is what must say so. This is the vacuous-pass shape
    `CLAUDE.md` calls "the test cannot tell the two readings apart".
 5. A NEW LOCAL DISK IN THE TREE (`config/filesystems.php`, NOT the harness) -- a second disk rooted
    at the repository-root `uploads/`. This is the census's whole purpose: it enumerates the SAFE
    set (local disks rooted outside the tree or under `storage/`) instead of hunting for the
    dangerous spellings, so a disk nobody thought of is unsafe by default. A case keyed on the name
    `theme` would pass this. It writes nothing -- the census only resolves `->path('')` -- so no
    artefact can reach the tree from this row.
 6. THE OPT-OUT DECLARATION, REMOVED from `MerchantCategoryOwnershipTest`. The class then silently
    falls back to the fake disk and its own cross-store assertion becomes VACUOUS while still
    passing -- measured below -- so the declaration ratchet is the only thing that can notice, and
    this row is what proves it does.
 7. THE DOUBLED PREFIX, REMOVED (`app/Models/Utility.php`, NOT the harness) --
    `keyWiseUpload_file()` stops prepending `uploads/`. The product gallery then stores at
    `uploads/<store id>/` like the cover. This is PRODUCT behaviour and this change does not touch
    it; the row exists because the Feature case PINS it as a premise, and a premise nobody can break
    is decoration. 122 of the 443 tracked files sit at the doubled prefix across six store ids, so
    if this ever becomes a deliberate product change, that premise assertion is where it gets read.

AND THE MEASUREMENT THAT IS NOT A ROW HERE, because its mutant is in product code and it answers a
different question -- whether an assertion is VACUOUS rather than whether a guard is READ. Driven by
hand, 2026-12-01, by inserting an unconditional `Utility::upload_file(...)` immediately ABOVE the
ownership guard in `CategoryController::update()` (the "guard placed too late" shape) and running
`MerchantCategoryOwnershipTest::test_a_cross_store_update_with_an_image_unlinks_nothing_and_debits_nobody`
twice with nothing else changed:

    fake disk (the harness default)   -> 1 passed, 6 assertions      THE DEFECT IS INVISIBLE
    real disk (`$usesTheRealThemeDisk = true`) -> 1 FAILED, 5 assertions, naming
                                                 uploads/1/31_1796167522_attacker.jpg

That is why `DECLARED_REAL_DISK_USERS` has one entry and not none, and the file it names carries the
figures. The mutation is not automated here because it is a multi-line insertion into product code
and this harness applies single anchored replacements.

NOT COVERED AT ALL, stated rather than implied:

  * `TestStorageIsolation` leaving an ALREADY-SET `TEST_TOKEN` alone. Nothing here runs under a real
    parallel runner, so no case can distinguish "respects the runner's token" from "never had one to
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
OWNERSHIP = 'tests/Feature/Security/MerchantCategoryOwnershipTest.php'

FAKE_CALL = '            Storage::fake(self::DISK_ROOTED_AT_THE_REPOSITORY);'
FAKE_GONE = '            /* mutation 1: the disk is not faked */'

MUTATIONS = [
    Mutation(
        name='1a the disk is not faked -- the disk-level write',
        path='tests/TestCase.php',
        old=FAKE_CALL,
        new=FAKE_GONE,
        test_file=UNIT,
        filter='test_a_write_through_the_theme_disk_does_not_reach_the_repository',
    ),
    Mutation(
        name='1b the disk is not faked -- the tracked files become visible through it',
        path='tests/TestCase.php',
        old=FAKE_CALL,
        new=FAKE_GONE,
        test_file=UNIT,
        filter='test_the_tracked_merchant_files_are_not_reachable_through_the_fake',
    ),
    Mutation(
        name='1c the disk is not faked -- the local-disk census',
        path='tests/TestCase.php',
        old=FAKE_CALL,
        new=FAKE_GONE,
        test_file=UNIT,
        filter='test_no_local_disk_can_write_into_the_version_controlled_tree',
    ),
    Mutation(
        name='1d the disk is not faked -- a real product POST',
        path='tests/TestCase.php',
        old=FAKE_CALL,
        new=FAKE_GONE,
        test_file=FEATURE,
        filter='test_a_product_created_with_images_leaves_the_working_tree_untouched',
    ),
    Mutation(
        name='2 the opt-out default is left ON for every test',
        path='tests/TestCase.php',
        old='    protected bool $usesTheRealThemeDisk = false;',
        new='    protected bool $usesTheRealThemeDisk = true;',
        test_file=UNIT,
        filter='test_the_opt_out_mechanism_still_exists_on_the_parent',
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
        filter='test_premise_the_theme_disk_is_the_one_rooted_at_the_repository',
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
        name='6 the opt-out declaration is removed from the one class that needs it',
        path=OWNERSHIP,
        old='    protected bool $usesTheRealThemeDisk = true;',
        new='    /* mutation 6: the declaration is gone */',
        test_file=UNIT,
        filter='test_the_set_of_classes_that_keep_the_real_theme_disk_is_declared',
    ),
    Mutation(
        name='7 PRODUCT: keyWiseUpload_file stops prepending uploads/',
        path='app/Models/Utility.php',
        old="                        $path = 'uploads/' . $path . '/';",
        new="                        $path = $path . '/';",
        test_file=FEATURE,
        filter='test_a_product_created_with_images_leaves_the_working_tree_untouched',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
