#!/usr/bin/env python3
"""
PROVE THE TWO P2.5 RATCHETS ADDED ON 2026-12-06 CATCH WHAT THEY CLAIM.

`BrandHuePairAcrossThemesTest` (P2.5-C-03) is another test whose conclusion is "nothing in the
sheet moves", so it needs the same treatment the focus-indicator measurement got: every limb of
the recorded disposition is broken on purpose, including the two premises that would make the
whole file guard nothing while still passing.

  1. THE PAIR IS THE MARK'S OWN TWO ANCHORS. Mutation 1 points the gradient's second stop at the
     blue, so the two stops are one hue -- the disposition's central claim ("each theme's primary
     is one of the logo's two anchors") stops being true while every CONTRAST figure still passes.

  2. SOMEBODY IMPLEMENTS THE SINGLE HUE WITHOUT RE-TAKING THE DECISION. Mutation 2 sets the dark
     brand to the same-hue tint. That is a defensible change -- it is the alternative the
     disposition costed -- but it must not land silently, because the costing is what the next
     reader will inherit.

  3. THE REFUSAL DEPENDS ON THE DARK SURFACES BEING DARK. Mutation 3 lightens the dark hover
     surface. Pinning one hue then clears 3:1 there, so the measured refusal is no longer true and
     the file must say so instead of carrying prose that was right in December.

  4. WHICH STEPS COULD SERVE AS A SAME-HUE PRIMARY. Mutation 4 lightens blue-500 until it
     qualifies, which collapses the "only as a tint, two steps lighter" leg.

  5-6. THE PREMISES. Mutation 5 moves the dark ink, which is what the 7.92:1 is measured against;
     mutation 6 takes a surface out of the dark scope, so the file would measure a LIGHT value and
     call the result a dark-mode figure. Both must be refused.

`NoEmojiAsInterfaceIconTest`'s condition-1 closure (P2.5-F-03) is proved the same way, and the
mutations are exactly the substitutions the disposition names:

  7. `display: none` becomes `opacity: 0` on the tooltip. The emoji is then rendered and in the
     accessibility tree, outside the `aria-hidden` map, while the gate's OLD assertions all pass --
     which is precisely the enforcement gap §6 recorded.

  8. The reveal class stops using `display`, so the mechanism the judgement rests on is gone.

  9. The tooltip is built inside `#map` instead of on `body`. This one must be caught because the
     stylesheet assertion's RELEVANCE depends on the tooltip being outside the aria-hidden
     subtree; if that changes, a reader has to re-derive which control is doing the work.

    python3 tests/Support/bin/mutate-p25-c03-brand-hue-and-f03-tooltip.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run   # noqa: E402

HUE = 'tests/Unit/Ui/BrandHuePairAcrossThemesTest.php'
EMOJI = 'tests/Unit/Ui/NoEmojiAsInterfaceIconTest.php'
DS = 'public/css/store-syria-ds.css'
MAPCSS = 'public/assets/css/svgMap.min.css'
MAPJS = 'public/assets/js/svgMap.min.js'

F03_CASE = 'test_the_only_library_drawn_emoji_stays_decoration_inside_an_aria_hidden_picture'

MUTATIONS = [
    Mutation(
        name='1. the gradient becomes one hue, so the theme pair is no longer the mark\'s anchors',
        path=DS,
        old='--ss-cyan-600) 100%)',
        new='--ss-blue-500) 100%)',
        test_file=HUE,
        filter='test_each_theme_s_brand_is_one_of_the_logo_s_own_two_anchors',
    ),
    Mutation(
        name='2. the dark brand becomes the same-hue tint, i.e. the costed alternative, silently',
        path=DS,
        old='--ss-brand:        var(--ss-cyan-500);',
        new='--ss-brand:        var(--ss-blue-400);',
        test_file=HUE,
        filter='test_premise_the_brand_token_really_is_a_different_hue_in_each_theme',
    ),
    Mutation(
        name='3. a dark surface lightens, so pinning one hue is no longer refused there',
        path=DS,
        old='--ss-surface-sunken: #1f232a;\n    --ss-surface-hover: #2d323b;',
        new='--ss-surface-sunken: #1f232a;\n    --ss-surface-hover: #8e949c;',
        test_file=HUE,
        filter='test_pinning_one_hue_across_both_themes_is_refused_by_the_dark_surfaces',
    ),
    Mutation(
        name='4. blue-500 lightens until a near-brand step could serve as the dark primary',
        path=DS,
        old='--ss-blue-500: #4f77c0;',
        new='--ss-blue-500: #7b9ad6;',
        test_file=HUE,
        filter='test_the_same_hue_alternative_only_qualifies_as_a_tint_two_steps_lighter',
    ),
    Mutation(
        name='5. the dark ink on the brand fill moves, so every ink figure is against another colour',
        path=DS,
        old='--ss-on-brand:     #04222a;',
        new='--ss-on-brand:     #0b121f;',
        test_file=HUE,
        filter='test_the_same_hue_alternative_only_qualifies_as_a_tint_two_steps_lighter',
    ),
    Mutation(
        name='6. a ground leaves the dark scope, so a LIGHT value would be called a dark figure',
        path=DS,
        old='--ss-surface-sunken: #1f232a;\n    --ss-surface-hover: #2d323b;',
        new='--ss-surface-sunkenx: #1f232a;\n    --ss-surface-hover: #2d323b;',
        test_file=HUE,
        filter='test_premise_the_grounds_measured_are_the_sheet_s_own_dark_tokens',
    ),
    Mutation(
        name='7. the tooltip is hidden with opacity instead of display, so the emoji is announced',
        path=MAPCSS,
        old='transform:translate(-50%,-100%);\n    display:none;',
        new='transform:translate(-50%,-100%);\n    opacity:0;',
        test_file=EMOJI,
        filter=F03_CASE,
    ),
    Mutation(
        name='8. the reveal class stops using display, so the recorded mechanism is gone',
        path=MAPCSS,
        old='.svgMap-tooltip.svgMap-active{\n    display:block\n}',
        new='.svgMap-tooltip.svgMap-active{\n    opacity:1\n}',
        test_file=EMOJI,
        filter=F03_CASE,
    ),
    Mutation(
        name='9. the tooltip moves inside #map, which changes which control hides the glyph',
        path=MAPJS,
        old='svgMap-tooltip",document.getElementsByTagName("body")[0]',
        new='svgMap-tooltip",document.getElementById("map")',
        test_file=EMOJI,
        filter=F03_CASE,
    ),
]

if __name__ == '__main__':
    raise SystemExit(run(MUTATIONS))
