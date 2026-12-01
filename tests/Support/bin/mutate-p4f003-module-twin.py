#!/usr/bin/env python3
"""
`P4-F003`'s MODULE TWIN -- prove both new limbs of `ModuleCartWriteGuard` are load-bearing.

Redirected here by independent review: the control I proposed building already existed, and two
of the three defects I claimed were already closed and driven by it. What was genuinely open was
the principal-to-store comparison and an unknown-slug 500 on the empty-selection path. These
mutations cover exactly those two, plus the controls that stop the fix being "refuse everybody".
"""

import sys, pathlib
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from mutate import Mutation, run

GUARD = 'app/Http/Middleware/ModuleCartWriteGuard.php'
TEST = 'tests/Feature/Security/ModuleCartWriteGuardTest.php'

MUTATIONS = [
    Mutation(
        name='drop the principal-to-store comparison',
        path=GUARD,
        old="""        if (
            $customer
            && $customer->store_id !== null
            && (int) $customer->store_id !== (int) $storeId
        ) {
            return $this->deny('customer-store');
        }""",
        new="""        if (false) {
            return $this->deny('customer-store');
        }""",
        test_file=TEST,
        filter='test_a_shopper_of_another_store_cannot_cart_this_stores_own_product',
    ),
    # POSITIVE CONTROL. The own-shopper and legacy cases assert that NOTHING changed, and an
    # assertion over an unchanged surface cannot be killed by reverting the fix that did not
    # change it. Widening the condition to refuse every signed-in shopper is what reaches them.
    Mutation(
        name='POSITIVE CONTROL: refuse every signed-in shopper, own store included',
        path=GUARD,
        old="""            && $customer->store_id !== null
            && (int) $customer->store_id !== (int) $storeId
        ) {""",
        new="""        ) {""",
        test_file=TEST,
        filter='test_this_stores_own_shopper_can_still_cart',
    ),
    Mutation(
        name='drop the legacy null-store_id tolerance',
        path=GUARD,
        old="            && $customer->store_id !== null\n",
        new="",
        test_file=TEST,
        filter='test_a_shopper_with_no_store_is_not_refused',
    ),
    # THE ORDERING, which is the whole of the second defect: with the store check back BELOW the
    # empty-selection return, an unknown slug with nothing chosen reaches the vendored handler's
    # `getStore($slug)->id` on null.
    Mutation(
        name='put the empty-selection return back ahead of the store check',
        path=GUARD,
        old="""        $storeId = getRouteStoreId();

        if (empty($storeId)) {""",
        new="""        if (empty($chosen)) {
            return $next($request);
        }

        $storeId = getRouteStoreId();

        if (empty($storeId)) {""",
        test_file=TEST,
        filter='test_an_unknown_slug_with_an_empty_selection_is_not_a_server_error',
    ),
    # AND THE REFUSAL MUST STAY A REFUSAL. `deny()` does `__(self::MESSAGES[$reason])`, so a reason
    # with no row in that table is an undefined key and an HTTP 500. The first version of this
    # change did exactly that and its own test caught it -- which is why the case asserts the 403
    # and not merely the absence of the row. A 500 writes no row either.
    Mutation(
        name='remove the customer-store message row (refusal must not become a 500)',
        path=GUARD,
        old="        'customer-store' => 'These products are not available in this store.',",
        new="        'customer-store-unused' => 'These products are not available in this store.',",
        test_file=TEST,
        filter='test_a_shopper_of_another_store_cannot_cart_this_stores_own_product',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
