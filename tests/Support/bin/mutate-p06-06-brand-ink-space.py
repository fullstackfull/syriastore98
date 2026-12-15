#!/usr/bin/env python3
"""
MUTATION PROOF for `P06-06`'s BRAND-INK COVERAGE over the whole space the colour picker can emit.

`tests/Unit/Ui/BrandInkCoversEveryPickerColourTest` makes two kinds of claim and each needs a
different kind of attack:

  - ARITHMETIC claims, which it runs itself -- the band's bounds, the worst case over every brand
    luminance, the cube scans, and the condition that no brand which already resolved an ink
    resolves a different one. These are attacked by moving a CONSTANT the test reads out of the
    layout, because that is what makes the model's arithmetic the product's arithmetic.

  - SOURCE claims, which bind that model to the shipped script. The model is PHP and the chooser is
    JavaScript, so a behavioural mutant in the script can only be caught by a premise that reads the
    script. Every parse arm and every step of the solve therefore has a mutant here, and each one
    quotes the exact text the premise asserts.

WHY THE SECOND SET IS NOT OPTIONAL, and it is the lesson the whole file exists for: a PHP model of a
JavaScript repair passes whether or not the repair is in the product. Without these mutants the suite
would report that every colour a merchant can choose clears AA while the layout had been reverted.

THE MUTANT THAT MATTERS MOST IS `THE SOLVE STEP STOPS AT A THRESHOLD BELOW AA`. Lowering 4.5 to 4.0
is the shape a reader reaches for when a loop "nearly" passes, it changes nothing a status code or a
capture would show, and it puts every brand in the band back under AA. The threshold premise must
refuse it.

Run from the repository root:
  python3 tests/Support/bin/mutate-p06-06-brand-ink-space.py            # full run
  python3 tests/Support/bin/mutate-p06-06-brand-ink-space.py --check    # anchors/filters only
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

LAYOUT = 'resources/views/layouts/app.blade.php'
PICKER = 'resources/views/setting/brand_setting.blade.php'
WRITER = 'app/Http/Controllers/SettingController.php'
STORES = 'resources/views/store/index.blade.php'

TEST = 'tests/Unit/Ui/BrandInkCoversEveryPickerColourTest.php'

T_INPUT = 'test_premise_the_screen_offers_a_colour_input_that_emits_any_six_digit_hex'
T_STORED = 'test_premise_the_handler_stores_the_posted_colour_and_the_layout_prints_it'
T_BAND = 'test_two_fixed_candidate_inks_leave_a_band_of_brands_below_aa'
T_SOLVE = 'test_premise_the_layout_solves_the_ink_when_both_candidates_miss_aa'
T_SHAPES = 'test_premise_the_layout_reads_every_shape_a_stored_colour_can_take'
T_ALPHA = 'test_an_alpha_fill_is_read_as_opaque_and_that_is_the_stated_limit'
T_GROUNDS = 'test_the_brand_as_text_clears_aa_on_both_grounds_for_every_colour_in_the_cube'

OPERATOR = 'tests/Unit/Ui/OperatorContrastSurfacesStayMeasuredTest.php'
T_STORE_CARD = 'test_the_operator_store_card_does_not_paint_the_merchant_name_in_the_raw_brand'

MUTATIONS = [
    # ---- the solve step: the repair itself -----------------------------------------------------
    Mutation(
        name='THE SOLVE STEP STOPS AT A THRESHOLD BELOW AA (4.0, the "nearly passes" edit)',
        path=LAYOUT,
        old='if (ratio(onbrand, rgb) < 4.5) {',
        new='if (ratio(onbrand, rgb) < 4.0) {',
        test_file=TEST,
        filter=T_SOLVE,
    ),
    Mutation(
        name='THE SOLVE STEP IS SWITCHED OFF while its code stays in the file',
        path=LAYOUT,
        old='if (ratio(onbrand, rgb) < 4.5) {\n                    var steps = 25;',
        new='if (false) {\n                    var steps = 25;',
        test_file=TEST,
        filter=T_SOLVE,
    ),
    Mutation(
        name='THE SOLVE LIFTS TOWARDS WHITE instead of darkening, which is the candidate that lost',
        path=LAYOUT,
        old='onbrand = INK.map(function (v) { return Math.round(v * (steps - k) / steps); });',
        new='onbrand = INK.map(function (v) { return Math.round(v + (255 - v) * k / steps); });',
        test_file=TEST,
        filter=T_SOLVE,
    ),
    Mutation(
        name='THE TWO CANDIDATES ARE SWAPPED, so the worse one is chosen before the solve runs',
        path=LAYOUT,
        old='var onbrand = ratio(WHITE, rgb) >= ratio(INK, rgb) ? WHITE : INK;',
        new='var onbrand = ratio(WHITE, rgb) >= ratio(INK, rgb) ? INK : WHITE;',
        test_file=TEST,
        filter=T_SOLVE,
    ),
    Mutation(
        name='THE INK IS WRITTEN AS A LITERAL AGAIN, so the solve computes a value nothing reads',
        path=LAYOUT,
        old="document.documentElement.style.setProperty('--ss-onbrand', hexOf(onbrand));",
        new="document.documentElement.style.setProperty('--ss-onbrand', '#ffffff');",
        test_file=TEST,
        filter=T_SOLVE,
    ),

    # ---- the near-black candidate the band's bounds are computed from --------------------------
    Mutation(
        name='THE NEAR-BLACK BECOMES PURE BLACK, which closes the band and makes the solve dead code',
        path=LAYOUT,
        old='var INK = [17, 24, 28];',
        new='var INK = [0, 0, 0];',
        test_file=TEST,
        filter=T_BAND,
    ),

    # ---- the parse arms, one mutant per shape that used to fall through ------------------------
    Mutation(
        name='THE FOUR-DIGIT HEX ARM IS REMOVED (`#abcd` returns early again)',
        path=LAYOUT,
        old='if (/^[0-9a-f]{3,4}$/i.test(hex)) {',
        new='if (/^[0-9a-f]{3}$/i.test(hex)) {',
        test_file=TEST,
        filter=T_SHAPES,
    ),
    Mutation(
        name='THE EIGHT-DIGIT HEX ARM IS REMOVED (`#aabbccdd` returns early again)',
        path=LAYOUT,
        old="if (/^[0-9a-f]{6}$/i.test(hex) || /^[0-9a-f]{8}$/i.test(hex)) {",
        new="if (/^[0-9a-f]{6}$/i.test(hex)) {",
        test_file=TEST,
        filter=T_SHAPES,
    ),
    Mutation(
        name='PERCENTAGE COMPONENTS ARE READ AS CHANNELS (`rgb(95%,95%,90%)` becomes a near-black)',
        path=LAYOUT,
        old="return p.indexOf('%') >= 0 ? n * 2.55 : n;",
        new='return n;',
        test_file=TEST,
        filter=T_SHAPES,
    ),
    Mutation(
        name='THE CANVAS NORMALISATION IS REMOVED, so a colour NAME leaves the CSS fallback painting',
        path=LAYOUT,
        old="try { ctx = document.createElement('canvas').getContext('2d'); } catch (err) { ctx = null; }",
        new='ctx = null;',
        test_file=TEST,
        filter=T_SHAPES,
    ),
    Mutation(
        name='THE CHANNEL CLAMP IS REMOVED, so `rgb(300, 0, 0)` picks an ink for a colour that cannot exist',
        path=LAYOUT,
        old='rgb = rgb.map(function (v) { return Math.min(255, Math.max(0, Math.round(v))); });',
        new='rgb = rgb.map(function (v) { return Math.round(v); });',
        test_file=TEST,
        filter=T_SHAPES,
    ),
    Mutation(
        name='THE COMPONENT COUNT IS NO LONGER CHECKED, so a one-component parse makes every ratio NaN',
        path=LAYOUT,
        old='if (!rgb || rgb.length !== 3 || rgb.some(function (v) { return isNaN(v); })) { return; }',
        new='if (!rgb || rgb.some(function (v) { return isNaN(v); })) { return; }',
        test_file=TEST,
        filter=T_SHAPES,
    ),
    Mutation(
        name='ALPHA IS READ AS A FOURTH CHANNEL, which is the limit the file states rather than keeps',
        path=LAYOUT,
        old='return parts.slice(0, 3).map(function (p) {',
        new='return parts.slice(0, 4).map(function (p) {',
        test_file=TEST,
        filter=T_ALPHA,
    ),

    # ---- the grounds the other two arms measure against ----------------------------------------
    Mutation(
        name='THE DARK GROUND BECOMES THE PAGE, which under-shoots every card the failing text sits in',
        path=LAYOUT,
        old='var DARK_SURFACE = [41, 42, 51];',
        new='var DARK_SURFACE = [34, 36, 44];',
        test_file=TEST,
        filter=T_GROUNDS,
        # The lift loop still reaches AA against the darker ground -- it is the CARD that then
        # fails, and this file measures the ground the script was given. Kept as a deliberate
        # survivor so the roster states which guard owns that claim: it is
        # BrandTextOnDarkContrastTest::test_the_script_measures_against_the_lighter_dark_surface.
        expected='survives',
    ),

    # ---- the premises about what reaches the script at all --------------------------------------
    Mutation(
        name='THE FREE COLOUR INPUT BECOMES A TEXT FIELD, narrowing the space the file claims to cover',
        path=PICKER,
        old='<input type="color" class="ss-input ss-input--color colorPicker',
        new='<input type="text" class="ss-input ss-input--color colorPicker',
        test_file=TEST,
        filter=T_INPUT,
    ),
    Mutation(
        name='THE HANDLER STOPS STORING THE PICKER VALUE, so no custom colour ever reaches the page',
        path=WRITER,
        # TWO SITES, one of them commented out, so the anchor carries the line above it. `--check`
        # found this on the first run: an anchor that matches twice changes nothing and prints
        # "survived", which reads as a weak assertion in the test rather than a broken roster.
        old="$post['custom_color'] = $request->custom_color;\n            $post['color'] = $request->custom_color;",
        new="$post['custom_color'] = $request->custom_color;\n            $post['color'] = 'theme-3';",
        test_file=TEST,
        filter=T_STORED,
    ),

    # ---- the one operator surface that bypassed the token in light mode ------------------------
    #
    # The chooser above makes the TOKEN right for every colour; these two cover the site that did
    # not read it. In light mode `.text-primary` outside `.dash-header` resolves to the RAW brand
    # (`custom-color.css`), so the merchant's own name and email on the operator's store card were
    # painted in it: fine at the platform default (6.42:1), below AA for 63.6% of the colours the
    # picker can emit. Both mutants restore the class on one element only, because a count of the
    # class in the file would be satisfied by repairing either.
    Mutation(
        name="THE MERCHANT'S NAME GOES BACK TO THE RAW BRAND on the operator store card",
        path=STORES,
        old='<h4 class="mt-3">{{ $user->name }}</h4>',
        new='<h4 class="mt-3 text-primary">{{ $user->name }}</h4>',
        test_file=OPERATOR,
        filter=T_STORE_CARD,
    ),
    Mutation(
        name="THE MERCHANT'S EMAIL GOES BACK TO THE RAW BRAND, losing the muted foreground rule",
        path=STORES,
        old='<small>{{ $user->email }}</small>',
        new='<small class="text-primary">{{ $user->email }}</small>',
        test_file=OPERATOR,
        filter=T_STORE_CARD,
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
