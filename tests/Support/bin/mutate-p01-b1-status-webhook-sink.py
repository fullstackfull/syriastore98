#!/usr/bin/env python3
"""
P01-B1 / P01-B2 — MUTATIONS FOR THE STATUS-CHANGE WEBHOOK SINK.

`P01-B1`'s next action names *"fix the webhook sink selection to the order's store"* and `P01-B2`'s
gap calls the same thing *"one operator-reachable cross-store webhook disclosure"*. The fix picks
the sink from `$d_order->store_id` instead of `getCurrentStore()`.

FOUR MUTATIONS, and the last two matter as much as the first: a fix that refuses everything would
pass a test that only checks "the wrong store did not receive it", so the merchant's own path is
mutated too.

  1. The defect restored verbatim — the sink back to the caller's current store.
  2. The fallback inverted, so the actor's store wins whenever it is set (which is always, for a
     signed-in merchant) — i.e. the defect reintroduced through the fallback rather than the
     primary.
  3. The sink refuses everything, so nothing is ever sent.
  4. The order's id is replaced by the caller's store id in the lookup, which is the same defect
     written a different way.

Run from the repository root:
  python3 tests/Support/bin/mutate-p01-b1-status-webhook-sink.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/OrderController.php'
TEST = 'tests/Feature/Security/StatusChangeWebhookGoesToTheOrdersStoreTest.php'

OPERATOR = 'test_an_operator_changing_another_stores_order_does_not_post_it_to_their_own_stores_webhook'
MERCHANT = 'test_a_merchant_acting_on_their_own_order_still_reaches_their_own_webhook'

MUTATIONS = [
    Mutation(
        name='THE DEFECT RESTORED: the sink goes back to the caller\'s current store',
        path=CONTROLLER,
        old='            $webhookStoreId = $d_order->store_id ?? null;',
        new='            $webhookStoreId = getCurrentStore();',
        test_file=TEST,
        filter=OPERATOR,
    ),
    Mutation(
        name='the fallback is inverted, so the actor\'s store wins whenever it is set',
        path=CONTROLLER,
        old='            if (empty($webhookStoreId)) {\n                $webhookStoreId = getCurrentStore();\n            }',
        new='            if (! empty(getCurrentStore())) {\n                $webhookStoreId = getCurrentStore();\n            }',
        test_file=TEST,
        filter=OPERATOR,
    ),
    Mutation(
        name='the sink refuses everything, so no merchant ever gets their webhook',
        path=CONTROLLER,
        old='            $webhookStore = empty($webhookStoreId) ? null : Store::find($webhookStoreId);',
        new='            $webhookStore = null;',
        test_file=TEST,
        filter=MERCHANT,
    ),
    Mutation(
        name='the lookup takes the caller\'s store id although the store was resolved correctly',
        path=CONTROLLER,
        old="            $webhook = empty($webhookStore) ? null : Utility::webhook($module, $webhookStore->id);",
        new="            $webhook = empty($webhookStore) ? null : Utility::webhook($module, getCurrentStore());",
        test_file=TEST,
        filter=OPERATOR,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
