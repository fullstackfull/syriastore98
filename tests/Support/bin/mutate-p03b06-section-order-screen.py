#!/usr/bin/env python3
"""
`P03-B-06` / owner question `I18` — THE REORDER SCREEN'S SECTION LIST. Mutation roster.
==================================================================================================

Every case in `ThemeSectionOrderScreenOffersRealSectionsTest` and the two new cases in
`StorefrontSectionOrderPermutationTest` passed on their first run, because the change was written
before them. This project's TDD rule is stricter than "the test ran": revert the fix and confirm
the test fails again. This roster is that step, made repeatable.

WHY THIS SLICE NEEDED IT MORE THAN MOST. The defect being closed had NO SYMPTOM —
`StorefrontSectionOrder::permute()` drops a token naming no block, so the old screen offered four
rows that did nothing and reported success when they were dragged. A test for "the list is right"
is therefore the only instrument there is, and a test for an invisible defect is the easiest kind
to write so that it passes for the wrong reason: the list has to be pinned by NAME, from the DOM,
after the whole seed-plus-fallback chain has run.

THE CHAIN THAT PRODUCES THE LIST HAS FOUR LINKS, and a mutation here for each:

  1. `ThemeCustomizeController::changeOrder()` seeds `$orders` from the catalogue
  2. `order.blade.php`'s `if (empty($orders)) { $orders = $page['orders']; }` is the FALLBACK, left
     in place for a theme the catalogue does not know — so mutation 1 does not blank the screen, it
     puts `pages.json`'s wrong string back, which is the real regression to detect
  3. `pages.json`'s `is_order` decides whether the page is offered at all (greentic's half)
  4. `StorefrontSectionOrder::SECTIONS` is the statement both the screen and the storefront read

WHAT IS DELIBERATELY NOT HERE. No mutation touches `permute()` itself: its clauses are
`StorefrontSectionOrderPermutationTest`'s and were already guarded before this slice.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

CONTROLLER = 'app/Http/Controllers/ThemeCustomizeController.php'
CATALOGUE = 'app/Support/Theme/StorefrontSectionOrder.php'
GREENTIC_PAGES = 'themes/greentic/theme_json/pages.json'
STYLIQUE_TEMPLATE = 'themes/stylique/views/main_file.blade.php'

SCREEN = 'tests/Feature/Theme/ThemeSectionOrderScreenOffersRealSectionsTest.php'
PERMUTATION = 'tests/Unit/Ui/StorefrontSectionOrderPermutationTest.php'
KEYBOARD = 'tests/Feature/Theme/ThemeOrderKeyboardPathTest.php'
LABELS = 'tests/Unit/Ui/ThemeSectionLabelsAreTranslatedTest.php'
ORDER_VIEW = 'resources/views/theme_customize/order.blade.php'

SPAN_UP = (
    '<span class="ss-visually-hidden">{{ __('
    + "'Move :section up'" + ", ['section' => $sectionLabel]) }}</span>"
)

TITLE_UP = (
    'title="{{ __(' + "'Move :section up'" + ", ['section' => $sectionLabel]) }}\""
)

SEED = (
    "        if ($orders === '') {\n"
    "            $orders = implode(',', \\App\\Support\\Theme\\StorefrontSectionOrder"
    "::orderableFor($theme, (string) $slug));\n"
    "        }"
)

MUTATIONS = [
    # ------------------------------------------------------------------ link 1: the seed itself
    Mutation(
        name='the seed is removed, so the screen falls back to pages.json as it did before',
        path=CONTROLLER,
        old=SEED,
        new='        /* seed removed */',
        test_file=SCREEN,
        filter='test_each_theme_offers_its_own_sections_in_render_order',
    ),
    Mutation(
        name='the seed is removed — the phantom rows come back, by name',
        path=CONTROLLER,
        old=SEED,
        new='        /* seed removed */',
        test_file=SCREEN,
        filter='test_no_theme_offers_a_section_it_does_not_render',
    ),
    Mutation(
        name='the seed is removed — the keyboard screen is pinned to the same list',
        path=CONTROLLER,
        old=SEED,
        new='        /* seed removed */',
        test_file=KEYBOARD,
        filter='test_the_screen_renders_the_themes_own_sections',
    ),
    Mutation(
        name='the seed offers every block, including the module hook anchor',
        path=CONTROLLER,
        old='::orderableFor($theme, (string) $slug));',
        new='::blocksFor($theme, (string) $slug));',
        test_file=SCREEN,
        filter='test_each_theme_offers_its_own_sections_in_render_order',
    ),
    Mutation(
        name='the seed applies unconditionally, overwriting a store that has already saved',
        path=CONTROLLER,
        old="        if ($orders === '') {\n            $orders = implode(',', \\App\\Support",
        new="        if (true) {\n            $orders = implode(',', \\App\\Support",
        test_file=SCREEN,
        filter='test_a_saved_ordering_is_redisplayed_rather_than_reseeded',
    ),
    # ------------------------------------------------------- link 3: greentic is offered at all
    Mutation(
        name="greentic's home page loses `is_order`, so the feature disappears for that theme",
        path=GREENTIC_PAGES,
        old='"is_order": true',
        new='"is_order": false',
        test_file=SCREEN,
        filter='test_greentics_home_page_is_offered_in_the_page_navigation',
    ),
    Mutation(
        # THE FIRST VERSION OF THIS MUTATION WAS WRONG AND THE HARNESS SAID SO, which is worth
        # recording rather than quietly replacing. It emptied two tokens out of greentic's declared
        # `orders` string on the reasoning that the save would then be refused -- and it SURVIVED,
        # because `acceptableOrdering()` unions the declared string with the page's REAL section
        # keys, and `slider` and `category` are both in `home.json`. Flipping the flag to
        # `expected='survives'` would have filed a bad argument as a finding; the real mutation is
        # the one that removes the half of the union the screen now depends on.
        name='the writer validates against pages.json alone, refusing the sections the screen offers',
        path=CONTROLLER,
        old='        $acceptable = array_unique(array_merge($declared, $sections));',
        new='        $acceptable = array_unique($declared);',
        test_file=SCREEN,
        filter='test_saving_exactly_what_the_screen_offers_is_accepted',
    ),
    # --------------------------------------------------------------- link 4: the catalogue itself
    Mutation(
        name='a real stylique section is dropped from the orderable subset',
        path=CATALOGUE,
        old="                    'bestseller', 'testimonial', 'blog', 'service',\n                ],\n            ],\n        ],\n        'techzonix'",
        new="                    'bestseller', 'testimonial', 'blog',\n                ],\n            ],\n        ],\n        'techzonix'",
        test_file=SCREEN,
        filter='test_the_literals_here_are_the_catalogues_own',
    ),
    Mutation(
        name='the orderable subset leaves render order, so an untouched save would relayout the page',
        path=CATALOGUE,
        old="                'orderable' => [\n                    'slider', 'logo', 'collection', 'product', 'category',",
        new="                'orderable' => [\n                    'slider', 'collection', 'logo', 'product', 'category',",
        test_file=SCREEN,
        filter='test_saving_the_screens_own_list_leaves_the_page_sequence_unchanged',
    ),
    Mutation(
        name='the orderable subset leaves render order — the unit census says so too',
        path=CATALOGUE,
        old="                'orderable' => [\n                    'slider', 'logo', 'collection', 'product', 'category',",
        new="                'orderable' => [\n                    'slider', 'collection', 'logo', 'product', 'category',",
        test_file=PERMUTATION,
        filter='test_the_orderable_subset_is_in_render_order',
    ),
    Mutation(
        name='a theme is dropped from the catalogue, which reads as "nothing is orderable"',
        path=CATALOGUE,
        old="        'greentic' => [\n            'home' => [",
        new="        'greentic-renamed' => [\n            'home' => [",
        test_file=PERMUTATION,
        filter='test_the_catalogue_covers_every_shipped_theme',
    ),
    # ------------------------------------------------ the tie between the template and the catalogue
    Mutation(
        name='a template goes back to its own literal, so the census measures a list nothing renders',
        path=STYLIQUE_TEMPLATE,
        old="$ssBlocks = \\App\\Support\\Theme\\StorefrontSectionOrder::blocksFor('stylique', 'home');",
        new="$ssBlocks = ['slider', 'logo', 'collection', 'product', 'category', 'bestseller', 'product_list', 'testimonial', 'blog', 'service'];",
        test_file=PERMUTATION,
        filter='test_every_declared_block_is_pushed_and_every_push_is_declared',
    ),
    # ------------------------------------------- the section names a merchant reads, in both languages
    Mutation(
        name='the screen derives its row label from the token again, so the noun is always English',
        path=ORDER_VIEW,
        old="$sectionLabel = \\App\\Support\\Theme\\StorefrontSectionOrder::labelFor($sectionKey);",
        new="$sectionLabel = ucfirst(str_replace('_', ' ', $sectionKey));",
        test_file=LABELS,
        filter='test_the_order_screen_reads_the_label_map',
    ),
    Mutation(
        name='a section loses its written name, so the row shows a raw token spelling',
        path=CATALOGUE,
        old="        'bestseller_product' => 'Best sellers',\n",
        new='',
        test_file=LABELS,
        filter='test_every_section_has_the_written_english_name',
    ),
    Mutation(
        name='labelFor stops translating, so every name is English on an Arabic page',
        path=CATALOGUE,
        old='            return __(self::LABELS[$token]);',
        new='            return self::LABELS[$token];',
        test_file=LABELS,
        filter='test_every_section_has_an_arabic_name',
    ),
    Mutation(
        # THE FIRST VERSION OF THIS MUTATION SURVIVED, AND THAT SURVIVAL WAS A REAL FINDING rather
        # than a bad mutation: changing only the `title` attribute left every case in
        # `ThemeOrderKeyboardPathTest` green, because `accessibleName()` reads the visually-hidden
        # span and nothing compared the two. That is WCAG 2.5.3 (Label in Name) -- a voice-control
        # user says what they can see. The case now asserts title == accessible name, so the
        # original mutation is kept HERE, caught, and the span mutation added below it.
        name='the move controls lose the visible title that matches their accessible name',
        path=ORDER_VIEW,
        old=TITLE_UP,
        new='title="{{ __(\'Move up\') }}"',
        test_file=KEYBOARD,
        filter='test_each_move_control_names_its_direction_and_its_section',
    ),

    Mutation(
        name='the move controls stop naming the row they belong to',
        path=ORDER_VIEW,
        old=SPAN_UP,
        new='<span class="ss-visually-hidden">{{ __(\'Move up\') }}</span>',
        test_file=KEYBOARD,
        filter='test_each_move_control_names_its_direction_and_its_section',
    ),

    # --------------------------------------------------------------------- a declared equivalence
    Mutation(
        name="stylique's `pages.json` keeps its wrong `orders` string — the screen no longer reads it",
        path='themes/stylique/theme_json/pages.json',
        old='"orders": "slider,category,product,top_category',
        new='"orders": "logos,category,product,top_category',
        test_file=SCREEN,
        filter='test_each_theme_offers_its_own_sections_in_render_order',
        # DELIBERATELY EQUIVALENT, AND THE POINT OF THE WHOLE SLICE. `pages.json`'s `orders` string
        # is no longer what the screen offers: it survives only as `acceptableOrdering()`'s
        # declared half and as `order.blade.php`'s fallback for a theme the catalogue does not
        # know. So corrupting it changes nothing a stylique merchant sees, which is precisely the
        # property this slice was written to create. Filed as a survivor so that the day it starts
        # being CAUGHT, somebody reads this note and finds that the seed has been bypassed again.
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
