#!/usr/bin/env python3
"""
`P4-F144` — THE MUTATIONS FOR THE AAMARPAY CANCEL LEG, WHICH WAS A SOURCE COMMENT UNTIL NOW.

`P04-P5-03`'s next action asks for `F143`/`F144` to be closed. `F144`'s AamarPay half rested on a
claim written in a comment at `PaymentService::processAamarPay()` — *"the P4-F044 reader sits ABOVE
`getStore($slug)`, so a marked return is answered with \\"your payment was cancelled\\" instead of
crashing"* — with NO case driving it. The new case drives it and the claim holds. These mutations are
the project's stricter half of the TDD rule: after the evidence, break the thing it depends on and
confirm the case notices, because a case keyed on "no order was written" would be satisfied by a
404, by a refusal, or by a crash.

 1. THE MARKER IS NEVER READ. The P4-F044 branch in `PaymentController` is removed, so the handler
    falls through to `getStore($slug)` with the blob. This is the mutation that matters: it is the
    exact pre-P4-F044 state for this leg, and it is what the comment's claim is about. If the case
    survived it, the case would be measuring something other than the branch.
 2. THE BRANCH FIRES BUT LOSES ITS SENTENCE. The reason is replaced with a generic one. The case
    keys on the REASON precisely because four unrelated outcomes all produce "no order", so this
    proves the key is load-bearing rather than decorative.
 3. THE LEG STOPS PASSING THE BLOB — `processAamarPay()`'s `cancel_url` is given the real `$slug`.
    DECLARED SURVIVOR, and the declaration is the point: the case builds its own URL the way the
    provider does rather than reading the provider's line, so this mutation cannot reach it. It is
    kept to record that what is driven is `Crypt::encrypt` in the ROUTE SEGMENT, not that one call
    site.
 4. THE REDIRECT TAKES ITS SLUG FROM THE ROUTE AGAIN — the pre-`F144` state of the cancel branch.
    ADDED with the fix, and it drives the OTHER case: the shopper lands on a checkout URL built
    from the blob. This is the one that matters for the fix, because the fix is one expression and
    an expression nothing attacks is an expression nothing is measuring.

WHAT CHANGED ON 2026-12-02, between the first run of this file and the second: the residual the
first case asserted was FIXED, so that case's closing assertions were DELETED rather than inverted
— which is what its own message asked for — and the landing page moved to its own case with a
negative control for every other provider. The mutation list grew by one rather than being re-keyed,
because mutations 1 and 2 are about the branch firing and are unaffected by where it redirects.

Run: `python3 tests/Support/bin/mutate-p4f144-aamarpay-cancel-leg.py` from the repository root.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/PaymentController.php'
SERVICE = 'app/Services/PaymentService.php'
TEST = 'tests/Feature/Commerce/GatewayCancelReturnWritesNoOrderTest.php'
CASE = 'test_the_aamarpay_cancel_leg_is_answered_by_the_marker_rather_than_crashing'

MARKER_READ = "if (strtolower(trim((string) $request->query('return_type'))) === 'cancel') {"

REASON = "->with('error', __('Your payment was cancelled. Your basket has been kept, so you can try again.'));"

MUTATIONS = [
    Mutation(
        '1 the P4-F044 marker is never read, so this leg falls through to getStore($slug)',
        CONTROLLER, MARKER_READ, 'if (false) {',
        TEST, CASE,
    ),
    Mutation(
        '2 the branch fires but loses its own sentence',
        CONTROLLER, REASON,
        "->with('error', __('Something went wrong.'));",
        TEST, CASE,
    ),
    Mutation(
        '4 the redirect takes its slug from the ROUTE again -- the dead landing page returns',
        CONTROLLER,
        "            return redirect()->route('checkout', $storedSlug !== '' ? $storedSlug : $slug)",
        "            return redirect()->route('checkout', $slug)",
        TEST, 'test_a_cancelled_shopper_lands_on_their_own_stores_checkout_even_on_the_blob_leg',
    ),
    Mutation(
        "3 the cancel leg passes the real slug (EXPECTED SURVIVOR -- the case builds its own URL)",
        SERVICE,
        "'cancel_url' => route('store.payment.status', [Crypt::encrypt(['response' => 'cancel']), '&return_type=cancel&payment_processor=aamarpay']),",
        "'cancel_url' => route('store.payment.status', [$slug, '&return_type=cancel&payment_processor=aamarpay']),",
        TEST, CASE,
        expected='survives',
    ),
]

if __name__ == '__main__':
    print(__doc__)
    sys.exit(run(MUTATIONS))
