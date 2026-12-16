#!/usr/bin/env python3
"""
MUTATION PROOF FOR THE TWO UNKNOWN-SLUG GUARDS (P4-F007, P4-F009).

Run from the repository root:  python3 tests/Support/bin/mutate-p04-unknown-slug-guards.py

Both guards are three lines and both were driven failing-first, so the question these mutations
answer is narrower than usual: does each case watch ITS OWN guard, or would one of them pass
because the other is still there? They are in the same file, in handlers one storefront action
apart, and the two cases assert different things -- a status and an envelope -- so a shared
failure mode is plausible enough to be worth measuring rather than assuming.

  M1  product_cartlist's guard removed  -> the add case must red (it 500s again)
  M2  cart_remove's guard removed       -> the remove case must red ({"status":1} again)
  M3  product_cartlist refuses with {"status":1} instead of 0
                                        -> the add case must STILL red, because a refusal that
                                           answers success is the P4-F009 defect wearing
                                           P4-F007's clothes

ALL THREE ARE CAUGHT NOW, AND M3 WAS NOT ON THE FIRST RUN. It SURVIVED: the add case asserted only
"not 500" and "no carts row written", and a refusal that lies writes no row either -- so the case
could not tell a correct refusal from one claiming the product had been added to a basket in a
store that does not exist. The envelope assertion was added because this mutation said so, not
because review spotted it, which is the whole reason to mutate a three-line guard at all.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

CART = 'app/Http/Controllers/CartController.php'
TEST = 'tests/Feature/Commerce/CartHandlersOnAnUnknownSlugTest.php'

GUARD = """        if (empty($store)) {
            return response()->json([
                'status' => 0,
                'message' => __('Something went wrong'),
            ]);
        }
"""

# M1 AND M3 WERE RE-POINTED 2026-12-16, AND THE TWO HANDLERS NO LONGER WRITE THE SAME REFUSAL.
# `product_cartlist`'s guard was later rewritten to `Utility::error(['message' => ...])` while
# `cart_remove`'s kept the inline `response()->json([...])` above, so `GUARD` stopped matching in
# the first handler and TWO of this file's three mutations quoted text that occurs ZERO times --
# including M3, the one written because the add case could not tell a correct refusal from a
# refusal claiming success. A mutation that does not land prints "survived", so from that
# refactor this battery read 1 caught / 2 survived and the honest answer was that it had stopped
# measuring two thirds of itself. `Utility::error()` sets `status => 0` and `Utility::success()`
# sets `status => 1`, so the SUCCESS-envelope claim is expressed by swapping the one for the
# other -- the claim is unchanged, only the spelling of the refusal is.
CARTLIST_GUARD = """        if (empty($store)) {
            return Utility::error(['message' => __('Something went wrong')]);
        }

        $customer = auth('customers')->user();"""

MUTATIONS = [
    Mutation(
        name='P04SLUG/M1 product_cartlist loses its unknown-slug guard',
        path=CART,
        old=CARTLIST_GUARD,
        new="""        $customer = auth('customers')->user();""",
        test_file=TEST,
        filter='test_adding_to_a_basket_on_an_unknown_slug_does_not_crash',
    ),
    Mutation(
        name='P04SLUG/M2 cart_remove loses its unknown-slug guard',
        path=CART,
        old=GUARD + """
        if (auth('customers')->guest()) {""",
        new="""
        if (auth('customers')->guest()) {""",
        test_file=TEST,
        filter='test_removing_from_a_basket_on_an_unknown_slug_does_not_claim_success_over_nothing',
    ),
    Mutation(
        name='P04SLUG/M3 product_cartlist refuses with a SUCCESS envelope',
        path=CART,
        old=CARTLIST_GUARD,
        new="""        if (empty($store)) {
            return Utility::success(['message' => __('Something went wrong')]);
        }

        $customer = auth('customers')->user();""",
        test_file=TEST,
        filter='test_adding_to_a_basket_on_an_unknown_slug_does_not_crash',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
