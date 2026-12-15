#!/usr/bin/env python3
"""
P4-F029 -- are both halves of the costing fix load-bearing, and does the suite refuse the WRONG one?

Failing-first was 2 of 9 red, one per half. What the mutations add is the pair of wrong fixes:

  M1  the `quantity` tolerance removed. The merchant-side half.
  M2  the associative decode reverted. The till half -- a stdClass that `is_iterable()` refuses.
      This is the mutation that proves the two halves are independent: a key tolerance alone
      leaves it broken, which is why the till has its own case.
  M3  the tolerance reversed so `quantity` wins over `qty`. A line carrying both keys would then
      resolve by key order in a JSON blob.
  M4  the zero guard relaxed to default a missing quantity to 1 -- the tempting "be generous"
      fix, which manufactures cost out of a malformed line.
  M5  the cross-tenant store predicate dropped. The object-shaped decode widened what this method
      reads, so P1-SEC-44's exclusion is re-asserted against the NEW shape rather than assumed to
      have survived it.

All five are expected to be CAUGHT.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

SVC = 'app/Services/OrderFinancialService.php'
TEST = 'tests/Feature/Commerce/ManualOrderProductCostTest.php'

MUTATIONS = [
    Mutation(
        name='M1 the `quantity` tolerance removed',
        path=SVC,
        old="            $qty = (float) ($item['qty'] ?? $item['quantity'] ?? 0);",
        new="            $qty = (float) ($item['qty'] ?? 0);",
        test_file=TEST,
        filter='test_a_merchant_side_line_keyed_quantity_is_costed',
    ),
    Mutation(
        name='M2 the associative decode reverted -- the till half alone',
        path=SVC,
        old='        $items = json_decode($order->product_json, true);',
        new='        $items = json_decode($order->product_json);',
        test_file=TEST,
        filter='test_a_till_order_whose_lines_are_an_object_is_costed',
    ),
    Mutation(
        name='M3 the tolerance reversed so `quantity` beats `qty`',
        path=SVC,
        old="            $qty = (float) ($item['qty'] ?? $item['quantity'] ?? 0);",
        new="            $qty = (float) ($item['quantity'] ?? $item['qty'] ?? 0);",
        test_file=TEST,
        filter='test_a_line_carrying_both_keys_prefers_the_established_one',
    ),
    Mutation(
        name='M4 a missing quantity defaulted to 1 -- cost manufactured from a malformed line',
        path=SVC,
        old="            $qty = (float) ($item['qty'] ?? $item['quantity'] ?? 0);",
        new="            $qty = (float) ($item['qty'] ?? $item['quantity'] ?? 1);",
        test_file=TEST,
        filter='test_a_line_with_no_quantity_at_all_is_still_skipped',
    ),
    Mutation(
        name='M5 the cross-tenant store predicate dropped from the product lookup',
        path=SVC,
        old="""            $product = Product::withoutGlobalScopes()
                ->where('id', $productId)
                ->where('store_id', $order->store_id)
                ->first();""",
        new="""            $product = Product::withoutGlobalScopes()
                ->where('id', $productId)
                ->first();""",
        test_file=TEST,
        filter='test_an_object_shaped_blob_still_refuses_a_foreign_product',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
