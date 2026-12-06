#!/usr/bin/env python3
"""
`J15` / `GAP-300` — PROVE THE TWO-TONE FOCUS TESTS NOTICE WHEN THE INDICATOR IS TAKEN AWAY.

Nine mutations over the two files the owner's ruling of 2026-12-06 touched: the storefront focus
layer that now draws three bands, and the browser harness that has to be able to SEE them.

WHY THE HARNESS HALF IS MUTATED TOO, which is unusual. The ruling's condition was *"measure it, do
not assert it"* — the real-browser capture is held for the consolidated stage. So between now and
that capture the only thing standing between a reverted remedy and a clean sweep is the harness's
band reading, and a reading nobody has mutated is a reading nobody has checked. Mutations 4-6 are
over `check-storefront-keyboard-live.cjs` itself and must redden
`tests/Unit/Ci/StorefrontKeyboardBandReadingIsLiveTest.php`.

`vendor/bin/phpunit` is the runner, for the reason `mutate-shopper-favourites-no-script.py` records
(this worktree's symlinked per-package `vendor/` farm makes `php artisan test` fatal before PHPUnit
starts). The shared harness takes the command; this file does not re-implement its loop.

WHAT EACH ONE IS FOR:

 1. THE INNER TONE IS GONE. The ring becomes the token alone against whatever is behind it — the
    exact state that produced all 104 findings, reintroduced through the remedy's own file.
 2. THE OUTER TONE IS NEARLY THE INNER ONE. Two bands that do not contrast with EACH OTHER are not
    a two-tone indicator; they are one band drawn twice. This is the mutation a test that only
    counted layers would miss.
 3. THE SHADOW LOSES `!important`. The storefront's Tailwind JIT utilities and the themes' own
    stylesheets both set `box-shadow` on focus states, so a non-important declaration is a
    declaration that sometimes does not paint. The file's header says so; this proves the test
    holds it.
 4. THE HARNESS READS ONE BAND AGAIN — `bands.slice(0, 1)`, the pre-2026-12-06 instrument. It would
    find the token ring at 1.02:1 on techzonix purple and print the same 104 after the remedy as
    before it, which is the one direction this extension must never get wrong.
 5. THE BANDS ARE NOT ORDERED. Without the sort the outline is pushed first, so the pairing compares
    the token with white and white with near-black across it — adjacency is the whole of the
    two-tone argument, so an unordered read is a wrong read even when every number in it is right.
 7. THE RULE STOPS MATCHING `<input>` -- the platform-site defect, imported. That lane measured a
    site-wide focus rule covering `a`, `button`, `summary` and `[tabindex]`, which is every
    interactive element EXCEPT the three form controls, none of which carries a `tabindex`; the
    search field drew the user agent's own ring at 1.15:1 in dark mode. A selector list is as
    likely to be the defect as a colour, and a ring with perfect contrast that never paints on a
    text input is worth nothing -- so the two-tone arithmetic has a coverage census under it, and
    this mutation is what says the census works.
 8. THE RULE STOPS MATCHING `<textarea>` -- and this one is EXPECTED TO SURVIVE, which is a
    measurement rather than a gap. It was written as the small-population control (6 textareas in
    the 36-page matrix against 282 inputs) and it survived; probed directly, ALL SIX carry
    `class="form-input"`, which the same rule matches by class, so removing the tag selector leaves
    every one of them covered. The mutation is genuinely equivalent on today's markup, so it is
    declared `expected='survives'` rather than deleted or wished away -- and it is worth keeping,
    because a theme shipping a textarea with any other class (`front_end/sections/payment_list`
    already uses `form-control`) would make this mutation start being CAUGHT, which the harness
    reports as loudly as a survivor. The sensitivity question it was meant to answer is answered by
    7 instead: that one really does uncover 282 elements and is caught.

 9. THE FORCED-COLORS ARM STOPS SUPPRESSING THE TONES ON ONE SELECTOR. In Windows High Contrast a
    `box-shadow` is the one part of this indicator that survives, so an element that paints a tone
    and is not in that arm shows a band the system did not choose -- to exactly the users most
    likely to be running that mode. The arm carried 8 selectors against the paint rule's 21 before
    this slice, which was harmless until the tones existed.

 6. THE OPAQUE-SHADOW PARSE DEFECT IS RESTORED, in the band parser rather than in the branch it
    was found in. The old reading handed the whole computed declaration to a bare digit scan, which
    took the `0px` x-offset as the ALPHA and called a fully opaque ring invisible. Keyed on the
    colour-token extraction in `shadowBands()`, because that is the parser every band reading goes
    through now; mutating the old `indicatorColour()` branch instead would SURVIVE, since the band
    tests do not go that way -- which is itself the fourth way a mutation run lies.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, check, run  # noqa: E402

CSS = 'public/css/storefront-keyboard.css'
HARNESS = 'tests/Support/bin/check-storefront-keyboard-live.cjs'
CSS_TEST = 'tests/Feature/Storefront/StorefrontKeyboardMeasurementTest.php'
HARNESS_TEST = 'tests/Unit/Ci/StorefrontKeyboardBandReadingIsLiveTest.php'
CSS_FILTER = 'test_the_focus_layer_declares_the_authorised_two_tone_indicator'

MUTATIONS = [
    Mutation(
        name='1. the inner tone is gone',
        path=CSS,
        old='        0 0 0 var(--ss-focus-offset, 2px) var(--ss-focus-ring-inner, #ffffff),\n',
        new='',
        test_file=CSS_TEST,
        filter=CSS_FILTER,
    ),
    Mutation(
        name='2. the outer tone is nearly the inner one',
        path=CSS,
        old='            var(--ss-focus-ring-outer, #0b1220) !important;',
        new='            var(--ss-focus-ring-inner, #ffffff) !important;',
        test_file=CSS_TEST,
        filter=CSS_FILTER,
    ),
    Mutation(
        name='3. the shadow loses !important',
        path=CSS,
        old='            var(--ss-focus-ring-outer, #0b1220) !important;\n}',
        new='            var(--ss-focus-ring-outer, #0b1220);\n}',
        test_file=CSS_TEST,
        filter=CSS_FILTER,
    ),
    Mutation(
        name='4. the harness reads one band again',
        path=HARNESS,
        old='    bands.sort((a, b) => a.reach - b.reach);\n\n    return bands;',
        new='    bands.sort((a, b) => a.reach - b.reach);\n\n    return bands.slice(0, 1);',
        test_file=HARNESS_TEST,
        filter='test_the_harness_reads_all_three_bands_of_the_authorised_indicator',
    ),
    Mutation(
        name='5. the bands are not ordered',
        path=HARNESS,
        old='    bands.sort((a, b) => a.reach - b.reach);\n',
        new='',
        test_file=HARNESS_TEST,
        filter='test_the_harness_reads_all_three_bands_of_the_authorised_indicator',
    ),
    Mutation(
        name='6. the opaque-shadow parse defect is restored',
        path=HARNESS,
        old="        const token = (layer.match(/rgba?\\([^)]*\\)/) || [''])[0];\n"
            '        const colour = rgba(token);',
        new='        const colour = rgba(layer);',
        test_file=HARNESS_TEST,
        filter='test_an_opaque_box_shadow_only_ring_is_not_read_as_invisible',
    ),
    Mutation(
        name='7. the focus rule stops matching <input>',
        path=CSS,
        old='input:focus-visible,\nselect:focus-visible,',
        new='select:focus-visible,',
        test_file=CSS_TEST,
        filter='test_every_keyboard_stop_the_storefront_renders_matches_this_focus_rule',
    ),
    Mutation(
        name='8. the focus rule stops matching <textarea>',
        path=CSS,
        old='textarea:focus-visible,\nsummary:focus-visible,',
        new='summary:focus-visible,',
        test_file=CSS_TEST,
        filter='test_every_keyboard_stop_the_storefront_renders_matches_this_focus_rule',
        expected='survives',
    ),
    Mutation(
        name='9. the forced-colors arm stops suppressing the tones on <input>',
        path=CSS,
        old='    input:focus-visible,\n    select:focus-visible,',
        new='    select:focus-visible,',
        test_file=CSS_TEST,
        filter='test_the_forced_colors_arm_covers_every_selector_that_paints_a_tone',
    ),
]

if __name__ == '__main__':
    command = ['vendor/bin/phpunit']

    if '--check' in sys.argv:
        sys.exit(check(MUTATIONS))

    sys.exit(run(MUTATIONS, command=command))
