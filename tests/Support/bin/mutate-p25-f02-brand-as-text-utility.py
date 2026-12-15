#!/usr/bin/env python3
"""
MUTATION PROOF for `.ss-text-brand`, the design system's BRAND-AS-TEXT utility, and for the plan
price that is the first thing pointed at it.

`tests/Unit/Ui/BrandAsTextUtilityClearsTheFloorTest` states a GUARANTEE -- 4.5:1 on either plan-card
ground for every colour the brand picker accepts, degrading to 3:1 and no further on the two design
system dark surfaces lighter than that card -- and a guarantee is exactly the kind of claim that can
be true of a model while being false of the product. Three things therefore have to be attacked
separately:

  - THE RULE, in `public/css/store-syria-ds.css`. The utility is two declarations and a fallback. A
    fallback of `var(--theme-color)` instead of `var(--ss-fg)` reinstates the defect for anyone whose
    script did not run, and it is the shape a reader copies from the three re-points in custom.css,
    which really do fall back that way on purpose.

  - THE MARKUP, in `resources/views/plans/index.blade.php`. Moving the class from the span to the
    <h3> is the single most likely "tidy-up", and it is SILENT: `style-dark.css` declares
    `h1..h6 { color: var(--bs-white) !important }`, so the accent simply vanishes in dark mode with
    no error, no 500 and no visible breakage in light mode at all.

  - THE SOLVE, in the layout's first-in-body script. The guarantee IS that loop's exit condition;
    the stylesheet only spends it. Lowering the threshold or shortening the loop leaves every
    premise about the rule and the markup green while putting the painted ink back under AA.

THE MUTANT THIS FILE WAS RESTRUCTURED FOR. The first draft of the test used one constant for both
the standard's 4.5 and the figure the modelled loops solve to, so `>= 4.5` becoming `>= 4.0` in the
shipped script moved the bar and the measurement together and SURVIVED. Mutants 12 and 13 are that
attack; they are caught now only because the model reads its target out of the script.

Run from the repository root:
  python3 tests/Support/bin/mutate-p25-f02-brand-as-text-utility.py            # full run
  python3 tests/Support/bin/mutate-p25-f02-brand-as-text-utility.py --check    # anchors only
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

DS = 'public/css/store-syria-ds.css'
PLANS = 'resources/views/plans/index.blade.php'
LAYOUT = 'resources/views/layouts/app.blade.php'
HOST_DARK = 'public/assets/css/style-dark.css'
CUSTOM = 'public/css/custom.css'

TEST = 'tests/Unit/Ui/BrandAsTextUtilityClearsTheFloorTest.php'

T_SHIPS = 'test_premise_the_design_system_sheet_ships_and_wins_source_order'
T_RULE = 'test_premise_the_utility_is_declared_with_both_arms_and_the_safe_fallback'
T_CUSTOM = 'test_premise_custom_css_keeps_the_raw_brand_fallback_and_this_utility_does_not'
T_PRICE = 'test_premise_the_plan_price_wears_the_utility_on_a_span_inside_the_heading'
T_HEADING = 'test_premise_the_host_still_paints_headings_important_in_dark'
T_GROUNDS = 'test_premise_the_grounds_are_the_ones_the_model_assumes'
T_FG = 'test_premise_the_design_system_foreground_fallback_is_declared_for_both_themes'
T_SCAN = 'test_the_scans_agree_with_the_proof_on_both_plan_card_grounds'
T_DOMAIN = 'test_the_guarantee_degrades_only_to_the_large_text_floor_on_the_lighter_dark_surfaces'
T_FALLBACK = 'test_the_fallback_keeps_the_floor_when_the_script_never_runs'
T_WHY = 'test_the_raw_brand_is_why_the_utility_exists'
T_TABLE = 'test_the_rule_comments_domain_table_still_describes_the_measurement'

MUTATIONS = [
    # ---- 1-5: the rule, and the fallback that makes the guarantee unconditional ----------------
    Mutation(
        name='THE LIGHT ARM FALLS BACK TO THE RAW BRAND, the exact value the utility exists to replace',
        path=DS,
        old='.ss-text-brand { color: var(--ss-brand-ontext, var(--ss-fg)); }',
        new='.ss-text-brand { color: var(--ss-brand-ontext, var(--theme-color)); }',
        test_file=TEST,
        filter=T_RULE,
    ),
    Mutation(
        name='THE DARK ARM FALLS BACK TO THE RAW BRAND',
        path=DS,
        old='[data-ss-theme="dark"] .ss-text-brand { color: var(--ss-brand-ontext-dark, var(--ss-fg)); }',
        new='[data-ss-theme="dark"] .ss-text-brand { color: var(--ss-brand-ontext-dark, var(--theme-color)); }',
        test_file=TEST,
        filter=T_RULE,
    ),
    Mutation(
        name='THE LIGHT ARM READS THE DARK TOKEN, so a light page takes the lifted ink',
        path=DS,
        old='.ss-text-brand { color: var(--ss-brand-ontext, var(--ss-fg)); }',
        new='.ss-text-brand { color: var(--ss-brand-ontext-dark, var(--ss-fg)); }',
        test_file=TEST,
        filter=T_RULE,
    ),
    Mutation(
        name='AN `auto` ARM IS ADDED -- the measured mistake: the host sheet does not follow the OS',
        path=DS,
        old='[data-ss-theme="dark"] .ss-text-brand { color: var(--ss-brand-ontext-dark, var(--ss-fg)); }',
        new='[data-ss-theme="dark"] .ss-text-brand { color: var(--ss-brand-ontext-dark, var(--ss-fg)); }\n'
            '[data-ss-theme="auto"] .ss-text-brand { color: var(--ss-brand-ontext-dark, var(--ss-fg)); }',
        test_file=TEST,
        filter=T_RULE,
    ),
    Mutation(
        name='THE DARK ARM LOSES ITS THEME ATTRIBUTE, so the lifted ink paints on the white card too',
        path=DS,
        old='[data-ss-theme="dark"] .ss-text-brand { color: var(--ss-brand-ontext-dark, var(--ss-fg)); }',
        new='body .ss-text-brand { color: var(--ss-brand-ontext-dark, var(--ss-fg)); }',
        test_file=TEST,
        filter=T_RULE,
    ),

    # ---- 6-9: the markup, where the silent failure lives --------------------------------------
    Mutation(
        name='THE PRICE GOES BACK TO `.text-primary` on the heading (the original defect)',
        path=PLANS,
        old='<h3 class="mb-3 f-w-600 text-start">\n                                <span class="ss-text-brand">',
        new='<h3 class="mb-3 f-w-600 text-start text-primary">\n                                <span>',
        test_file=TEST,
        filter=T_PRICE,
    ),
    Mutation(
        name='THE UTILITY IS MOVED ONTO THE <h3> -- silent in light, erased by the host in dark',
        path=PLANS,
        old='<h3 class="mb-3 f-w-600 text-start">\n                                <span class="ss-text-brand">',
        new='<h3 class="mb-3 f-w-600 text-start ss-text-brand">\n                                <span>',
        test_file=TEST,
        filter=T_PRICE,
    ),
    Mutation(
        name='THE SPAN SURVIVES AND THE CLASS DOES NOT, which renders identically to a reader',
        path=PLANS,
        old='<span class="ss-text-brand">{{ !empty($setting[\'CURRENCY\'])',
        new='<span>{{ !empty($setting[\'CURRENCY\'])',
        test_file=TEST,
        filter=T_PRICE,
    ),
    Mutation(
        name='THE STRAY UNMATCHED `</small>` COMES BACK into the plan card',
        path=PLANS,
        old='$plan->duration]) }}</span>\n                            </h3>',
        new='$plan->duration]) }}</small></span>\n                            </h3>',
        test_file=TEST,
        filter=T_PRICE,
    ),

    # ---- 10-11: the grounds the proof rests on ------------------------------------------------
    Mutation(
        name='THE HOST DARK CARD IS RE-THEMED, breaking the equality the dark proof rests on',
        path=HOST_DARK,
        old='--bs-card-bg: #292A33;',
        new='--bs-card-bg: #31323d;',
        test_file=TEST,
        filter=T_GROUNDS,
    ),
    Mutation(
        name='THE HOST DROPS ITS IMPORTANT HEADING COLOUR, so the span-inside-heading rule is stale',
        path=HOST_DARK,
        old='h1,h2,h3,h4,h5,h6{\n    color: var(--bs-white) !important;\n}',
        new='h1,h2,h3,h4,h5,h6{\n    color: var(--bs-white);\n}',
        test_file=TEST,
        filter=T_HEADING,
    ),

    # ---- 12-15: the solve, which is where the guarantee actually lives -------------------------
    Mutation(
        name='THE LIGHT SOLVE STOPS AT 4.0 -- the bar moves and every premise about the rule stays green',
        path=LAYOUT,
        old='if (ratio(text, PAGE) >= 4.5) { break; }',
        new='if (ratio(text, PAGE) >= 4.0) { break; }',
        test_file=TEST,
        filter=T_SCAN,
    ),
    Mutation(
        name='THE DARK SOLVE STOPS AT 4.0',
        path=LAYOUT,
        old='if (ratio(dark, DARK_SURFACE) >= 4.5) { break; }',
        new='if (ratio(dark, DARK_SURFACE) >= 4.0) { break; }',
        test_file=TEST,
        filter=T_SCAN,
    ),
    Mutation(
        name='THE LIGHT LOOP CAN TAKE ONLY ONE STEP, so a dark brand is returned barely darkened',
        path=LAYOUT,
        old='while (scale > 0.05) {',
        new='while (scale > 0.95) {',
        test_file=TEST,
        filter=T_SCAN,
    ),
    Mutation(
        name='THE DARK LOOP CAN TAKE ONLY ONE STEP',
        path=LAYOUT,
        old='while (lift <= 1) {',
        new='while (lift <= 0.01) {',
        test_file=TEST,
        filter=T_SCAN,
    ),

    # ---- 16-17: the stated DOMAIN, in the direction nobody asserts -----------------------------
    Mutation(
        name='A DS DARK SURFACE IS DARKENED BELOW THE CARD, so the comment\'s verdict for it is wrong',
        path=DS,
        old='    --ss-surface-sunken: #1f232a;\n    --ss-surface-hover: #2d323b;\n\n    --ss-fg:        #e8eaed;',
        new='    --ss-surface-sunken: #1f232a;\n    --ss-surface-hover: #1a1d22;\n\n    --ss-fg:        #e8eaed;',
        test_file=TEST,
        filter=T_TABLE,
    ),
    Mutation(
        # SURVIVED against `T_DOMAIN` and that was the finding: the domain case DERIVES the split
        # from the declared colours, so a re-themed surface is correctly reclassified and the case
        # still holds. What goes stale is the eight-row table in the rule's own comment -- a
        # duplicated figure sitting beside the rule, which a reader trusts. Hence `T_TABLE`, and
        # hence the two mutants below, which attack the table itself.
        name='A TABLE VERDICT IS FLIPPED, so the comment promises AA where the measurement gives 3:1',
        path=DS,
        old='#2d323b                          worst 4.06:1   3:1 only',
        new='#2d323b                          worst 4.06:1   AA',
        test_file=TEST,
        filter=T_TABLE,
    ),
    Mutation(
        name='A TABLE ROW IS DROPPED, so a measured ground is left out of what a reader is told',
        path=DS,
        old='       dark    `--ss-surface-sunken` #1f232a                         worst 4.98:1   AA\n',
        new='',
        test_file=TEST,
        filter=T_TABLE,
    ),
    Mutation(
        name='THE DARK FOREGROUND FALLBACK IS DARKENED, so the no-script path stops being readable',
        path=DS,
        old='    --ss-surface-hover: #2d323b;\n\n    --ss-fg:        #e8eaed;',
        new='    --ss-surface-hover: #2d323b;\n\n    --ss-fg:        #3a3d43;',
        test_file=TEST,
        filter=T_FALLBACK,
    ),

    # ---- 18-19: the two claims that keep the DIFFERENCE from custom.css visible ----------------
    Mutation(
        name='A custom.css RE-POINT TAKES THE DESIGN SYSTEM FALLBACK, collapsing a deliberate difference',
        path=CUSTOM,
        old='html[data-ss-theme="dark"] body .bg-white a:not(.btn):not(.ss-btn) {\n'
            '    color: var(--ss-brand-ontext, var(--theme-color)) !important;\n}',
        new='html[data-ss-theme="dark"] body .bg-white a:not(.btn):not(.ss-btn) {\n'
            '    color: var(--ss-brand-ontext, var(--ss-fg)) !important;\n}',
        test_file=TEST,
        filter=T_CUSTOM,
    ),
    Mutation(
        name='THE DESIGN SYSTEM SHEET IS UNLINKED, so every rule in it ships nowhere',
        path=LAYOUT,
        old="<link rel=\"stylesheet\" href=\"{{ asset('css/store-syria-ds.css') }}?v=",
        new="<link rel=\"stylesheet\" data-disabled href=\"{{ asset('css/store-syria-ds-off.css') }}?v=",
        test_file=TEST,
        filter=T_SHIPS,
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
