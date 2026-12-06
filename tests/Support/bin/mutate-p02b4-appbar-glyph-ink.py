#!/usr/bin/env python3
"""
`P02-B4` step 2 / `P2.5-APPBAR-INK` — PROVE `AppbarGlyphInkTest` CATCHES WHAT IT CLAIMS.

The repair is four lines of markup and one CSS rule, and nearly every way of getting it wrong
leaves something that looks finished:

  1. A LITERAL INK COMES BACK. The safe set is `none` and `currentColor`; a hex ink in themed
     chrome must be refused whatever its value, because `#060606` arrived here by paste and the
     next one will too.

  2. THE `polyline` LINE IS DROPPED FROM THE RULE. This is the mutation that matters most: it
     leaves the Store Link glyph's roofline at 1.42:1 in dark while the two paths around it are
     repaired, which reads worse on screen than repairing none of it. It is also exactly the
     mistake the HOST made, so it is the mistake a reader copying the host's selector would make.

  3. THE SCOPE CLASS GOES ON THE FILLED GLYPH. `stroke: currentColor` on a path that asked for no
     stroke paints a 1px outline (the initial `stroke-width` is 1), so the operator's Clear Cache
     icon would gain an outline as a side effect of a colour fix. A grep for the class cannot
     tell this from correct.

  4. THE SCOPE CLASS IS DROPPED FROM A STROKED GLYPH. The markup still says
     `stroke="currentColor"` and reads as done; the host's dark declaration beats the attribute
     and the glyph still paints #808191. This is the state the ACCOUNT glyph was already in
     before this slice, so it is not hypothetical.

  5. `!important` IS ADDED. The rule wins on specificity and does not need one; an `!important`
     would outrank any later hover or focus treatment for the same glyphs.

  6. A DEAD UTILITY CLASS COMES BACK. `w-4 h-4` styled nothing (no admin sheet defines it) and
     `mr-3` is additionally physical. Both are invisible defects and both are easy to re-paste.

  7. THE FOREIGN BUILD METADATA COMES BACK. Eighteen attributes naming a React source tree that
     is not in this repository, shipped on every merchant page.

  8. THE TOKEN PREMISE IS WRONG. Every figure in the file is arithmetic over two constants; if one
     stops matching the declared token the whole measurement is about a colour the product does
     not use, and the premise case must say so rather than the figures quietly agreeing with
     themselves.

    python3 tests/Support/bin/mutate-p02b4-appbar-glyph-ink.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main   # noqa: E402

TEST = 'tests/Unit/Ui/AppbarGlyphInkTest.php'
HEADER = 'resources/views/partision/header.blade.php'
DS = 'public/css/store-syria-ds.css'

MUTATIONS = [
    Mutation(
        name='1. a literal ink returns to the POS glyph',
        path=HEADER,
        old='''title="{{ __('POS') }}" aria-label="{{ __('POS') }}" class="dash-head-link cust-btn h-100 ">
                           <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor"''',
        new='''title="{{ __('POS') }}" aria-label="{{ __('POS') }}" class="dash-head-link cust-btn h-100 ">
                           <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#060606"''',
        test_file=TEST,
        filter='test_no_header_glyph_carries_a_hard_coded_ink',
    ),
    Mutation(
        name='2. `polyline` is dropped from the rule, as the HOST itself dropped it',
        path=DS,
        old='.ss-appbar .dash-head-link svg.ss-appbar__glyph polyline {\n    stroke: currentColor;',
        new='.ss-appbar .dash-head-link svg.ss-appbar__glyph-unused {\n    stroke: currentColor;',
        test_file=TEST,
        filter='test_the_stroked_glyphs_defeat_the_hosts_dark_literal',
    ),
    Mutation(
        name='3. the scope class goes on the FILLED glyph, outlining it',
        path=HEADER,
        old='<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16">',
        new='<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16" class="ss-appbar__glyph">',
        test_file=TEST,
        filter='test_the_scope_class_is_on_the_stroked_glyphs_only',
    ),
    Mutation(
        name='4. a stroked glyph loses the class: markup reads done, host still wins',
        path=HEADER,
        old='''title="{{ __('Store Link') }}" aria-label="{{ __('Store Link') }}" class="dash-head-link cust-btn">
                           <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="ss-appbar__glyph">''',
        new='''title="{{ __('Store Link') }}" aria-label="{{ __('Store Link') }}" class="dash-head-link cust-btn">
                           <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">''',
        test_file=TEST,
        filter='test_the_scope_class_is_on_the_stroked_glyphs_only',
    ),
    Mutation(
        name='5. `!important` is added to the scoped rule',
        path=DS,
        old='.ss-appbar .dash-head-link svg.ss-appbar__glyph polyline {\n    stroke: currentColor;\n}',
        new='.ss-appbar .dash-head-link svg.ss-appbar__glyph polyline {\n    stroke: currentColor !important;\n}',
        test_file=TEST,
        filter='test_the_stroked_glyphs_defeat_the_hosts_dark_literal',
    ),
    Mutation(
        name='6. a dead Tailwind utility is pasted back onto a glyph',
        path=HEADER,
        old='class="ss-appbar__glyph"><circle cx="12" cy="12" r="10"></circle>',
        new='class="ss-appbar__glyph w-4 h-4"><circle cx="12" cy="12" r="10"></circle>',
        test_file=TEST,
        filter='test_the_header_glyphs_carry_no_dead_utility_classes',
    ),
    Mutation(
        name='7. the foreign build metadata returns',
        path=HEADER,
        old='class="ss-appbar__glyph"><circle cx="12" cy="12" r="10"></circle><line x1="2"',
        new='class="ss-appbar__glyph" data-replit-metadata="client/src/components/icons/CustomIcons.tsx:14:4"><circle cx="12" cy="12" r="10"></circle><line x1="2"',
        test_file=TEST,
        filter='test_no_first_party_view_ships_foreign_build_metadata',
    ),
    Mutation(
        name='8. the dark muted token stops being the colour every figure is computed from',
        path=DS,
        old='    --ss-fg-muted:  #a7abb2;',
        new='    --ss-fg-muted:  #a7abb3;',
        test_file=TEST,
        filter='test_premise_the_token_values_this_test_computes_with_are_the_declared_ones',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
