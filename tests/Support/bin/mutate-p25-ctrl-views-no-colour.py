#!/usr/bin/env python3
"""
MUTATION PROOF for `CTRL-001`'s contrast PREMISE — `ControlViewsDeclareNoColourTest`.

WHY THIS FILE NEEDS ONE MORE THAN USUAL. The test it proves is not itself a measurement: the
measurement is `evidence/control-views-contrast-2026-12-01/` (240 readings, 0 findings, four
combinations), taken in a browser that cannot run in this suite. This test exists so that the
measurement cannot go stale in silence — so a surviving mutant here means the measurement's record
would keep claiming a page the repository no longer has, which is worse than no record at all.

THE MUTANTS AIM AT THE DOOR EACH ARM IS SUPPOSED TO CLOSE, and the last four at the ways a census
of this shape passes for the wrong reason:

  - a colour spelled in a way the enumeration never thought of (`oklch(`), which is exactly why the
    style-attribute arm is by CONSTRUCTION and the value arm only second;
  - a host utility that spells no colour at all and applies one anyway (`text-danger`), which is how
    this same screen's `.btn btn-primary` came to sit at 3.65:1;
  - the view list reading NOTHING, because it is extracted from another test file by regex;
  - the markup disappearing into the comment stripper, which on a 525-line file whose first 40 lines
    are one `{{-- --}}` docblock is a live risk and not a precaution.

ONE CONTROL MUST SURVIVE AND IS NOT IN THE LIST BELOW, because `mutate.py` reports a survivor as a
failure and this one is correct behaviour: putting `#e83e8c` inside a `{{-- --}}` comment must NOT be
caught. `feature_control.blade.php`'s real docblock already contains that hex and the words
`.btn btn-primary`, as the record of the host colour it stopped using — so a census over raw bytes
fails on the prose explaining why the file is clean. It is verified by hand in the same run and the
result is printed below the table; see the README in the evidence directory.

Run from the repository root:
  python3 tests/Support/bin/mutate-p25-ctrl-views-no-colour.py
"""

import os
import subprocess
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Ui/ControlViewsDeclareNoColourTest.php'

FEATURE = 'resources/views/platform/feature_control.blade.php'
MAINT = 'resources/views/platform/maintenance.blade.php'
NOTICE = 'resources/views/components/ss/maintenance-notice.blade.php'
CENSUS = 'tests/Unit/Control/FeatureControlMessagesAreDeclaredTest.php'

LIST = 'test_the_three_control_views_are_the_ones_this_file_measures'
INLINE = 'test_no_control_view_carries_a_style_attribute_or_a_style_block'
VALUE = 'test_no_control_view_names_a_colour_value'
CLASSES = 'test_every_class_a_control_view_uses_comes_from_the_safe_set'
PREMISE = 'test_the_scan_reads_real_markup_from_each_view'

