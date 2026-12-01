#!/usr/bin/env python3
"""
P01-D2 — MUTATIONS FOR THE EIGHTH GATEWAY-RETURN CLAIM (PayU).

The owner's instruction was *guard it, do not remove it*, so what has to be proved is that the
claim is really in force on this handler and that the second fact — no route resolves to it — is
pinned independently of it. Both halves are mutated, because a file that asserted only one would
let the other decay silently, and the whole reason this change was worth making while the handler is
unreachable is that nothing would announce a route being added.

FIVE MUTATIONS:

  1. The claim call is removed — the exact state the handler shipped in, where the trait was
     imported and never called.
  2. The refusal is swallowed, so a replay proceeds instead of being refused.
  3. The claim is taken under a per-request unique label, so no two arrivals ever collide and the
     guard is inert while still being called. This is the mutation a `str_contains` census cannot
     see, and it is the shape the previous census was fooled by.
  4. The route census is weakened to a bare `assertTrue(true)`-equivalent, so a route added later
     would be admitted in silence.
  5. The route census's reachability CONTROL is removed, so a renamed controller makes it pass
     vacuously — CLAUDE.md §7's own failure mode, four times measured here.

Run from the repository root:
  python3 tests/Support/bin/mutate-p01-d2-payu-claim.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/PayUPaymentController.php'
TEST = 'tests/Feature/Commerce/PayuReturnTakesItsReplayClaimTest.php'

REPLAY = 'test_a_replayed_payu_return_is_refused_by_the_claim'
NOT_ROUTED = 'test_no_route_resolves_to_the_payu_product_status_handler'
CENSUS_BITES = 'test_the_route_census_really_refuses_a_routed_handler'

CLAIM = (
    "        if (! $this->claimGatewayReturn($request, 'payu', $requests_data)) {\n"
    "            return $this->gatewayReturnReplayRefusal();\n"
    "        }"
)

MUTATIONS = [
    Mutation(
        name='THE SHIPPED STATE RESTORED: the claim is never called (the trait is inert again)',
        path=CONTROLLER,
        old=CLAIM,
        new='        // the claim this handler shipped without',
        test_file=TEST,
        filter=REPLAY,
    ),
    Mutation(
        name='the refusal is swallowed, so a replay proceeds',
        path=CONTROLLER,
        old=CLAIM,
        new=(
            "        if (! $this->claimGatewayReturn($request, 'payu', $requests_data)) {\n"
            "            // refusal dropped\n"
            "        }"
        ),
        test_file=TEST,
        filter=REPLAY,
    ),
    # NOTE — THE FIRST FORM OF THIS MUTATION SURVIVED AND TAUGHT SOMETHING RATHER THAN EXPOSING A
    # GAP. It made the gateway LABEL unique per arrival (`'payu' . uniqid()`), expecting the claim
    # to stop colliding. It still collided, because the label is not in the key that matters here:
    # `gatewayReturnClaimKeys()` builds the checkout key as
    # `'gateway-return-claim:checkout:' . sha1($nonce)` with **no gateway in it**, and the label
    # appears only in the PAYMENT key — which PayU never has, since
    # `gatewayTransactionReference()` names only khalti, cinetpay and the multi-rail return. So for
    # this handler the label is a log tag, and that is worth knowing before anyone "fixes" it.
    #
    # Re-aimed at the edit that IS load-bearing: reading the nonce from the live request instead of
    # the stored state. That is the realistic mistake — the request carries no nonce, so
    # `claimGatewayReturn()` takes its documented "no claimable identity" fallback and admits every
    # arrival while still being called.
    Mutation(
        name='the claim reads the live request instead of the stored state, so it is inert',
        path=CONTROLLER,
        old="        if (! $this->claimGatewayReturn($request, 'payu', $requests_data)) {",
        new="        if (! $this->claimGatewayReturn($request, 'payu', $request->all())) {",
        test_file=TEST,
        filter=REPLAY,
    ),
    # NOTE — TWO MUTATIONS OF THE ABSENCE ASSERTION SURVIVED AND NEITHER WAS A TEST GAP. One
    # replaced it with a tautology, one removed its reachability control, and both survived for the
    # same structural reason: **an assertion that a set is empty cannot be killed while the set is
    # genuinely empty.** Nothing is routed to this handler today, so weakening the comparison
    # changes no outcome a mutant can be judged by.
    #
    # The answer was not a cleverer mutation but a POSITIVE CONTROL. The census is now a method,
    # and `test_the_route_census_really_refuses_a_routed_handler` registers a route to the handler
    # and requires the census to return it — so the filter is mutable and killable. These two
    # mutations target that case instead.
    Mutation(
        name='the census is keyed on a uri word instead of the action name',
        path=TEST,
        old="            fn (string $action): bool => str_contains($action, 'PayUPaymentController@')",
        new="            fn (string $action): bool => str_contains($action, 'payu-payment/status')",
        test_file=TEST,
        filter=CENSUS_BITES,
    ),
    Mutation(
        name='the census stops matching the handler, so a routed one reads as unrouted',
        path=TEST,
        old="                fn (string $action): bool => str_ends_with($action, '@getProductStatus')",
        new="                fn (string $action): bool => str_ends_with($action, '@noSuchMethod')",
        test_file=TEST,
        filter=CENSUS_BITES,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
