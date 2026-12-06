#!/usr/bin/env python3
"""
PROVE `MerchantFocusRingPaintsOnFormControlsTest` CATCHES WHAT IT CLAIMS.

The coordinator's finding from the platform-site lane was that a focus rule's SELECTOR LIST is as
likely to be the defect as its colour, and that the rule's own comment claimed completeness. So the
claim here is a census, and a census has to be broken on purpose in both directions:

  1. THE REPAIR IS REMOVED. Dropping two controls from §4's selector list must be reported as
     controls with no indicator -- not as a tidier rule.

  2. A VENDOR UPDATE ADDS A SUPPRESSION. A new `:focus { outline: none }` in a theme sheet lands in
     neither the restored set nor the declared one, which is the whole point of enumerating the
     SAFE set rather than hunting for dangerous spellings.

  3. THE DECLARED LIST GOES STALE. If a declared suppression stops existing, the declaration has to
     be pruned: a grandfather list nobody prunes is how an exemption outlives its reason.

     THIS MUTATION IS AIMED AT THE DECLARATION, NOT AT A THEME SHEET, AND THE FIRST ATTEMPT TAUGHT
     WHY. Removing `button:focus:not(:focus-visible)` from `style.css` SURVIVED -- the same rule is
     in all four theme sheets and the census reads all four, so the key still existed. The test was
     right and the mutation was wrong: a mutation aimed at a file rather than at the only instance
     of the fact proves nothing. Every declared key is in all four sheets, so the reachable defect
     is a declaration that outlives its rule, which is what this now introduces.

  4. THE RING STOPS CLEARING 3:1. The restoration is worth nothing if the ring itself fails on the
     ground a field sits on.

  5. §4 STARTS WRITING RESOLVED PROPERTIES. P2.5-WAVE-31 cancelled the host's own focus state by
     doing exactly this from the last-loaded sheet; §4 is in the last-loaded sheet.

  6-7. THE EVIDENCE FOR THE DEFECT ITSELF. If the vendored theme is ever fixed -- the focused
     field's border stops taking the merchant's colour, or the fixed purple is replaced -- the file
     must say so rather than keep quoting a 2026-12-06 measurement as current.

    python3 tests/Support/bin/mutate-merchant-focus-ring-coverage.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run   # noqa: E402

TEST = 'tests/Unit/Ui/MerchantFocusRingPaintsOnFormControlsTest.php'
A11Y = 'public/css/store-syria-a11y.css'
LIGHT = 'public/assets/css/style.css'
DARK = 'public/assets/css/style-dark.css'
DS = 'public/css/store-syria-ds.css'

MUTATIONS = [
    Mutation(
        name='1. two controls are dropped from the restoration',
        path=A11Y,
        old='.form-select:focus-visible,\n.form-check-input:focus-visible,',
        new='',
        test_file=TEST,
        filter='test_every_suppression_is_either_restored_or_declared_with_a_reason',
    ),
    Mutation(
        name='2. a vendor update suppresses the outline on a control nobody declared',
        path=LIGHT,
        old='.form-range:focus {',
        new='.wd-quickpick:focus {\n    outline: none;\n}\n\n.form-range:focus {',
        test_file=TEST,
        filter='test_every_suppression_is_either_restored_or_declared_with_a_reason',
    ),
    Mutation(
        name='3. a declaration outlives its rule, so the exemption list goes stale',
        path=TEST,
        old="        '*:focus' => 'the universal suppression",
        new="        '.wd-legacy-picker:focus' => 'a rule no theme sheet carries any more',\n"
            "        '*:focus' => 'the universal suppression",
        test_file=TEST,
        filter='test_every_declared_suppression_still_exists_in_a_theme_sheet',
    ),
    Mutation(
        name='4. the light ring darkens until it fails on the white card a field sits on',
        path=DS,
        old='--ss-focus-ring:   var(--ss-blue-500);',
        new='--ss-focus-ring:   var(--ss-blue-200);',
        test_file=TEST,
        filter='test_the_restored_ring_clears_three_to_one_on_every_ground_a_field_sits_on',
    ),
    Mutation(
        name='5. the restoration starts writing a resolved property over the host state rules',
        path=A11Y,
        old='.choices__button:focus-visible {\n    outline: var(--ss-focus-width, 2px)',
        new='.choices__button:focus-visible {\n    box-shadow: none;\n    outline: var(--ss-focus-width, 2px)',
        test_file=TEST,
        filter='test_the_restoration_does_not_write_over_the_host_s_button_state_rules',
    ),
    Mutation(
        name='6. the focused field stops taking the merchant colour, so the finding has moved',
        path=DARK,
        old='background-color: #22242c;\n    border-color: var(--theme-color);',
        new='background-color: #22242c;\n    border-color: #75c251;',
        test_file=TEST,
        filter='test_the_substitute_the_theme_leaves_still_fails_in_dark',
    ),
    Mutation(
        name='7. the select\'s fixed focus border is replaced, so its 1.82:1 is no longer the fact',
        path=DARK,
        old='.form-select:focus {\n    border-color: #51459d;',
        new='.form-select:focus {\n    border-color: #8f85e0;',
        test_file=TEST,
        filter='test_the_substitute_the_theme_leaves_still_fails_in_dark',
    ),
]

if __name__ == '__main__':
    raise SystemExit(run(MUTATIONS))