MUTATIONS = [
    # ---- the inline door, closed by construction ----------------------------------------------
    Mutation(
        name='the feature-control screen sets a colour in a style attribute',
        path=FEATURE,
        old='<div class="ss-feature-control">',
        new='<div class="ss-feature-control" style="color:#333">',
        test_file=TEST,
        filter=INLINE,
    ),
    Mutation(
        name='the maintenance screen ships its own <style> block',
        path=MAINT,
        old='<div class="ss-maintenance-admin">',
        new='<style>.ss-maintenance-admin{color:#333}</style>\n<div class="ss-maintenance-admin">',
        test_file=TEST,
        filter=INLINE,
    ),
    # ---- a colour named outside a style attribute ---------------------------------------------
    Mutation(
        name='a hex colour reaches the notice component as real markup, not prose',
        path=NOTICE,
        old="<p class=\"ss-maintenance-notice__body mb-2\">{{ $announcement['body'] }}</p>",
        new="<p class=\"ss-maintenance-notice__body mb-2\" data-tint=\"#e83e8c\">"
            "{{ $announcement['body'] }}</p>",
        test_file=TEST,
        filter=VALUE,
    ),
    Mutation(
        name='A COLOUR FUNCTION THE ENUMERATION WOULD NOT HAVE HAD IN 2023 (oklch)',
        path=MAINT,
        old='<div class="ss-maintenance-admin">',
        new='<div class="ss-maintenance-admin" data-accent="oklch(55% 0.2 250)">',
        test_file=TEST,
        filter=VALUE,
    ),
    Mutation(
        name="the screen pushes its own stylesheet block (@push('css'))",
        path=FEATURE,
        old='<div class="ss-feature-control">',
        new="@push('css')\n<link rel=\"stylesheet\" href=\"/x.css\">\n@endpush\n"
            '<div class="ss-feature-control">',
        test_file=TEST,
        filter=VALUE,
    ),
    # ---- a host utility: no colour SPELLED, a colour APPLIED ----------------------------------
    Mutation(
        name='a host colour utility arrives on the notice (text-danger: the 3.65:1 shape)',
        path=NOTICE,
        old='<h2 class="h6 mb-2">',
        new='<h2 class="h6 mb-2 text-danger">',
        test_file=TEST,
        filter=CLASSES,
    ),
    Mutation(
        name='the design-system button is replaced by the host button it was measured against',
        path=FEATURE,
        old='''<button type="submit" class="ss-btn ss-btn--primary">{{ __('Declare') }}</button>''',
        new='''<button type="submit" class="btn btn-primary">{{ __('Declare') }}</button>''',
        test_file=TEST,
        filter=CLASSES,
    ),
    Mutation(
        name='a host background utility on the feature-control wrapper',
        path=FEATURE,
        old='<div class="ss-feature-control">',
        new='<div class="ss-feature-control bg-light">',
        test_file=TEST,
        filter=CLASSES,
    ),
    # ---- the list, and the scan, reading nothing ----------------------------------------------
    Mutation(
        name='A FOURTH CONTROL VIEW IS ADDED TO THE SURFACE AND NOBODY MEASURES IT',
        path=CENSUS,
        old="        'resources/views/platform/maintenance.blade.php',",
        new="        'resources/views/platform/maintenance.blade.php',\n"
            "        'resources/views/platform/maintenance_unmeasured.blade.php',",
        test_file=TEST,
        filter=LIST,
    ),
    Mutation(
        name='a measured view leaves the surface, so the evidence names a file nothing tracks',
        path=CENSUS,
        old="        'resources/views/components/ss/maintenance-notice.blade.php',",
        new='',
        test_file=TEST,
        filter=LIST,
    ),
    # THIS ONE SURVIVED THE PREMISE ARM'S FIRST DRAFT, which asserted that SOME `ss-` class
    # survived stripping, per file: two other elements in the notice still carried one, so the
    # assertion answered "does this string exist anywhere in the file" -- CLAUDE.md's "scope every
    # assertion to the block", met again. The premise now carries a measured class-attribute floor
    # per file, and this mutant is re-aimed at the arm whose job it actually is: `alert alert-info`
    # is not in the class safe set.
    Mutation(
        name='the notice is rewritten in host alert classes (the whole-file assertion trap)',
        path=NOTICE,
        old='<section class="ss-maintenance-notice mb-4"',
        new='<section class="alert alert-info mb-4"',
        test_file=TEST,
        filter=CLASSES,
    ),
    # ---- the premise itself: the stripper eating the markup, which is what a floor catches ----
    Mutation(
        name='THE STRIPPER EATS THE NOTICE: its markup is opened as a `{{-- --}}` comment',
        path=NOTICE,
        old='    <section class="ss-maintenance-notice mb-4"',
        new='    {{-- <section class="ss-maintenance-notice mb-4"',
        test_file=TEST,
        filter=PREMISE,
    ),
    Mutation(
        name='the notice stops taking its severity tone from the design-system badge component',
        path=NOTICE,
        old='<x-ss.status-badge :tone=',
        new='<span class="ss-badge" data-tone=',
        test_file=TEST,
        filter='test_the_notice_takes_its_severity_colour_from_the_design_system_component',
    ),
]


def control_that_must_survive() -> bool:
    """A hex inside a `{{-- --}}` comment must NOT be caught. Verified by hand, because
    `mutate.py` treats a survivor as a failure and this survival is the requirement."""
    source = open(FEATURE).read()
    anchor = '<div class="ss-feature-control">'
    assert source.count(anchor) == 1, 'anchor is not unique'
    mutated = source.replace(
        anchor,
        '{{-- a note recording that #e83e8c and .btn btn-primary were REMOVED from here --}}\n'
        + anchor,
        1,
    )
    stat = os.stat(FEATURE)

    try:
        open(FEATURE, 'w').write(mutated)
        os.utime(FEATURE, (stat.st_atime, stat.st_mtime))
        subprocess.run(['php', 'artisan', 'view:clear'], capture_output=True)
        done = subprocess.run(
            ['php', 'artisan', 'test', TEST],
            capture_output=True, text=True, timeout=300,
        )
    finally:
        open(FEATURE, 'w').write(source)
        os.utime(FEATURE, (stat.st_atime, stat.st_mtime))
        subprocess.run(['php', 'artisan', 'view:clear'], capture_output=True)

    if 'Tests:' not in done.stdout:
        print('CONTROL DID NOT RUN -- no "Tests:" line, so its result means nothing')
        print(done.stdout[-1500:])
        return False

    survived = ' failed' not in done.stdout
    print(
        '\nMUST-SURVIVE CONTROL: a hex and a host class inside a `{{-- --}}` comment -- '
        + ('SURVIVED, correctly: comments are stripped before the census reads a byte.'
           if survived else
           'CAUGHT, WRONGLY: the census is reading its subject\'s comments, which is the trap '
           'CLAUDE.md records nine instances of. The ratchet would fail on prose explaining why '
           'the file is clean.')
    )

    return survived


if __name__ == '__main__':
    code = run(MUTATIONS)
    code = 0 if (control_that_must_survive() and code == 0) else 1
    sys.exit(code)
