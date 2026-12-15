#!/usr/bin/env python3
"""
PROVE `MerchantFocusIndicatorContrastTest` CATCHES WHAT IT CLAIMS.

That file's conclusion is a NEGATIVE: the merchant admin does NOT have the storefront's
single-colour focus defect, so the focus layer is left unchanged. A test whose finding is "nothing
to do here" is the easiest kind to write vacuously, and the most expensive to be wrong about --
"we measured it and it was fine" is what a reader will quote in six months. So each limb of the
argument is broken on purpose:

  1-2. THE ARITHMETIC. The whole margin is 3.56:1, in light mode, on the host theme's dark
       sidebar. Mutation 1 moves the ring primitive far enough to cross 3:1 and must be refused by
       the threshold; mutation 2 moves it a little, which keeps every ratio above 3:1 and must
       still be refused by the quoted figures -- because a token drifting while still passing is
       exactly how the margin would be eaten without anybody deciding to eat it.

  3. THE GEOMETRY, which is the actual reason the answer is no: a POSITIVE `outline-offset` means
     the ring is painted on the PARENT's surface, never on the focused element's own background --
     and the merchant's configurable colour only ever reaches element backgrounds. Mutation 3 gives
     another rule a negative offset, which silently moves it outside that argument.

  4. ONE TOKEN CARRIES EVERY RING. Mutation 4 hard-codes a colour on one rule, which is outside
     the measurement even if the colour happens to be fine.

  5. THE CONTAINMENT CENSUS. Mutation 5 puts a brand-painted class on a first-party container that
     really does hold a focusable, which is the one geometry in which an admin ring IS drawn on an
     arbitrary colour.

  6-7. THE PREMISES. If the merchant colour were restricted to the ten named swatches, or the
     layout stopped printing it, the censuses would be guarding nothing -- and they would still
     pass. Both premises are broken.

  8. THE SUBSTITUTE INDICATOR. The command palette input has `outline: none` and a brand-coloured
     bottom border instead; mutation 8 puts that border on the neutral border token, which is the
     change a reader makes while "tidying" and which leaves the palette with no visible focus.

    python3 tests/Support/bin/mutate-merchant-focus-indicator.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run   # noqa: E402

TEST = 'tests/Unit/Ui/MerchantFocusIndicatorContrastTest.php'
DS = 'public/css/store-syria-ds.css'

MUTATIONS = [
    Mutation(
        name='1. the ring primitive lightens until it fails 3:1 on the host sidebar',
        path=DS,
        old='--ss-blue-500: #4f77c0;',
        new='--ss-blue-500: #2b3f66;',
        test_file=TEST,
        filter='test_the_focus_ring_clears_three_to_one_against_every_surface_it_is_drawn_on',
    ),
    Mutation(
        name='2. the ring primitive drifts while still passing, so only the quoted figure says so',
        path=DS,
        old='--ss-blue-500: #4f77c0;',
        new='--ss-blue-500: #4a71b8;',
        test_file=TEST,
        filter='test_the_focus_ring_clears_three_to_one_against_every_surface_it_is_drawn_on',
    ),
    Mutation(
        name='3. a second focus rule takes a NEGATIVE offset, leaving the geometry argument',
        path=DS,
        old='.ss-kanban__card:focus-visible',
        new='.ss-kanban__card:focus-visible-unused { outline-offset: -2px; }\n.ss-kanban__card:focus-visible',
        test_file=TEST,
        filter='test_the_only_negative_focus_offset_is_the_one_whose_backgrounds_are_measured',
    ),
    Mutation(
        name='4. one focus rule hard-codes its colour instead of taking the token',
        path=DS,
        old='.ss-brandmark:focus-visible',
        new='.ss-brandmark:focus-visible-unused { outline: 2px solid #4f77c0; }\n.ss-brandmark:focus-visible',
        test_file=TEST,
        filter='test_premise_every_first_party_focus_rule_takes_its_colour_from_the_token',
    ),
    Mutation(
        name='5. a first-party container that holds a focusable becomes brand-painted',
        path='resources/views/order/show.blade.php',
        old='<dl class="ss-deflist">',
        new='<dl class="ss-deflist bg-primary">',
        test_file=TEST,
        filter='test_no_first_party_view_puts_a_focusable_inside_a_brand_coloured_container',
    ),
    Mutation(
        name='6. the merchant colour is narrowed to the ten swatches, so the censuses guard nothing',
        path='app/Support/Branding/StoreColour.php',
        old='|| RichText::cssColor($value) !== null',
        new='',
        test_file=TEST,
        filter='test_premise_the_merchant_panel_colour_can_be_an_arbitrary_css_colour',
    ),
    Mutation(
        name='7. the admin layout stops printing the merchant colour at all',
        path='resources/views/layouts/app.blade.php',
        old='            --color-customColor:',
        new='            --color-customColorUnused:',
        test_file=TEST,
        filter='test_premise_the_merchant_panel_colour_can_be_an_arbitrary_css_colour',
    ),
    Mutation(
        name='8. the command input keeps `outline: none` and loses its brand border',
        path=DS,
        old='.ss-command__input:focus-visible { outline: none; border-block-end-color: var(--ss-border-brand); }',
        new='.ss-command__input:focus-visible { outline: none; border-block-end-color: var(--ss-border); }',
        test_file=TEST,
        filter='test_the_command_inputs_substitute_indicator_clears_three_to_one',
    ),
]

if __name__ == '__main__':
    raise SystemExit(run(MUTATIONS))
