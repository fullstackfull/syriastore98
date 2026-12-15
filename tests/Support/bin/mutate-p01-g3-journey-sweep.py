#!/usr/bin/env python3
r"""
P01-G3 — MUTATIONS FOR THE JOURNEY CROSS-TENANT SWEEP.

§G step 3 asks for *"a cross-tenant attempt at EVERY step of both journeys, with a merchant, a
customer and a driver token"*. `tests/Feature/Journeys/JourneyCrossTenantSweepTest.php` is that
sweep, and it PASSED on its first complete run -- which in this repository is the state that has to
be disbelieved until it has been falsified. These seven mutations are the falsification.

They are chosen to hit each of the sweep's four distinct instruments, because a sweep that caught
nothing through one of them would still read green:

  1. THE OBJECT AXIS (`assertNoForeignObjectWasServed`). The store predicate removed from
     `HomeController::product_detail()`, so store A's public storefront serves store B's product.
     THIS MUTATION SURVIVED THE FIRST VERSION OF THE SWEEP and is why that assertion exists: store
     A's own catalogue is published on purpose, so the "no private data of store A" rule has nothing
     to say about a page that discloses store B's.
  2. THE SNAPSHOT, through a READ predicate -- AND THIS ONE IS A DECLARED SURVIVOR, which is
     information rather than a gap. The store predicate removed from
     `OrderRefundController::findRefundInCurrentStore()` changes nothing a foreign merchant can
     reach, because `App\Models\OrderRefund` IS allowlisted in `config/tenancy.php`'s
     `scoped_models` (:216) and a merchant with a `current_store` resolves a tenant -- so
     `StoreScope` adds the same predicate the handler just lost. TWO INDEPENDENT CONTROLS, and
     removing either leaves the other. Mutation `2b` removes BOTH, in the one shape this bypass
     really takes (`withoutGlobalScopes()` on the lookup), and IS caught -- so the pair states the
     fact rather than letting a survivor sit unexplained. `expected='survives'` makes the harness
     check it in both directions: if the global scope ever stops covering this, `2` becomes CAUGHT
     and the harness fails on that, which is how the reasoning above gets re-read.
  3. THE SNAPSHOT, through an AUTHORIZATION gate. `order_status_change`'s `authorize()` removed, so
     a foreign merchant moves another store's order through fulfilment.
  4. THE DISCLOSURE RULE on the panel surface. The store predicate removed from
     `OrderDataTable::query()`, so a foreign merchant's own order list carries store A's orders.
  5. THE GUEST-BASKET RULE. P4-F003's cross-store refusal removed from
     `CartController::product_cartlist()`, so a shopper signed in at store B writes a basket line in
     store A carrying store B's `customer_id` -- a line filed against an identity the caller is not.
  6. THE POPULATION RATCHET. A leg added to `CustomerJourneyTest`'s journey method with no probe in
     the sweep. Without this the word "every" in §G step 3 would be a claim rather than a
     measurement: the sweep's population is READ OUT OF the journeys.
  7. THE SWEEP'S OWN PREMISE, mutated in the test rather than in the application. The XHR header
     dropped from `dataTableLeg()`, so yajra serves the empty HTML shell. Three probes
     (`product.catalogue`, `order.list`, `refund.queue`) then assert the absence of a datum from a
     body that never carries one for anybody -- the vacuous pass. `assertIsTheAjaxLeg()` is what
     refuses it, and this mutation is what proves that guard is load-bearing.

Run from the repository root:
  python3 tests/Support/bin/mutate-p01-g3-journey-sweep.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

SWEEP = 'tests/Feature/Journeys/JourneyCrossTenantSweepTest.php'
CUSTOMER_JOURNEY = 'tests/Feature/Journeys/CustomerJourneyTest.php'

SWEEP_TEST = 'test_no_foreign_principal_can_act_at_any_step_of_either_journey'
CENSUS_TEST = 'test_every_step_of_both_journeys_has_a_cross_tenant_probe'
CONTROL_TEST = 'test_control_the_rightful_principal_is_admitted_at_every_probed_step'

MUTATIONS = [
    Mutation(
        name="1. the storefront product detail loses its store predicate "
             "(store A's shop serves store B's product)",
        path='app/Http/Controllers/HomeController.php',
        old="        $product = Product::where('slug', $product_slug)->where('store_id', $store_id)->first();",
        new="        $product = Product::where('slug', $product_slug)->first();",
        test_file=SWEEP,
        filter=SWEEP_TEST,
    ),
    Mutation(
        name="2. the refund lookup loses its store predicate "
             "(a foreign merchant accepts another store's return)",
        path='app/Http/Controllers/OrderRefundController.php',
        # ANCHOR RE-POINTED 2026-12-02: `GAP-1228` added a `filter_var` parse and an `(int)` cast
        # to this lookup, so the previous anchor (`where('id', $refundId)`) matched ZERO times and
        # this mutation and `2b` were reported as survivors that had NEVER BEEN APPLIED -- the
        # stale-citation class CLAUDE.md records, where the CLAIM is still true and the KEY rotted.
        # The store predicate is intact at `OrderRefundController::findRefundInCurrentStore()`;
        # nothing about the equivalence argument below changed.
        old="        return OrderRefund::where('id', (int) $refundId)\n            ->where('store_id', $storeId)\n            ->first();",
        new="        return OrderRefund::where('id', (int) $refundId)\n            ->first();",
        test_file=SWEEP,
        filter=SWEEP_TEST,
        expected='survives',
    ),
    Mutation(
        name="2b. the refund lookup loses BOTH controls -- the handler's predicate and the "
             "global scope -- in the shape the bypass really takes",
        path='app/Http/Controllers/OrderRefundController.php',
        # ANCHOR RE-POINTED 2026-12-02 for the same reason as mutation 2 above.
        old="        return OrderRefund::where('id', (int) $refundId)\n            ->where('store_id', $storeId)\n            ->first();",
        new="        return OrderRefund::withoutGlobalScopes()->where('id', (int) $refundId)->first();",
        test_file=SWEEP,
        filter=SWEEP_TEST,
    ),
    Mutation(
        name="3. `order_status_change` loses its authorization gate "
             "(a foreign merchant fulfils another store's order)",
        path='app/Http/Controllers/OrderController.php',
        old="        $this->authorize('updateStatus', $order);\n\n        /*\n         * P2.5-ORD-12. NO STATUS CHOSEN IS NOT A STATUS CHANGE",
        new="        /*\n         * P2.5-ORD-12. NO STATUS CHOSEN IS NOT A STATUS CHANGE",
        test_file=SWEEP,
        filter=SWEEP_TEST,
    ),
    Mutation(
        name="4. the order list's DataTable loses its store predicate "
             "(a foreign merchant's own list carries store A's orders)",
        path='app/DataTables/OrderDataTable.php',
        old="        if (empty($storeId)) {\n            $query->whereRaw('1 = 0');\n        } else {\n            $query->where('store_id', $storeId);\n        }",
        new="        if (empty($storeId)) {\n            $query->whereRaw('1 = 0');\n        }",
        test_file=SWEEP,
        filter=SWEEP_TEST,
    ),
    Mutation(
        name="5. add-to-cart loses P4-F003's cross-store refusal "
             "(store B's shopper fills a basket in store A under their own id)",
        path='app/Http/Controllers/CartController.php',
        old="        if (\n            $customer\n            && $customer->store_id !== null\n            && (int) $customer->store_id !== (int) $store->id\n        ) {\n            return Utility::error(['message' => __('Something went wrong')]);\n        }",
        new="        if (false) {\n            return Utility::error(['message' => __('Something went wrong')]);\n        }",
        test_file=SWEEP,
        filter=SWEEP_TEST,
    ),
    Mutation(
        name="6. the customer journey grows a leg the sweep has no probe for",
        path=CUSTOMER_JOURNEY,
        old="        $cartPage = $this->asAShopper($shopper)->get('/' . $store->slug . '/cart');\n        $this->leg('cart: cart page', $cartPage->getStatusCode(), 200);",
        new="        $cartPage = $this->asAShopper($shopper)->get('/' . $store->slug . '/cart');\n        $this->leg('cart: cart page', $cartPage->getStatusCode(), 200);\n        $this->leg('cart: a step nobody probed', 200, 200);",
        test_file=SWEEP,
        filter=CENSUS_TEST,
    ),
    Mutation(
        name="7. the sweep's own DataTable leg drops its XHR header, so yajra serves the "
             "row-less shell and three probes would pass vacuously",
        path=SWEEP,
        old="            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])",
        new="            ->withHeaders(['Accept' => 'application/json'])",
        test_file=SWEEP,
        filter=CONTROL_TEST,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
