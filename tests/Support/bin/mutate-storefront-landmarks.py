#!/usr/bin/env python3
"""
MUTATION RUN for `StorefrontLandmarkAndHeadingOrderTest`.

    python3 tests/Support/bin/mutate-storefront-landmarks.py

The test is a SOURCE census over five Blade files, and a source census is the kind of instrument
that passes most easily for the wrong reason: a regex that matches nothing, a rule scoped to a file
rather than to a block, an assertion satisfied by prose ABOUT the markup rather than by the markup.
Each mutation below is a way the measured defect could come back, applied one at a time.

TWO OF THESE EXIST BECAUSE THEY ALREADY HAPPENED HERE.

  * `note_says_h4` -- the Blade notes added with this fix originally quoted the tags they describe.
    A regex in the bounding-box measurement script flipped `h2` to `h4` and reported THREE matches
    in a file holding ONE real heading. The comment prose was two of them. This mutation puts the
    angle-bracketed form back inside a comment and asserts the test does NOT fail: the test strips
    `{{-- --}}` before counting, so a comment must be unable to break it. Declared `survives`, with
    the reasoning here rather than in a list of unexplained survivors.

  * `section_without_label` -- a `section` with no accessible name has role `generic`, not
    `region`, so it is NOT a landmark and the axe finding comes straight back. The element would
    look right in a diff and render identically. Only the `aria-label` assertion sees it.
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Ui/StorefrontLandmarkAndHeadingOrderTest.php'

FOOTER = 'themes/%s/views/front_end/partison/footer.blade.php'
ANNOUNCE = 'themes/%s/views/front_end/partison/announcement.blade.php'

MUTATIONS = [
    # ---- heading-order: the rank creeping back, in each theme independently ----------------
    Mutation(
        name='stylique footer column title back to h4',
        path=FOOTER % 'stylique',
        old='<h2 class="text-lg font-semibold mb-4">{{ $footer_menu->title }}</h2>',
        new='<h4 class="text-lg font-semibold mb-4">{{ $footer_menu->title }}</h4>',
        test_file=TEST,
        filter='no_storefront_footer_heading_skips_a_level',
    ),
    Mutation(
        name='techzonix footer contact title back to h4',
        path=FOOTER % 'techzonix',
        old="<h2 class=\"text-lg font-semibold mb-4\">{{ $themeSettings['footer_contact_title'] ?? '' }}</h2>",
        new="<h4 class=\"text-lg font-semibold mb-4\">{{ $themeSettings['footer_contact_title'] ?? '' }}</h4>",
        test_file=TEST,
        filter='no_storefront_footer_heading_skips_a_level',
    ),
    Mutation(
        name='greentic footer contact title back to h4',
        path=FOOTER % 'greentic',
        old="<h2 class=\"font-semibold text-lg mb-4\">{{ $themeSettings['footer_contact_title'] ?? '' }}</h2>",
        new="<h4 class=\"font-semibold text-lg mb-4\">{{ $themeSettings['footer_contact_title'] ?? '' }}</h4>",
        test_file=TEST,
        filter='no_storefront_footer_heading_skips_a_level',
    ),
    # A heading that keeps its rank but loses its size utility: inert to the heading-order rule
    # and NOT inert in the product, because preflight would leave it at body size.
    Mutation(
        name='techzonix footer heading loses its size class',
        path=FOOTER % 'techzonix',
        old='<h2 class="text-lg font-semibold mb-4">{{ $footer_menu->title ?? \'\' }}</h2>',
        new='<h2 class="font-semibold mb-4">{{ $footer_menu->title ?? \'\' }}</h2>',
        test_file=TEST,
        filter='every_footer_heading_carries_its_own_size_utility',
    ),
    # ---- region: the four ways the landmark could be undone ---------------------------------
    Mutation(
        name='techzonix announcement root back to a plain div',
        path=ANNOUNCE % 'techzonix',
        old='<section class="announcement-bar bg-primary',
        new='<div class="announcement-bar bg-primary',
        test_file=TEST,
        filter='the_announcement_bar_is_a_named_landmark',
    ),
    Mutation(
        name='greentic announcement root back to a plain div',
        path=ANNOUNCE % 'greentic',
        old='<section class="announcement-bar bg-white',
        new='<div class="announcement-bar bg-white',
        test_file=TEST,
        filter='the_announcement_bar_is_a_named_landmark',
    ),
    Mutation(
        name='techzonix announcement section loses its accessible name',
        path=ANNOUNCE % 'techzonix',
        old='    aria-label="{{ __(\'Announcements\') }}">',
        new='>',
        test_file=TEST,
        filter='the_announcement_bar_is_a_named_landmark',
    ),
    Mutation(
        name='greentic announcement name hard-coded in English',
        path=ANNOUNCE % 'greentic',
        old='    aria-label="{{ __(\'Announcements\') }}">',
        new='    aria-label="Announcements">',
        test_file=TEST,
        filter='the_announcement_bar_is_a_named_landmark',
    ),
    Mutation(
        name='techzonix announcement becomes a second banner',
        path=ANNOUNCE % 'techzonix',
        old='<section class="announcement-bar bg-primary',
        new='<header class="announcement-bar bg-primary',
        test_file=TEST,
        filter='the_announcement_bar_is_a_named_landmark',
    ),
    # ---- the fix-by-deletion route -----------------------------------------------------------
    Mutation(
        name='greentic layout stops including the announcement bar',
        path='themes/greentic/views/front_end/layouts/app.blade.php',
        old="@include('front_end.partison.announcement')",
        new="{{-- removed --}}",
        test_file=TEST,
        filter='the_layout_still_includes_the_announcement_bar',
    ),
    # ---- the premise: a census that reads nothing passes everything --------------------------
    Mutation(
        name='stylique footer loses its contentinfo landmark',
        path=FOOTER % 'stylique',
        old='<footer class="bg-gray-900 text-white pt-12 pb-8 site-footer">',
        new='<div class="bg-gray-900 text-white pt-12 pb-8 site-footer">',
        test_file=TEST,
        filter='premise_the_subject_files_exist_and_carry_markup',
    ),
    # ---- the fixture coverage ratchet --------------------------------------------------------
    # The defect this one guards is the quiet kind: a store the matrix drives with nothing in its
    # catalogue renders an empty grid, which PASSES every rule about a product card. Coverage goes
    # down and the finding count goes down with it, so the number moves the reassuring way.
    Mutation(
        name='the themeless store loses its catalogue again',
        path='docs/development/phase-3/tools/seed-storefront-fixture.php',
        old='    THEMELESS_SLUG => [\'uploads/{id}/p3fixt\', [',
        new='    \'p3fixt-removed\' => [\'uploads/{id}/p3fixt\', [',
        test_file='tests/Unit/Ui/StorefrontThemeCoverageTest.php',
        filter='test_every_store_the_accessibility_matrix_drives_has_a_catalogue',
    ),
    # ---- the comment trap, asserted in the direction that matters ----------------------------
    Mutation(
        name='note_says_h4: a Blade comment quoting the old tag must not break the census',
        path=FOOTER % 'stylique',
        old='THE COLUMN TITLES ARE `h2`, NOT `h4`.',
        new='THE COLUMN TITLES ARE <h2>, NOT <h4>.',
        test_file=TEST,
        filter='no_storefront_footer_heading_skips_a_level',
        expected='survives',
    ),
]

if __name__ == '__main__':
    os.chdir(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))
    sys.exit(run(MUTATIONS))
