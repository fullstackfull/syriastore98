#!/usr/bin/env python3
"""
P4-F079 -- is the guest-tax fix load-bearing, and does the suite refuse the WRONG shapes?

Failing-first was 3 of 7 red: the three cases that need a real quote. The mutations add the
shapes a careless fix takes.

  M1  the derivation removed. The finding.
  M2  the store predicate dropped from the product lookup -- the cross-tenant read, which is the
      reason the group is derived from a store-scoped PRODUCT rather than forwarded.
  M3  the posted id forwarded straight to TaxCount as `product_tax_id`, bypassing the product
      entirely. This is the one-line "fix" the finding's own wording invites, and it feeds caller
      input into an unscoped `Tax::find()`.
  M4  the group defaulted to the store's first tax group when no product is named -- inventing a
      "the store's tax" that `taxes` has no flag for, and quoting tax on a request that says
      nothing about which product it is for.

All four are expected to be CAUGHT.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

API = 'app/Http/Controllers/Api/ApiController.php'
TEST = 'tests/Feature/Commerce/GuestTaxEndpointTest.php'

DERIVE = """        if (! empty($request->product_id)) {
            $taxedProduct = Product::where('id', $request->product_id)
                ->where('store_id', $store->id)
                ->first();

            if ($taxedProduct) {
                $data['product_tax_id'] = $taxedProduct->tax_id;
            }
        }"""

MUTATIONS = [
    Mutation(
        name='M1 the tax-group derivation removed',
        path=API,
        old=DERIVE,
        new='        /* removed */',
        test_file=TEST,
        filter='test_the_endpoint_quotes_the_stores_configured_tax',
    ),
    Mutation(
        name='M2 the store predicate dropped -- a foreign product lends its tax group',
        path=API,
        old="""            $taxedProduct = Product::where('id', $request->product_id)
                ->where('store_id', $store->id)
                ->first();""",
        new="""            $taxedProduct = Product::where('id', $request->product_id)
                ->first();""",
        test_file=TEST,
        filter='test_the_quote_uses_this_stores_rate_and_never_another_stores',
    ),
    Mutation(
        name='M3 the posted id forwarded straight through, bypassing the product',
        path=API,
        old=DERIVE,
        new="""        if (! empty($request->product_id)) {
            $data['product_tax_id'] = $request->product_id;
        }""",
        test_file=TEST,
        filter='test_the_endpoint_quotes_the_stores_configured_tax',
    ),
    Mutation(
        name="M4 a default group invented for a subtotal-only call",
        path=API,
        old=DERIVE,
        new=DERIVE + """

        if (empty($data['product_tax_id'])) {
            $ssFallback = Tax::where('store_id', $store->id)->first();
            if ($ssFallback) {
                $data['product_tax_id'] = $ssFallback->id;
            }
        }""",
        test_file=TEST,
        filter='test_a_call_naming_no_product_still_answers_zero',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
