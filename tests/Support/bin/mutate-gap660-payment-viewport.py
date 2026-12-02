#!/usr/bin/env python3
"""
GAP-660 -- PROVE THE PAYMENT-VIEWPORT RATCHET CATCHES EVERY SPELLING, NOT JUST THE TWO THAT WERE
FOUND.
=================================================================================================

`ViewportAllowsZoomTest` discharged the exemption on nine payment views. Nine one-attribute edits
plus a green test is NOT evidence that the test would notice them coming back -- it is evidence
that the test agrees with the tree as it now stands. This script is the other half.

WHAT IS ACTUALLY UNDER TEST HERE IS THE RECOGNISER, and that is the reason for mutations 3-6. The
failure that started the lane was spelled `user-scalable=0`; its eight siblings were spelled
`maximum-scale=1`. A recogniser keyed on those two would pass a view carrying
`user-scalable=false`, `maximum-scale=1.5` or `minimum-scale=2, maximum-scale=2` -- each of which
restricts a shopper's zoom just as completely, and none of which anybody in this repository has
written yet. `CLAUDE.md` §3: "A list of dangerous spellings is always short by the one nobody
thought of." So those three spellings are injected here precisely BECAUSE no view carries them: a
mutation that only replays the bug you already fixed proves the least interesting thing available.

MUTATIONS 7 AND 8 ARE THE OTHER DIRECTION, and they are what this file exists to keep honest. The
old exemption did not say the wrong thing; it said the right thing and then nothing enforced it. So
a PAYMENT_VIEWS entry being quietly dropped -- the exact shape the exemption was in -- must fail
too. MEASURED: before `test_the_payment_view_list_still_names_every_discharged_view` was written,
mutation 7 SURVIVED against every method in the file, because every assertion about these nine
iterates the list and deleting an entry deletes the assertion. Mutation 8 then measures the
narrower claim rather than arguing it: with the entry gone AND the token back, the
whole-of-`resources/views` residue census still catches it.

MUTATION 9 guards the vendored report, which is the part a reader is most likely to treat as prose.

MUTATIONS 10-14 TEST THE DIRECTORY-WIDE CENSUS, which is the half that reaches a payment view
NOBODY HAS WRITTEN YET. The nine-entry list only proves things about nine files; these prove that a
tenth hand-off page pasted into `resources/views/payment/` fails on the day it lands -- whether it
restricts zoom, fixes its width, or declares no viewport at all while rendering labelled fields.
Mutation 11 is the one the nine-entry list structurally cannot make: `width=1024` restricts nothing
and permits zoom, and is still a page a shopper reads at a third of its size.

MUTATION 15 IS DECLARED TO SURVIVE, and the reasoning matters more than the result: Blade comments
are stripped before the scan, so `user-scalable=0` written inside a `{{-- --}}` comment must NOT be
a finding. `CLAUDE.md` §3 records eight occasions where a census was satisfied or broken by prose
about the thing it measures -- and this very test file's docblocks quote `user-scalable=0` six
times, so a recogniser that read comments would be red on its own documentation.

    python3 tests/Support/bin/mutate-gap660-payment-viewport.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Ui/ViewportAllowsZoomTest.php'

NMI = 'resources/views/front_end/payment/nmi-payment.blade.php'
DPO = 'resources/views/DPO/pay.blade.php'
PLAN = 'resources/views/payment/nmi-payment.blade.php'

SAFE_SHORT = '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
SAFE_SLASH = '<meta name="viewport" content="width=device-width, initial-scale=1" />'

PERMITS = 'test_every_payment_view_permits_zoom'
RESIDUE = 'test_the_out_of_phase_list_is_exactly_the_views_that_still_disable_zoom'
VENDORED = 'test_the_vendored_payment_residue_is_exactly_what_is_reported'
DIRECTORY = 'test_every_payment_directory_view_that_declares_a_viewport_permits_zoom'
NO_VIEWPORT = 'test_a_payment_view_with_no_viewport_extends_a_layout_or_is_a_handoff_stub'

# A gateway hand-off STUB: zero labels, an auto-submit, no viewport. Standing in for the payment
# view nobody has written yet.
STUB = 'resources/views/payment/paystack.blade.php'
STUB_FIRST_LINE = open(STUB).read().split('\n')[0] + '\n'

MUTATIONS = [
    # ---- 1-2: the two spellings that were really there, put back one file at a time -----------
    Mutation(
        name='the original user-scalable=0 returns to the storefront NMI hand-off',
        path=NMI,
        old=SAFE_SHORT,
        new='<meta name="viewport" content="width=device-width, initial-scale=1.0, '
            'user-scalable=0, minimal-ui">',
        test_file=TEST, filter=PERMITS,
    ),
    Mutation(
        name='the original maximum-scale=1 returns to the DPO Pay hand-off',
        path=DPO,
        old=SAFE_SLASH,
        new='<meta name="viewport" content="width=device-width, initial-scale=1, '
            'maximum-scale=1, user-scalable=0" />',
        test_file=TEST, filter=PERMITS,
    ),

    # ---- 3-5: spellings NO view in this repository carries. This is the real test. ------------
    Mutation(
        name='user-scalable=false -- a spelling nothing in the tree uses',
        path=PLAN,
        old=SAFE_SHORT,
        new='<meta name="viewport" content="width=device-width, initial-scale=1.0, '
            'user-scalable=false">',
        test_file=TEST, filter=PERMITS,
    ),
    Mutation(
        name='maximum-scale=1.5 -- restricts zoom to 150%, below the 200% SC 1.4.4 asks for',
        path=PLAN,
        old=SAFE_SHORT,
        new='<meta name="viewport" content="width=device-width, initial-scale=1.0, '
            'maximum-scale=1.5">',
        test_file=TEST, filter=PERMITS,
    ),
    Mutation(
        name='minimum-scale=2, maximum-scale=2 -- the scale pinned with no zero and no `no`',
        path=PLAN,
        old=SAFE_SHORT,
        new='<meta name="viewport" content="width=device-width, initial-scale=1.0, '
            'minimum-scale=2, maximum-scale=2">',
        test_file=TEST, filter=PERMITS,
    ),

    # ---- 6: a tag that is not the FIRST one in the document ----------------------------------
    #
    # The predecessor recogniser used `preg_match`, so it read only the first viewport tag in a
    # file. A document declaring a safe viewport and then overriding it would have read clean.
    Mutation(
        name='a SECOND viewport tag overrides the safe first one',
        path=PLAN,
        old=SAFE_SHORT,
        new=SAFE_SHORT + '\n<meta name="viewport" content="width=device-width, user-scalable=no">',
        test_file=TEST, filter=PERMITS,
    ),

    # ---- 7-8: the decay path -- an entry quietly leaving the asserted list -------------------
    #
    # MEASURED FIRST, AND IT IS WHY `test_the_payment_view_list_...` EXISTS: with only the
    # per-view assertions in place this mutation SURVIVED, on every method in the file. Every
    # other assertion about these nine iterates the list, so deleting an entry deletes the
    # assertion rather than failing it -- which is precisely the shape the old exemption had, and
    # would have let this test decay back into it without one red run.
    Mutation(
        name='a payment view is dropped from PAYMENT_VIEWS, the exact shape the old exemption had',
        path=TEST,
        old="        'resources/views/DPO/pay.blade.php',\n    ];",
        new='    ];',
        test_file=TEST, filter='test_the_payment_view_list_still_names_every_discharged_view',
    ),
    # THE NARROWER TRUTH, measured rather than argued: a dropped entry cannot let the DEFECT back
    # in, because the whole-of-`resources/views` residue census reports the view as an undeclared
    # regression whatever PAYMENT_VIEWS says. This mutation drops the entry AND reintroduces the
    # token in one go, and must still be caught -- so the count pin above is a guard on the PROOF,
    # not the only guard on the product.
    Mutation(
        name='the token returns to a view that has ALSO been dropped from PAYMENT_VIEWS',
        path=DPO,
        old=SAFE_SLASH,
        new='<meta name="viewport" content="width=device-width, user-scalable=0" />',
        test_file=TEST, filter=RESIDUE,
    ),
    Mutation(
        name='a vendored payment view is dropped from the report',
        path=TEST,
        old="        'packages/workdo/Donation/src/resources/views/payment/authorizenet.blade.php',\n",
        new='',
        test_file=TEST, filter=VENDORED,
    ),

    # ---- 10-14: the DIRECTORY-WIDE census, i.e. the view nobody has written yet -------------
    #
    # `paystack` is a gateway hand-off STUB: zero labels, an auto-submit, and no viewport, which
    # is why it is legitimately exempt today. Giving it a bad viewport, a fixed width, or a label
    # is the closest this tree gets to "somebody adds a tenth payment page".
    Mutation(
        name='a payment-directory stub is given user-scalable=0 (the view nobody has written yet)',
        path=STUB,
        old=STUB_FIRST_LINE,
        new='<meta name="viewport" content="width=device-width, user-scalable=0">\n'
            + STUB_FIRST_LINE,
        test_file=TEST, filter=DIRECTORY,
    ),
    Mutation(
        name='a payment-directory view fixes its width -- restricts NOTHING, permits zoom, and is '
             'still unreadable on a phone',
        path=STUB,
        old=STUB_FIRST_LINE,
        new='<meta name="viewport" content="width=1024, initial-scale=1">\n' + STUB_FIRST_LINE,
        test_file=TEST, filter=DIRECTORY,
    ),
    Mutation(
        name='a hand-off stub grows a labelled field but no viewport',
        path=STUB,
        old=STUB_FIRST_LINE,
        new='<label for="x">Card number</label><input id="x" name="x">\n' + STUB_FIRST_LINE,
        test_file=TEST, filter=NO_VIEWPORT,
    ),
    Mutation(
        name='a dead fragment is dropped from the named residue',
        path=TEST,
        old="        'resources/views/plan_request/edit.blade.php',\n",
        new='',
        test_file=TEST, filter=NO_VIEWPORT,
    ),
    Mutation(
        name='the directory list loses the directory that holds five of the nine views',
        path=TEST,
        old="        'resources/views/plans',\n",
        new='',
        test_file=TEST, filter='test_premise_every_payment_view_lives_in_a_listed_payment_directory',
    ),

    # ---- 15: DECLARED SURVIVOR. A Blade comment is not a declaration. ------------------------
    Mutation(
        name='user-scalable=0 inside a {{-- --}} comment must NOT be read as a declaration',
        path=NMI,
        old=SAFE_SHORT,
        new=SAFE_SHORT + '\n{{-- historic: this file carried user-scalable=0 and maximum-scale=1 --}}',
        test_file=TEST, filter=PERMITS,
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
