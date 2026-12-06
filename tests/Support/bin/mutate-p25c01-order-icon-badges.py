#!/usr/bin/env python3
"""
`P2.5-C-01` (D-41) — PROVE `OrderScreenIconBadgeTest` CATCHES WHAT IT CLAIMS.

The file makes six claims about two screens nobody in this session has opened in a browser, which
is exactly the situation where a green source census is worth least and a mutation roster worth
most. Each claim has a way of being satisfied for the wrong reason:

  1. THE BADGE CARRIES NO LITERAL COLOUR. The assertion is scoped to the badge ELEMENT, because a
     whole-file search on 1,900 lines of order markup answers "does a hex exist anywhere" -- the
     failure mode `CLAUDE.md` §3 records a 44px-target mutation surviving. Mutation 1 puts the
     original `#E8F8FF` back on the tile and nowhere else.

  2. THE PRESENTATION-ATTRIBUTE CENSUS IS DEFAULT-DENY OVER THE WHOLE VIEW TREE, so mutation 2
     reintroduces the defect in a DIFFERENT view from the one it was found in. A census keyed on
     the two files it was written for would pass.

  3. THE COMPONENT IS TOKEN-DRIVEN, and mutation 3 is the obvious "fix" a reader in a hurry makes:
     hard-code the light-mode tint on the component itself. It reads as tidier and it is the whole
     defect, one layer further in.

  4. A TOKEN HAS A VALUE IN EVERY SCHEME. Mutation 4 removes the LIGHT declaration rather than the
     dark one, which is the direction that fails quietly: `var(--ss-info-bg)` still resolves in
     dark, so a dark-mode screenshot would look right and the light one would lose its tint.

  5. THE STROKE RULE IS NARROWED ON PURPOSE. Mutation 5 widens it back to the element list, which
     is what the first draft had: the address pin gains a stroke it never declared and thickens,
     in a direction no instrument here can see. A test that did not pin the narrowing would let a
     future tidy-up undo it.

  6. THE QUOTED CONTRAST FIGURES ARE ARITHMETIC. Mutation 6 moves a primitive, and 7 puts a
     hard-coded ink back in the glyph markup.

    python3 tests/Support/bin/mutate-p25c01-order-icon-badges.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run   # noqa: E402

TEST = 'tests/Unit/Ui/OrderScreenIconBadgeTest.php'

# The RENDER limb. A source census proves the markup is written; only this one proves it is on the
# page. Mutations 9 and 10 are aimed at it specifically, because a census and a render harness fail
# for different reasons: a Blade that emitted the class through a variable would satisfy the census
# and lose it here, and a region moved inside an `@permission` would satisfy both until the
# permission changed.
RENDER = 'tests/Feature/Merchant/OrderScreenIconBadgeRendersTest.php'
REFUND_RENDER = 'tests/Feature/Merchant/RefundDetailsScreenRendersTest.php'

VIEW = 'resources/views/order/view.blade.php'
REFUND = 'resources/views/order/refund_details.blade.php'
DS = 'public/css/store-syria-ds.css'

MUTATIONS = [
    Mutation(
        name='1. the info tile goes back to its hard-coded #E8F8FF, on the element only',
        path=VIEW,
        old='<div class="ss-iconbadge ss-iconbadge--info" aria-hidden="true">',
        new='<div class="ss-iconbadge" style="background-color: #E8F8FF;" aria-hidden="true">',
        test_file=TEST,
        filter='test_both_order_screens_draw_their_glyph_tiles_from_the_component',
    ),
    Mutation(
        name='2. a DIFFERENT view voids a presentation attribute with !important',
        path=REFUND,
        old='17.5 8.25Z" fill="currentColor"/>',
        new='17.5 8.25Z" fill="#002332 !important"/>',
        test_file=TEST,
        filter='test_no_view_voids_an_svg_presentation_attribute_with_important',
    ),
    Mutation(
        name='3. the component hard-codes the light-mode tint it was written to remove',
        path=DS,
        old='.ss-iconbadge--info {\n    background: var(--ss-info-bg);\n    color: var(--ss-info-fg);\n}',
        new='.ss-iconbadge--info {\n    background: #E8F8FF;\n    color: #002332;\n}',
        test_file=TEST,
        filter='test_the_component_is_token_driven_in_every_scheme',
    ),
    Mutation(
        name='4. the LIGHT declaration of --ss-info-bg disappears, so only dark resolves',
        path=DS,
        old='    --ss-info-bg:    var(--ss-indigo-50);',
        new='    --ss-info-bg-unused:    var(--ss-indigo-50);',
        test_file=TEST,
        filter='test_the_component_is_token_driven_in_every_scheme',
    ),
    Mutation(
        name='5. the stroke rule is widened back, giving the address pin a stroke it never had',
        path=DS,
        old='.ss-iconbadge svg [stroke] {\n    stroke: currentColor;\n}',
        new='.ss-iconbadge svg path,\n.ss-iconbadge svg circle {\n    stroke: currentColor;\n}',
        test_file=TEST,
        filter='test_premise_the_pin_is_a_pure_fill_and_the_card_is_stroked',
    ),
    Mutation(
        name='6. a primitive moves, so the quoted 8.28:1 is no longer the arithmetic',
        path=DS,
        old='--ss-indigo-800: #3f3a8f;',
        new='--ss-indigo-800: #6f6abf;',
        test_file=TEST,
        filter='test_the_quoted_contrast_figures_are_the_arithmetic',
    ),
    Mutation(
        name='7. the glyph markup names a colour again, while the CSS keeps repainting it',
        path=VIEW,
        old='17.5 8.25Z" fill="currentColor"></path>',
        new='17.5 8.25Z" fill="#002332"></path>',
        test_file=TEST,
        filter='test_the_glyph_markup_does_not_name_a_colour_it_no_longer_paints',
    ),
    Mutation(
        name='8. the decorative tile stops being hidden from assistive technology',
        path=REFUND,
        old='<div class="ss-iconbadge ss-iconbadge--danger" aria-hidden="true">',
        new='<div class="ss-iconbadge ss-iconbadge--danger">',
        test_file=TEST,
        filter='test_both_order_screens_draw_their_glyph_tiles_from_the_component',
    ),
    Mutation(
        name='9. the danger tile loses its variant class, so the RENDERED page has one tile',
        path=VIEW,
        old='<div class="ss-iconbadge ss-iconbadge--danger" aria-hidden="true">',
        new='<div class="ss-iconbadge" aria-hidden="true">',
        test_file=RENDER,
        filter='test_both_glyph_tiles_render_in_both_directions_and_both_schemes',
    ),
    Mutation(
        name='10. the voided presentation attribute comes back, measured on the RENDERED bytes',
        path=VIEW,
        old='25.9175 10.98Z" fill="currentColor" stroke="currentColor" stroke-width="0.04" />',
        new='25.9175 10.98Z" fill="#D80027 !important" stroke="currentColor" stroke-width="0.04" />',
        test_file=RENDER,
        filter='test_both_glyph_tiles_render_in_both_directions_and_both_schemes',
    ),
    Mutation(
        name='11. the refund screen loses a tile, measured on the RENDERED page in four legs',
        path=REFUND,
        old='<div class="ss-iconbadge ss-iconbadge--info" aria-hidden="true">',
        new='<div class="ss-iconbadge" aria-hidden="true">',
        test_file=REFUND_RENDER,
        filter='test_the_refund_screen_renders_its_glyph_tiles_in_both_directions_and_schemes',
    ),
    Mutation(
        name='12. a refund-screen region heading goes untranslated, so the Arabic legs are English',
        path=REFUND,
        old="<h5 class=\"d-flex align-items-center mb-0\">{{ __('Billing Information') }}</h5>",
        new='<h5 class="d-flex align-items-center mb-0">Billing Information</h5>',
        test_file=REFUND_RENDER,
        filter='test_the_refund_screen_renders_its_glyph_tiles_in_both_directions_and_schemes',
    ),
]

if __name__ == '__main__':
    raise SystemExit(run(MUTATIONS))
