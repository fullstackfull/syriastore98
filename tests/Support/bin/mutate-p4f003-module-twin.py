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
    # THE MESSAGE ROW, RE-AIMED. Before `deny()` gained its `?? 'Permission denied.'` fallback a
    # missing row was an undefined key and an HTTP 500, so the status caught it. With the fallback
    # it degrades to a correct 403 with a generic message -- which is the fallback's purpose, and
    # which made this mutant SURVIVE on status alone. The case now asserts the WORDING, which also
    # guards the narrowed anti-oracle property: the refusal must not say which limb refused.
    Mutation(
        name='remove the customer-store message row (the wording must still be shared)',
        path=GUARD,
        old="        'customer-store' => 'These products are not available in this store.',",
        new="        'customer-store-unused' => 'These products are not available in this store.',",
        test_file=TEST,
        filter='test_a_shopper_of_another_store_cannot_cart_this_stores_own_product',
    ),
    Mutation(
        name='give the customer-store refusal a DISTINCT wording (an oracle for the principal)',
        path=GUARD,
        old="        'customer-store' => 'These products are not available in this store.',",
        new="        'customer-store' => 'Your account belongs to a different store.',",
        test_file=TEST,
        filter='test_a_shopper_of_another_store_cannot_cart_this_stores_own_product',
    ),

    # THE F2a ASYMMETRY ON THE THREE KEYS THE FIRST FIX LEFT BEHIND. Each is read through
    # `Request::__get` by both handlers, so each must come from `$body` (which `all()` fills and
    # which contains files) rather than `input()` (which does not). Measured before the fix: HTTP
    # 200 with the check SKIPPED and no row written -- latent, exactly as F2a was.
    Mutation(
        name='read variant_id/attribute_id from input() again (a file skips the variant check)',
        path=GUARD,
        old='            $variant = $body[$key] ?? null;',
        new='            $variant = $request->input($key);',
        test_file=TEST,
        filter='test_a_file_named_variant_id_does_not_skip_the_variant_check',
    ),
    Mutation(
        name='read qty from input() again (a file skips the quantity check)',
        path=GUARD,
        old="        $qty = $body['qty'] ?? null;",
        new="        $qty = $request->input('qty');",
        test_file=TEST,
        filter='test_a_file_named_qty_does_not_skip_the_quantity_check',
    ),

    # FINDING 4: the two positive controls could assert "not 403" against a response that proves
    # nothing. `variant_id => 0` is refused by the handler's own validation and writes no row, so a
    # control built on it shows only that the shopper was not refused -- not that they can cart.
    Mutation(
        name='own-shopper control: post variant_id 0 instead of an owned variant',
        path=TEST,
        old="                'variant_id' => $this->ownedVariant($store, (int) $productId),\n                'qty' => 1,\n            ]);",
        new="                'variant_id' => 0,\n                'qty' => 1,\n            ]);",
        test_file=TEST,
        filter='test_this_stores_own_shopper_can_still_cart',
    ),

    # THE CENSUS THAT REPLACED THE DETECTOR THE FALLBACK REMOVED. Three mutants, because it fails
    # in two directions and must not be satisfiable by prose.
    Mutation(
        name='census: a deny() reason with no MESSAGES row (the four the fallback uncovered)',
        path=GUARD,
        old="        'qty' => 'Enter a whole quantity of one or more.',",
        new="        'qty-renamed' => 'Enter a whole quantity of one or more.',",
        test_file=TEST,
        filter='test_every_deny_reason_has_a_message_and_every_message_is_used',
    ),
    Mutation(
        name='census: a MESSAGES row no deny() uses (the other direction)',
        path=GUARD,
        old="        'store' => 'This store could not be found.',",
        new="        'store' => 'This store could not be found.',\n        'never-used' => 'Nothing names this row.',",
        test_file=TEST,
        filter='test_every_deny_reason_has_a_message_and_every_message_is_used',
    ),
    # AND IT MUST NOT BE SATISFIABLE BY PROSE -- AND THE FIRST VERSION OF THIS MUTANT DID NOT
    # PROVE THAT. It renamed a row and left a comment naming the old reason, and it failed EITHER
    # WAY: unstripped, the comment put 'variant' in the used set while the table said
    # 'variant-renamed', so the census failed on `missing` for the wrong reason. A mutant that
    # fails with and without the thing under test measures nothing -- the second of the three ways
    # a mutation run lies, and the same error as asserting over two equal sets.
    #
    # THIS ONE PASSES WITHOUT STRIPPING AND FAILS WITH IT, which is the only shape that proves the
    # strip does work: a row whose reason appears ONLY in a comment. Unstripped, the comment puts
    # it in the used set, the table has it, both diffs are empty and the census is GREEN over a
    # wording no `deny()` can ever reach. Stripped, it is an unused row and the census says so.
    Mutation(
        name='census: a row reachable only from PROSE (passes unstripped, must fail stripped)',
        path=GUARD,
        old="        'store' => 'This store could not be found.',",
        new="        // a note mentioning deny('ghost') in prose only\n        'ghost' => 'Nothing in code names this row.',\n        'store' => 'This store could not be found.',",
        test_file=TEST,
        filter='test_every_deny_reason_has_a_message_and_every_message_is_used',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
