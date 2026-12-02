#!/usr/bin/env python3
"""
GAP-664 -- PROVE THE DPO PAY BUTTON'S CONTRAST RATCHET, INCLUDING ITS OWN ARITHMETIC.
=================================================================================================

`measure-payment-surface-a11y.cjs` walked every text node on nine payment documents, in two
languages and two appearances, and returned ONE text-contrast failure: the DPO Pay button at
2.03:1 against a 4.5:1 floor. Three colour edits later both the source test and the browser
harness read clean. This is the other half.

MUTATIONS 1-3 PUT THE FAILURE BACK ONE DECLARATION AT A TIME, and mutation 2 is the one worth
having: the hover state swaps the same two colours, so it fails by the SAME 2.03:1 -- and the
browser harness structurally cannot reach it, because a text-node walk measures the resting state.
If the hover assertion were missing, fixing the resting state alone would read as a discharge while
leaving the identical failure behind a pointer.

MUTATION 4 IS THE OTHER DIRECTION. The gateway's logo keeps the EXACT brand teal, because WCAG
exempts logos and repainting one is a brand decision rather than an accessibility fix. That line
was drawn deliberately, and a line nothing asserts is prose: a later "tidy the palette" sweep must
fail rather than quietly repaint DPO's mark.

MUTATION 5 IS NOT A PRODUCT MUTATION. It introduces a sign error into `luminance()` -- the single
edit that would make every contrast assertion in the file pass against any colour pair at all. The
arithmetic self-test, which is pinned to the figures Chromium independently produced, must catch
it. `CLAUDE.md` §3: "the four ways a test passes for the wrong reason."

MUTATION 6 guards the premise, which is keyed on the SELECTOR and not on a line. CLAUDE.md records
a ratchet reporting a moved-but-unchanged call as undocumented: "The entry did not rot; the KEY
rotted."

    python3 tests/Support/bin/mutate-gap664-dpo-pay-button-contrast.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Ui/PaymentSurfaceContrastTest.php'
DPO = 'resources/views/DPO/pay.blade.php'

REST = 'test_the_dpo_pay_button_text_clears_the_contrast_floor_at_rest'
HOVER = 'test_the_dpo_pay_button_text_clears_the_contrast_floor_on_hover'
BORDER = 'test_the_dpo_pay_button_border_identifies_it_on_hover'
LOGO = 'test_the_dpo_logo_keeps_the_exact_brand_teal'
ARITHMETIC = 'test_the_contrast_arithmetic_agrees_with_the_browser_harness'
PREMISE = 'test_premise_the_button_rules_are_still_declared_in_this_view'

MUTATIONS = [
    Mutation(
        name='the resting fill reverts to the 2.03:1 brand teal',
        path=DPO,
        old='            background-color: #287B78;\n            color: #ffffff;',
        new='            background-color: #54C7C3;\n            color: #ffffff;',
        test_file=TEST, filter=REST,
    ),
    Mutation(
        name='the HOVER state reverts -- the same ratio, and the browser harness cannot see it',
        path=DPO,
        old='            border-color: #287B78;\n            color: #287B78;\n'
            '            background-color: #ffffff;',
        new='            border-color: #54C7C3;\n            color: #54C7C3;\n'
            '            background-color: #ffffff;',
        test_file=TEST, filter=HOVER,
    ),
    Mutation(
        name='the hover border alone reverts, so the button loses its 3:1 boundary (SC 1.4.11)',
        path=DPO,
        old='        .payment-form .btn:hover{\n            border-color: #287B78;',
        new='        .payment-form .btn:hover{\n            border-color: #D8F2F1;',
        test_file=TEST, filter=BORDER,
    ),

    # ---- 4: the OTHER direction -- the brand mark must NOT be repainted ----------------------
    Mutation(
        name='a palette sweep repaints the gateway logo, which WCAG exempts and this slice spared',
        path=DPO,
        old='        fill: #54C7C3\n',
        new='        fill: #287B78\n',
        test_file=TEST, filter=LOGO,
    ),

    # ---- 5: THE ARITHMETIC. Not a product mutation. -----------------------------------------
    Mutation(
        name='luminance() is given a sign error -- the one edit that passes every colour pair',
        path=TEST,
        old='        return 0.2126 * $channel((int) hexdec(substr($hex, 0, 2)))',
        new='        return -0.2126 * $channel((int) hexdec(substr($hex, 0, 2)))',
        test_file=TEST, filter=ARITHMETIC,
    ),

    # ---- 6: the premise, keyed on the selector ----------------------------------------------
    Mutation(
        name='the hover rule is renamed, so the test would reason about a rule that is gone',
        path=DPO,
        old='        .payment-form .btn:hover{',
        new='        .payment-form .btn:focus-visible{',
        test_file=TEST, filter=PREMISE,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
