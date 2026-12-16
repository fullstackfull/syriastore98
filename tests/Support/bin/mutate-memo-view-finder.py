#!/usr/bin/env python3
"""`MEMO-001` -- the mutation roster for the view finder memo guard and its two repairs.

A mutation that should have failed and did not is what found this: with greentic's collection slot
removed from greentic's own `main_file.blade.php`, a greentic store's home page still rendered the
slot, because it was rendering stylique's `main_file.blade.php`. `Illuminate\\View\\FileViewFinder`
memoises resolved view names and `Theme::set()` -> `prependLocation()` does not clear the memo, so
in ONE php process the first theme to resolve a name owns it. A PHPUnit test method is one such
process; production is not (a container per request, no octane).

So this roster has an unusual subject: the instrument itself. The guard lives in
`Tests\\TestCase::setUp()`/`tearDown()` and the recorder in
`Tests\\Support\\Storefront\\ThemeViewFinderMemo`, and the thing a mutation must prove here is that
a test which renders two themes without clearing the memo FAILS -- in both directions, since a
detector that always complains is as useless as one that never does.

The last two mutations are the point of the whole slice: delete the `flush()` from either repaired
file and the guard must catch it. Before this slice, both of those deletions were SURVIVORS -- that
is how the defect was found and it is the measurement these two entries freeze.
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__))))

from mutate import Mutation, run, check  # noqa: E402

BASE = 'tests/TestCase.php'
MEMO = 'tests/Support/Storefront/ThemeViewFinderMemo.php'
GUARD_TEST = 'tests/Feature/Storefront/ThemeViewFinderMemoGuardTest.php'
KEYBOARD = 'tests/Feature/Storefront/StorefrontKeyboardMeasurementTest.php'
SLOT_TEST = 'tests/Feature/Storefront/ProductCollectionStorefrontSlotTest.php'

MUTATIONS = [
    # ==========================================================================================
    # the guard is wired in, and wired in so that it FAILS
    # ==========================================================================================
    Mutation(
        name='1. nothing records the resolutions, so no test can ever be failed for a mismatch',
        path=BASE,
        old='ThemeViewFinderMemo::watch($this->app);',
        new='// ThemeViewFinderMemo::watch($this->app);',
        test_file=GUARD_TEST,
        filter='test_the_base_test_case_installs_the_guard_and_fails_on_a_mismatch',
    ),
    Mutation(
        name='2. the recording is read and not acted on -- a guard reduced back to a helper',
        path=BASE,
        old='if ($wrongTheme !== null && ! ThemeViewFinderMemo::isLedgerMode()) {',
        new='if (false && $wrongTheme !== null && ! ThemeViewFinderMemo::isLedgerMode()) {',
        test_file=GUARD_TEST,
        filter='test_the_base_test_case_installs_the_guard_and_fails_on_a_mismatch',
    ),

    # ==========================================================================================
    # the detector detects, in both directions
    # ==========================================================================================
    Mutation(
        name='3. a theme file served while another theme is active is no longer a mismatch',
        path=MEMO,
        old='if ($themeOfFile !== $active) {',
        new='if (false) {',
        test_file=GUARD_TEST,
        filter='test_two_themes_without_a_flush_render_the_wrong_one',
    ),
    Mutation(
        name='4. the FALLBACK direction stops being detected',
        path=MEMO,
        old='if (self::fileExists($override) && $override !== $path) {',
        new='if (false) {',
        test_file=GUARD_TEST,
        filter='test_two_themes_without_a_flush_render_the_wrong_one',
        # A SURVIVOR BY MEASUREMENT, NOT BY ASSUMPTION, AND THE MEASUREMENT IS THE CENSUS.
        # This branch catches the other half of the memo: the active theme HAS its own copy of a
        # view and the render took the `resources/views` fallback anyway, because a theme WITHOUT
        # that copy resolved the name first. It needs an asymmetric pair -- the only ones that ship
        # are `front_end/layouts/app-scaffold` and `front_end/pages/bestseller` (stylique only),
        # `front_end/common/service` (techzonix only), `common/{offer,sale,subscribe}` and
        # `partison/announcement` (greentic + techzonix) and `common/menu` (stylique + techzonix).
        # The census over 380 test files recorded ZERO mismatches with this reason, so no pair of
        # shipped storefront routes produces it today and no case can assert it without inventing
        # a view tree. Kept because the asymmetry is real and a theme gaining one of those files is
        # a one-line change; declared so that the day it IS caught, this paragraph gets re-read.
        # See docs/development/evidence/theme-view-finder-memo-census-2026-12-06.md.
        expected='survives',
    ),
    Mutation(
        name='5. the escape hatch stops discarding, so the guard fires on its own test',
        path=MEMO,
        old="""    public static function forget(): void
    {
        self::$mismatches = [];
        self::$themesThatRendered = [];
    }""",
        new="""    public static function forget(): void
    {
    }""",
        test_file=GUARD_TEST,
        filter='test_two_themes_without_a_flush_render_the_wrong_one',
    ),

    # ==========================================================================================
    # the two repaired files -- both of these deletions SURVIVED before this slice
    # ==========================================================================================
    Mutation(
        name='6. the keyboard matrix stops clearing the memo and measures one theme six times',
        path=KEYBOARD,
        old="""        $this->app['view']->getFinder()->flush();

        return $this->get("/{$theme}-{$lang}/{$path}");""",
        new="""        return $this->get("/{$theme}-{$lang}/{$path}");""",
        test_file=KEYBOARD,
        filter='test_the_captures_of_a_surface_are_not_all_the_same_document',
    ),
    Mutation(
        name='7. the collection slot page helper stops clearing the memo -- the original defect',
        path=SLOT_TEST,
        old="""        $this->app['view']->getFinder()->flush();

        $response = $this->get($path);""",
        new="""        $response = $this->get($path);""",
        test_file=SLOT_TEST,
        filter='test_every_theme_renders_a_home_placement',
    ),
]

if __name__ == '__main__':
    # `sys.exit`: the registered-roster gate reads this status, and a bare `check(...)`
    # threw it away -- a dead anchor printed "proves NOTHING" into a gate that read 0.
    if '--check' in sys.argv:
        sys.exit(check(MUTATIONS))

    sys.exit(run(MUTATIONS, command=['vendor/bin/phpunit']))
