#!/usr/bin/env python3
"""
MUTATIONS FOR THE CROSS-REPO RESPONSE-KEY GATE.

The hole: `Api\\DashboardController::OrderList` paginates whole `Order` models with no `select()`, so
`order_source` reaches the shipped Flutter app only as a side effect. Its sibling `Top_orders`, in
the same controller, HAS a `select()` that omits the column — so the breaking change has already
been written once, next door. If it were written here, every test in both repositories would stay
green and the failure would land on an installed phone.

THE FIRST MUTATION IS THE ONE THE COORDINATOR NAMED: add a `select()` to `OrderList` that drops
`order_source`, and require the gate to go red. It is the exact edit `Top_orders` already contains.

The rest guard the gate's own structure, because a cross-repo check that passes by not looking is
worse than none:

  2. The same drop on `vieworder`'s four `fulfilment_*` keys, so the gate is not accidentally
     specific to one endpoint.
  3. The `ledger` block dropped from `customerlist` — the P05-08 half, on a surface whose keys this
     project has already batched for owner decision.
  4. The endpoint-coverage comparison weakened to a subset, so a FIFTH published endpoint would be
     silently unvisited. That is the "passes by not looking" failure in its purest form.
  5. The artifact's `response_keys_read` emptied, which must fail rather than vacuously pass — a
     gate reading an empty authority asserts nothing and would say it had.

NOTHING HERE MUTATES A LIST OF KEYS, because there is no list of keys to mutate: the authority is
the Flutter repository's published block, copied verbatim. That is the point of the design and it is
also why mutation 5 exists — the only way this gate can be hollowed out is by emptying its source.

Run from the repository root:
  python3 tests/Support/bin/mutate-shipped-client-response-keys.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

DASHBOARD = 'app/Http/Controllers/Api/DashboardController.php'
ARTIFACT = 'tests/Support/ApiContract/manifests/flutter-response-keys-read.json'
TEST = 'tests/Contract/ShippedClientResponseKeysContractTest.php'

SENT = 'test_every_response_key_the_shipped_client_reads_is_still_sent'
COVERED = 'test_every_published_endpoint_has_a_driver_in_this_file'
CONTROL = 'test_the_coverage_comparison_objects_to_an_endpoint_nothing_drives'

MUTATIONS = [
    Mutation(
        name="THE NAMED ONE: OrderList gains a select() that drops order_source (Top_orders' shape)",
        path=DASHBOARD,
        old="    $orders = $query\n        ->orderByDesc('id')\n        ->paginate($request->input('per_page', 10));",
        new="    $orders = $query\n        ->select('id', 'product_order_id', 'final_price', 'delivered_status', 'payment_status', 'created_at')\n        ->orderByDesc('id')\n        ->paginate($request->input('per_page', 10));",
        test_file=TEST,
        filter=SENT,
    ),
    Mutation(
        name="vieworder stops sending the four fulfilment_* keys ORD-008 shipped",
        path=DASHBOARD,
        # ANCHORED ON ViewOrder's OWN ASSIGNMENT, not on `'fulfilment_stage' =>`, which occurs
        # three times in this file (two of them in the WRITE path's envelopes). The harness
        # requires an anchor to occur exactly once, which is what caught the ambiguity.
        old="    $order['fulfilment_stage'] = \\App\\Support\\Orders\\FulfilmentStage::NOT_STARTED;",
        new="    $order['fulfilment_stage_removed_by_mutation'] = \\App\\Support\\Orders\\FulfilmentStage::NOT_STARTED;",
        test_file=TEST,
        filter=SENT,
    ),
    Mutation(
        name="customerlist stops sending the ledger block (the P05-08 half)",
        path=DASHBOARD,
        # `'ledger' => self::customerLedgerPayload(` occurs twice -- once per endpoint -- so the
        # anchor carries its own indentation, which differs between the two call sites
        # (CustomerList at 16 spaces, getCustomerOrdersApi at 20).
        old="                'ledger' => self::customerLedgerPayload(\n                    $ledgerFigures[",
        new="                'ledger_removed_by_mutation' => self::customerLedgerPayload(\n                    $ledgerFigures[",
        test_file=TEST,
        filter=SENT,
    ),
    # NOTE — THE FIRST FORM OF THIS MUTATION SURVIVED, AND NOT BECAUSE THE TEST WAS WEAK. It
    # weakened the set-equality assertion to a subset check, and today the published set and the
    # driven set are EQUAL, so every weaker comparison still holds: **an equality assertion over
    # two equal sets cannot be killed from outside.** The answer was a positive control, not a
    # cleverer mutation: the comparison is now a pure method and
    # `test_the_coverage_comparison_objects_to_an_endpoint_nothing_drives` feeds it a fifth
    # endpoint. These two mutations target that, where there is something to find.
    Mutation(
        name='the coverage comparison stops objecting to a published endpoint nothing drives',
        path=TEST,
        old="        if ($published === $driven) {\n            return null;\n        }",
        new="        if (array_intersect($published, $driven) === $published) {\n            return null;\n        }",
        test_file=TEST,
        filter=CONTROL,
    ),
    Mutation(
        name='the objection stops naming the endpoint, so a reader cannot act on it',
        path=TEST,
        old='            "published but not driven: %s; driven but not published: %s",',
        new='            "the endpoint sets disagree",',
        test_file=TEST,
        filter=CONTROL,
    ),
    # NOTE — THE FIRST FORM OF THIS MUTATION SURVIVED BECAUSE IT CHANGED NOTHING: it ADDED a key
    # (`response_keys_read_disabled_by_mutation`) and left the real `response_keys_read` in place,
    # so the gate read the same authority it always had. The same duplicate-key-shaped mistake as
    # the P01-A3 ledger mutations. It now RENAMES the real key, so the block is genuinely absent.
    # NOTE -- THIS ONE SURVIVED ON 2026-12-13 AND IS WHY THE DRIVERS NOW RETURN A SLICE. It is the
    # exact edit this harness exists to catch -- a published key removed from an explicit column
    # list -- on an endpoint the gate had just been extended to cover, and it passed. The cause was
    # not the mutation and not the drivers: `keyNamesIn()` searches by NAME at any depth, and
    # `ApiResponser::success()` wraps every payload in `{status, message, data}`, so the envelope's
    # own `status` satisfied the brand ROW's `status`. Generic key names are the blind spot of a
    # by-name search, and three of the ten endpoints publish them. The drivers now return the slice
    # the client reads (`sliceOf()`), which is endpoint knowledge rather than key knowledge, and
    # this mutation is kept as the permanent control for that.
    Mutation(
        name="productbrandlist drops `status` from its explicit column list (the envelope's own "
             'status key used to satisfy it)',
        path=DASHBOARD,
        old="->get(['id', 'name', 'slug', 'logo', 'status', 'is_popular'])",
        new="->get(['id', 'name', 'slug', 'logo', 'is_popular'])",
        test_file=TEST,
        filter=SENT,
    ),
    Mutation(
        name='productlabellist drops `name` from its explicit column list',
        path=DASHBOARD,
        old="->get(['id', 'name', 'slug', 'status'])",
        new="->get(['id', 'slug', 'status'])",
        test_file=TEST,
        filter=SENT,
    ),
    # AND THE OTHER DIRECTION FOR THE SLICE ITSELF: a path that no longer resolves must fail here
    # rather than fall back to searching the whole response, which is how the envelope got in.
    Mutation(
        name='a client-read slice path goes stale and the search widens back to the envelope',
        path=TEST,
        old="                ), 'data', 'top_orders');",
        new="                ), 'data', 'top_orders_renamed_by_mutation');",
        test_file=TEST,
        filter=SENT,
    ),
    Mutation(
        name='the published block goes missing, which must fail rather than pass vacuously',
        path=ARTIFACT,
        old='"response_keys_read": {',
        new='"response_keys_read_renamed_by_mutation": {',
        test_file=TEST,
        filter=SENT,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
