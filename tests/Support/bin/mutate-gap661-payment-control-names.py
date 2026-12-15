#!/usr/bin/env python3
"""
GAP-661 -- PROVE THE PAYMENT CONTROL-NAME RATCHET, INCLUDING THAT ITS OWN INSTRUMENT CANNOT BE
QUIETLY LOOSENED.
=================================================================================================

43 of 47 visible controls on the nine payment views had no programmatic name. 70 markup edits plus
a green test is not evidence; this is the other half.

MUTATIONS 1-4 PUT THE TWO DEFECTS BACK, one at a time and in both of their shapes: an `id` removed
so a `for` dangles again (the shape that survived review, because `for="nmi_card_number"` beside
`name="nmi_card_number"` reads as a labelled field), a `for` removed, a field reduced to its
placeholder, and two controls sharing an id.

MUTATION 5 IS THE ONE THIS FILE EXISTS FOR, and it is not a mutation of the product. It loosens
`namedBy()` to accept a `placeholder`, which is the single edit that would turn every assertion in
`PaymentControlAccessibleNameTest` green against the defect it was written to stop -- 43 controls
would pass, nothing else in the suite would notice, and the file would read as a discharge. The
instrument's own self-test must catch it. `CLAUDE.md` §3 names this class directly: "the four ways
a test passes for the wrong reason".

MUTATIONS 6-7 guard the premises. A census whose parser has gone blind, or whose view list has
quietly shrunk, passes vacuously -- and a vacuous pass on a money surface is the most expensive
reading this repository records.

    python3 tests/Support/bin/mutate-gap661-payment-control-names.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Ui/PaymentControlAccessibleNameTest.php'

NMI = 'resources/views/payment/nmi-payment.blade.php'
CYB = 'resources/views/plans/cybersourcerequest.blade.php'
DPO = 'resources/views/DPO/pay.blade.php'

NAMED = 'test_every_visible_payment_control_has_a_programmatic_name'
DANGLING = 'test_no_payment_label_points_at_an_id_no_control_carries'
UNIQUE = 'test_payment_control_ids_are_unique_within_each_view'
SELFTEST = 'test_the_instrument_refuses_a_placeholder_and_accepts_the_four_real_mechanisms'
PARSE = 'test_premise_the_parser_finds_the_measured_number_of_controls'
LISTS = 'test_premise_the_payment_view_list_matches_the_viewport_tests'

MUTATIONS = [
    # ---- 1-2: the dangling `for`, which is the shape that got past review ---------------------
    Mutation(
        name='the card-number id is removed again, so its label dangles (name assertion)',
        path=NMI,
        old='id="nmi_card_number" name="nmi_card_number"',
        new='name="nmi_card_number"',
        test_file=TEST, filter=NAMED,
    ),
    Mutation(
        name='the card-number id is removed again, so its label dangles (dangling assertion)',
        path=NMI,
        old='id="nmi_cvv_code" name="nmi_cvv_code"',
        new='name="nmi_cvv_code"',
        test_file=TEST, filter=DANGLING,
    ),

    # ---- 3: a `for` removed, leaving a label that is merely adjacent -------------------------
    Mutation(
        name='the Cybersource postal-code label loses its `for`',
        path=CYB,
        old='<label for="cybersource_postalcode" class="d-block mb-1">',
        new='<label class="d-block mb-1">',
        test_file=TEST, filter=NAMED,
    ),

    # ---- 4: two controls sharing an id ------------------------------------------------------
    Mutation(
        name='the DPO cvv field reuses the card-number id',
        path=DPO,
        old='maxlength="3" id="dpo_cvv" name="cvv">',
        new='maxlength="3" id="dpo_card_number" name="cvv">',
        test_file=TEST, filter=UNIQUE,
    ),

    # ---- 5: THE INSTRUMENT LOOSENED. Not a product mutation. --------------------------------
    Mutation(
        name='namedBy() is loosened to accept a placeholder -- the edit that would make every '
             'assertion in the file green against the defect',
        path=TEST,
        old="""        if ($this->attribute($control['tag'], 'title') !== null) {
            return 'title';
        }""",
        new="""        if ($this->attribute($control['tag'], 'title') !== null) {
            return 'title';
        }

        if ($this->attribute($control['tag'], 'placeholder') !== null) {
            return 'placeholder';
        }""",
        test_file=TEST, filter=SELFTEST,
    ),

    # ---- 6-7: the premises ------------------------------------------------------------------
    Mutation(
        name='the control parser is blinded (it stops matching <input>)',
        path=TEST,
        old="'/<(input|select|textarea)\\b[^>]*>/i'",
        new="'/<(selekt|textarea)\\b[^>]*>/i'",
        test_file=TEST, filter=PARSE,
    ),
    Mutation(
        name='a payment view is dropped from this file but not from ViewportAllowsZoomTest',
        path=TEST,
        old="        'resources/views/DPO/pay.blade.php' => 5,\n",
        new='',
        test_file=TEST, filter=LISTS,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
