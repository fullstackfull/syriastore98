#!/usr/bin/env python3
"""
`P01-D2` / `GAP-009` — MUTATIONS FOR THE DURABLE GATEWAY-RETURN CLAIM.

TWENTY-EIGHT one-change mutations, 26 CAUGHT and TWO DECLARED SURVIVORS, each applied alone, run, and
reverted byte-for-byte by `tests/Support/bin/mutate.py` (which also restores mtime, because three
earlier runs in this repository lied for want of that).

THE FIRST RUN HAD **FIVE** SURVIVORS AND FOUR OF THEM WERE GAPS IN MY OWN TESTS, not safe
mutations. They are recorded because the correction is the useful part:

  - `M4` survived because the two-store case called `GatewayReference::claimState()` DIRECTLY, so
    it was testing the SERVICE's key rather than the key the gateway-return path hands it. It now
    drives two real stores through the real cinetpay route with the same `cpm_trans_id`.
  - `M5` and `M14` survived because NOTHING READ THE STORED ROW. The reference could have lost its
    `checkout:` prefix, and `capture_state` could have asserted `confirmed` — a payment proof
    manufactured from a redirect, which is precisely what D-29.4 forbids — with every behaviour
    case still green. Both are now asserted, with the opposite direction as a control.
  - `M12` survived for a different reason, and the reason is the finding: the branch IS
    UNREACHABLE. See below.

THE TWO DECLARED SURVIVORS, each with its argument:

  `M11` — registering a binding for an UNPROTECTED outcome is a NO-OP, because `GatewayReference::
         bind()` validates independently: it checks `available()`, `usable()`, a non-empty order id
         AND `whereNull('order_id')`, so a reference with no row updates nothing and returns false,
         which the observer ignores. That is defence in depth rather than a gap, and the guard it
         rests on is pinned by `GatewayReferenceIdempotencyTest` ("binding a reference that was
         never claimed writes nothing"). Not forced into a test here, because a case would assert
         the same property the service's own suite already asserts.

  `M12` — the "no claimable identity" branch of `claimGatewayReturnDurably()` is UNREACHABLE BY
         CONSTRUCTION: `claimGatewayReturn()` returns early when `gatewayReturnClaimKeys()` yields
         no key, and that helper reads EXACTLY the same two sources `durableGatewayReference()`
         does. So making the branch refuse changes no behaviour. The guard is kept because the
         agreement is a property and not a law — a third key source on the cache claim would wake
         the branch up, in a fail-open direction nothing has driven — and the AGREEMENT is now
         asserted instead of the branch, by
         `GatewayReplayGuardCensusTest::test_premise_both_claims_key_on_the_same_two_sources`.
         `test_a_checkout_with_no_claimable_identity_still_writes_its_order` drives the fail-open
         one level up, where it really happens.

WHAT EACH GROUP ATTACKS.

  THE REVERT (1-2). (R1) removes the durable claim from `claimGatewayReturn()` entirely -- the
         state `GAP-009` recorded, where the cache claim is the only control. The behaviour case
         must redden on it, because that is the measurement: before this slice all four reachable
         gateway returns wrote a SECOND ORDER once the cache claim had lapsed. (R2) is the subtler
         revert and the one a reviewer should care about most: the claim is still TAKEN but its
         answer is discarded, so a row is written, the replay is recognised, and the handler
         proceeds anyway. That is `PayUPaymentController`'s inert trait import in another spelling
         -- the import is there, the method never calls it -- and it is why the census asserts the
         `return` and not merely the call.

  THE IDENTITY (3-5). (M3) keys the durable row on the posted request instead of the server's
         stored state, which is the defect the whole `GuardsGatewayReturn` trait exists to close:
         a caller who chooses the key can always choose a fresh one. (M4) drops the tenant from the
         key, which would let one store's capture refuse another store's checkout -- a cross-tenant
         denial of service rather than a control. (M5) drops the `checkout:` prefix, so a row keyed
         on OUR nonce becomes indistinguishable from one keyed on a gateway's reference in a table
         an operator reads to chase unreconciled money.

  THE ORDERING AND THE CACHE CLAIM (6-8). (M6) takes the durable claim BEFORE the cache claim, so
         a replay is refused by the database rather than by the cache -- the behaviour looks
         identical and the rollback window silently reopens. (M7) deletes the cache claim and
         leaves only the durable one: every behaviour case still passes and the one case the
         durable claim cannot cover is gone. (M8) makes the guard fail OPEN on a replay.

  THE BIND (9-11). (M9) removes the bind, so every successful checkout enters
         `GatewayReference::unreconciled()` -- D-29.4's queue for captures that produced NO order
         -- and the merchant finance screen lists its own successes as unreconciled money. (M10)
         binds without consuming, so a second order in the same request inherits the first's
         capture. (M11) registers a binding for the UNPROTECTED outcomes too, where no row was
         written, so the observer binds a reference that does not exist.

  `F8` -- THE OPERATOR-FACING SURFACES (27-28). Three shapes reach
         `order_gateway_references.reference`: the gateway's own id, the server's `checkout:<uuid>`
         where the gateway sends none, and `sha1:<digest>` where the gateway's is too long. The
         review JUDGED THE PREFIX THE RIGHT CALL; the finding was the label and the justification.
         (F8a) restores the column header "Provider Reference", which sends a merchant to the
         gateway's dashboard for a value that is not there. (F8b) restores the no-secrets
         argument's claim that `reference` "is the gateway's own public transaction id" -- the
         conclusion holds for all three shapes, the reason given for it did not.

  `F4` -- THE DIVERGENCE CENSUS CAN SEE A DIVERGENCE (25-26). It compared two hard-coded booleans
         and so stayed green when a third key source was added; it now compares the discovered set
         of INPUT sources -- `self::` state keys plus `$this->` calls that take `$request`. Its
         first form matched EVERY `$this->` call, which read `F9`'s `boundedDurableReference()` (a
         bound on a value already in hand) as a third source and reported a divergence that was not
         one. (F4a) adds a real third request-derived source to the cache claim only; (F4b) drops a
         state key from the durable claim only. `M12`'s declared-survivor argument rests on this
         case, so a census that could not see either direction would leave that survivor
         unjustified.

  `F9` -- THE LENGTH BOUND (23-24), and this one was MEASURED ON A REAL MARIADB rather than argued
         (`tests/Support/Security/bin/verify-gateway-reference-length-on-mysql.php`, 9 checks, 0
         failed on 10.11.14). `reference` is `varchar(191)` over a REQUEST-derived value. With
         `strict => false` an over-length value TRUNCATES, so two distinct references collide and a
         legitimate payment is refused as a replay; with `strict => true` -- which is production --
         the insert RAISES with a SQLSTATE that is not 23000, so `claimState()` calls it a store
         fault and FAILS OPEN, letting a shopper switch the durable claim off for their own return
         by sending a long `cpm_trans_id`. (F9a) removes the bound. (F9b) makes it a TRUNCATION
         instead of a digest, which fits the column and reintroduces the collision -- the plausible
         wrong fix, and the one the lax connection already demonstrates.

  `F5` -- THE HOLDER IS `scoped` (22). The review MEASURED that changing it to `singleton` left
         both new files at 31 passed, so the one thing between this design and a cross-customer
         financial record was a word in a provider no test read. A singleton survives between
         requests in a worker that keeps the application alive, so one shopper's capture could be
         bound to the NEXT shopper's order. `take()` being single-use does not cover it: an
         unconsumed claim still leaks.

  `B2` -- EVERY IDENTITY IS CLAIMED (20-21), and this is the finding the third independent
         financial review called blocking. The first version keyed ONE row on a PREFERENCE (the
         gateway reference if present, else the checkout nonce), so two deliveries of the same
         return differing only in that field keyed on different values and neither recognised the
         other -- measured, 1 -> 2 orders in BOTH orders, with the cache claim flushed. It was
         therefore STRICTLY WEAKER than the control it backs up, in exactly the window it exists
         for. (B2a) claims only the first identity, which is that defect restored. (B2b) claims
         only the LAST, which is the other one-row choice and fails the opposite direction -- both
         are driven because a fix for one is not a fix for the other, and a one-row read-the-other
         remedy was measured and rejected for the same reason.

  THE TENANT ON THE BIND (17-19), WHICH CAME OUT OF REVIEWING MY OWN CHANGE RATHER THAN FROM A
         FAILURE. The claim's store is the stored state's; the order's is whatever its handler
         wrote, and `GatewayReference::bind()` predicates on the CLAIM's store so it could not
         refuse a mismatch. What would be written is a CROSS-TENANT FINANCIAL RECORD, silently and
         permanently, since `bind()` never moves an existing binding. (S1) removes the guard, (S2)
         compares the order to itself so it never refuses, and (S3) inverts it so the store that
         SHOULD bind is the one refused -- the positive control in the same case is what catches
         that third one.

  THE ONE OPT-OUT (15-16). (M15) has NMI stop opting out: its claim is taken before the charge and
         released on a DECLINE, so a durable row -- which cannot be released, D-29.4 forbidding it
         -- outlives the release and refuses the shopper's genuine retry. This is not hypothetical;
         it is how the parameter came to exist, found by a red
         `UnguardedOrderWriterTrustBoundaryTest` after the first wiring. (M16) has a SECOND handler
         opt out, which is how an exemption nobody asserts spreads: the next awkward path copies it
         and the coverage claim rots in silence.

  THE FAIL-OPEN BOUNDARY (12-14). (M12) refuses when the table is absent, which would turn the
         production state -- the migration being a no-op there by owner decision -- into a wave of
         failed returns on real payments. (M13) refuses when there is no identity to key on, same
         direction. (M14) swaps `UNKNOWN` for `CONFIRMED`, which would have the row assert that a
         capture succeeded when all this path knows is that a return ARRIVED -- owner decision
         D-29.4 in one word.

Run it from the repository root: `python3 -I tests/Support/bin/mutate-p01d2-durable-claim.py`.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TRAIT = 'app/Http/Controllers/Concerns/GuardsGatewayReturn.php'
OBSERVER = 'app/Observers/OrderObserver.php'

BEHAVIOUR = 'tests/Feature/Commerce/GatewayReturnDurableClaimTest.php'
CENSUS = 'tests/Feature/Commerce/GatewayReplayGuardCensusTest.php'

LAPSED = 'test_a_return_replayed_after_the_cache_claim_has_lapsed_writes_no_second_order'
IS_ROW = 'test_the_claim_that_survives_the_flush_is_a_database_row'
QUEUE = 'test_a_successful_return_leaves_nothing_in_the_operator_review_queue'
NOT_DISPLACED = 'test_the_durable_claim_does_not_displace_the_cache_claim'
TWO_STORES = 'test_two_stores_sharing_a_gateway_reference_do_not_refuse_each_other'
WIRED = 'test_the_durable_reference_is_wired_into_the_gateway_return_claim'

RETURN_DURABLE = """        return $durable
            ? $this->claimGatewayReturnDurably($request, $gateway, $state)
            : true;"""

CACHE_LOOP_HEAD = """        foreach ($keys as $kind => $key) {
            if (Cache::add($key, $gateway, self::GATEWAY_RETURN_CLAIM_TTL)) {
                continue;
            }"""

STORE_FROM_STATE = "        $storeId = $state['store_id'] ?? null;"

NONCE_PREFIX = ("            $candidates[] = $this->boundedDurableReference("
                "'checkout:' . trim($nonce));")

REPLAY_REFUSAL = """        if (\\App\\Services\\GatewayReference::isReplay($outcome)) {"""

REGISTER = """        if (\\App\\Services\\GatewayReference::isProtected($outcome)) {"""

TABLE_ABSENT_PROCEED = """        if ($identities['all'] === []) {"""

CAPTURE_STATE = '            \\App\\Services\\GatewayReference::UNKNOWN'

BIND_CALL = """            foreach ($claim['references'] as $reference) {
                \\App\\Services\\GatewayReference::bind(
                    $claim['store_id'],
                    $claim['gateway'],
                    $reference,
                    $order->getKey()
                );
            }"""

STORE_GUARD = "            if ($orderStore === null || (int) $orderStore !== (int) $claim['store_id']) {"

TAKE_CALL = "            $claim = app(\\App\\Support\\Commerce\\PendingGatewayClaim::class)->take();"

MUTATIONS = [
    # ---- THE REVERT -------------------------------------------------------------------------
    Mutation(
        'R1  the durable claim is gone: the cache claim is the only control (the GAP-009 state)',
        TRAIT, RETURN_DURABLE, '        return true;',
        BEHAVIOUR, LAPSED,
    ),
    Mutation(
        'R2  the claim is TAKEN and its answer DISCARDED (the inert-trait-import shape)',
        TRAIT, RETURN_DURABLE,
        '        $this->claimGatewayReturnDurably($request, $gateway, $state);\n\n        return true;',
        BEHAVIOUR, LAPSED,
    ),

    # ---- THE IDENTITY ----------------------------------------------------------------------
    Mutation(
        'M3  the durable key comes from the POSTED request instead of the stored state',
        TRAIT, STORE_FROM_STATE, "        $storeId = $request->input('store_id');",
        BEHAVIOUR, LAPSED,
    ),
    Mutation(
        'M4  the tenant is dropped from the durable key',
        TRAIT, '                (int) $storeId,\n                $gateway,\n                $reference,',
        '                1,\n                $gateway,\n                $reference,',
        BEHAVIOUR, TWO_STORES,
    ),
    Mutation(
        "M5  the `checkout:` prefix is dropped, so our nonce looks like a gateway's reference",
        TRAIT, NONCE_PREFIX,
        '            $candidates[] = $this->boundedDurableReference(trim($nonce));',
        BEHAVIOUR, 'test_the_stored_row_records_an_unverified_capture_and_says_whose_key_it_is',
    ),

    # ---- THE ORDERING AND THE CACHE CLAIM --------------------------------------------------
    Mutation(
        'M6  the durable claim is taken BEFORE the cache claim, reopening the rollback window',
        TRAIT, CACHE_LOOP_HEAD,
        """        if (! $this->claimGatewayReturnDurably($request, $gateway, $state)) {
            return false;
        }

        foreach ($keys as $kind => $key) {
            if (Cache::add($key, $gateway, self::GATEWAY_RETURN_CLAIM_TTL)) {
                continue;
            }""",
        CENSUS, WIRED,
    ),
    Mutation(
        'M7  the cache claim is removed and only the durable one is left',
        TRAIT, CACHE_LOOP_HEAD,
        """        foreach ($keys as $kind => $key) {
            if (true) {
                continue;
            }""",
        BEHAVIOUR, NOT_DISPLACED,
    ),
    Mutation(
        'M8  the guard fails OPEN on a recognised replay',
        TRAIT, REPLAY_REFUSAL,
        '        if (false && \\App\\Services\\GatewayReference::isReplay($outcome)) {',
        BEHAVIOUR, LAPSED,
    ),

    # ---- THE BIND --------------------------------------------------------------------------
    Mutation(
        'M9  the bind is removed: every success enters the unreconciled-capture queue',
        OBSERVER, BIND_CALL, '',
        BEHAVIOUR, QUEUE,
    ),
    Mutation(
        'M10 the claim is read without being consumed, so a second order inherits it',
        OBSERVER, TAKE_CALL,
        "            $holder = app(\\App\\Support\\Commerce\\PendingGatewayClaim::class);\n"
        "            $claim = $holder->pending() ? ['store_id' => 0, 'gateway' => 'x', 'reference' => 'y'] : null;",
        BEHAVIOUR, QUEUE,
    ),
    Mutation(
        'M11 an UNPROTECTED outcome registers a binding, so the observer binds a row that is absent',
        TRAIT, REGISTER, '        if (! \\App\\Services\\GatewayReference::isReplay($outcome)) {',
        BEHAVIOUR, IS_ROW,
    ),

    # ---- THE FAIL-OPEN BOUNDARY ------------------------------------------------------------
    Mutation(
        'M12 a missing identity REFUSES instead of proceeding (fail-closed on a deploy)',
        TRAIT, TABLE_ABSENT_PROCEED + '\n', TABLE_ABSENT_PROCEED + '\n            return false;\n',
        BEHAVIOUR, 'test_a_checkout_with_no_claimable_identity_still_writes_its_order',
    ),
    Mutation(
        'M13 an unusable store REFUSES instead of proceeding',
        TRAIT, "        if (! is_numeric($storeId) || (int) $storeId <= 0) {",
        "        if (true) {",
        BEHAVIOUR, LAPSED,
    ),
    Mutation(
        'M14 the row asserts the capture CONFIRMED, which this path cannot know (D-29.4)',
        TRAIT, CAPTURE_STATE, '            \\App\\Services\\GatewayReference::CONFIRMED',
        BEHAVIOUR, 'test_the_stored_row_records_an_unverified_capture_and_says_whose_key_it_is',
    ),

    # ---- THE ONE OPT-OUT -------------------------------------------------------------------
    Mutation(
        'M15 NMI stops opting out, so a declined card cannot be retried',
        'app/Http/Controllers/NMIPayController.php',
        "$this->claimGatewayReturn($request, 'nmi', $requests_data, false)",
        "$this->claimGatewayReturn($request, 'nmi', $requests_data)",
        'tests/Feature/Commerce/UnguardedOrderWriterTrustBoundaryTest.php',
        'test_a_declined_card_leaves_the_checkout_retryable',
    ),
    Mutation(
        'M16 a SECOND handler opts out, which is how an exemption spreads',
        'app/Http/Controllers/CinetPayController.php',
        "$this->claimGatewayReturn($request, 'cinetpay', $requests_data)",
        "$this->claimGatewayReturn($request, 'cinetpay', $requests_data, false)",
        CENSUS, 'test_the_durable_claim_covers_every_guarded_return_but_the_one_that_releases',
    ),

    # ---- THE TENANT ON THE BIND ------------------------------------------------------------
    Mutation(
        'S1  the store-match guard is removed (a cross-tenant financial record)',
        OBSERVER, STORE_GUARD, '            if (false) {',
        BEHAVIOUR, 'test_a_capture_is_not_bound_to_an_order_in_another_store',
    ),
    Mutation(
        'S2  the guard compares the order to ITSELF, so it never refuses',
        OBSERVER, STORE_GUARD,
        "            if ($orderStore === null || (int) $orderStore !== (int) $orderStore) {",
        BEHAVIOUR, 'test_a_capture_is_not_bound_to_an_order_in_another_store',
    ),
    Mutation(
        'S3  the guard inverts, refusing the store that SHOULD bind',
        OBSERVER, STORE_GUARD,
        "            if ($orderStore === null || (int) $orderStore === (int) $claim['store_id']) {",
        BEHAVIOUR, 'test_a_capture_is_not_bound_to_an_order_in_another_store',
    ),

    # ---- `B2`: EVERY IDENTITY --------------------------------------------------------------
    Mutation(
        'B2a only the FIRST identity is claimed (the shipped defect restored)',
        TRAIT, "        foreach ($identities['all'] as $reference) {",
        "        foreach (array_slice($identities['all'], 0, 1) as $reference) {",
        BEHAVIOUR, 'test_a_replay_that_changes_which_identity_it_carries_is_still_refused',
    ),
    Mutation(
        'B2b only the LAST identity (the nonce) is claimed -- the cross-checkout shape',
        TRAIT, "        foreach ($identities['all'] as $reference) {",
        "        foreach (array_slice($identities['all'], -1) as $reference) {",
        BEHAVIOUR, 'test_a_fresh_checkout_replaying_an_old_payment_is_refused',
    ),

    # ---- `F5`: the holder's lifetime --------------------------------------------------------
    Mutation(
        'F5  the holder becomes a singleton, so a claim can outlive its request',
        'app/Providers/AppServiceProvider.php',
        '$this->app->scoped(\\App\\Support\\Commerce\\PendingGatewayClaim::class);',
        '$this->app->singleton(\\App\\Support\\Commerce\\PendingGatewayClaim::class);',
        BEHAVIOUR, 'test_the_pending_claim_holder_is_request_scoped_and_not_a_singleton',
    ),

    # ---- `F9`: the length bound ------------------------------------------------------------
    Mutation(
        'F9a the length bound is removed, so a request-derived reference reaches the column raw',
        TRAIT, '        if (strlen($reference) <= 191) {', '        if (true) {',
        BEHAVIOUR, 'test_an_over_length_gateway_reference_is_bounded_and_does_not_collide',
    ),
    Mutation(
        'F9b the bound TRUNCATES instead of digesting (the plausible wrong fix)',
        TRAIT, "        return 'sha1:' . sha1($reference);",
        '        return substr($reference, 0, 191);',
        BEHAVIOUR, 'test_an_over_length_gateway_reference_is_bounded_and_does_not_collide',
    ),

    # ---- `F4`: the divergence census -------------------------------------------------------
    Mutation(
        'F4a a THIRD request-derived key source is added to the CACHE claim only',
        TRAIT,
        "        $reference = $this->gatewayTransactionReference($request, $gateway);\n"
        "        if ($reference !== null) {",
        "        $reference = $this->gatewayTransactionReference($request, $gateway);\n"
        "        $extra = $this->serverPayableAmount($request, $state);\n"
        "        if ($reference !== null) {",
        CENSUS, 'test_premise_both_claims_key_on_the_same_two_sources',
    ),
    Mutation(
        'F4b a state key is dropped from the DURABLE claim only',
        TRAIT,
        "        $nonce = $state[self::CHECKOUT_NONCE_KEY] ?? null;\n\n"
        "        if (is_string($nonce) && trim($nonce) !== '') {\n"
        "            $candidates[] = $this->boundedDurableReference('checkout:' . trim($nonce));",
        "        $nonce = null;\n\n"
        "        if (is_string($nonce) && trim($nonce) !== '') {\n"
        "            $candidates[] = $this->boundedDurableReference('checkout:' . trim($nonce));",
        CENSUS, 'test_premise_both_claims_key_on_the_same_two_sources',
    ),

    # ---- `F8`: the operator-facing surfaces ------------------------------------------------
    Mutation(
        'F8a the column header goes back to "Provider Reference"',
        'resources/views/finance/unreconciled-captures.blade.php',
        "<th scope=\"col\">{{ __('Payment reference') }}</th>",
        "<th scope=\"col\">{{ __('Provider Reference') }}</th>",
        BEHAVIOUR, 'test_the_review_surfaces_do_not_claim_every_reference_is_the_gateways',
    ),
    Mutation(
        'F8b the no-secrets argument claims every reference is the gateway\'s again',
        'app/Http/Controllers/StoreFinanceController.php',
        '         * `amount` and `capture_state` are values the merchant already owns',
        "         * `reference` is the gateway's own public transaction id, `amount` and "
        '`capture_state` are values the merchant already owns',
        BEHAVIOUR, 'test_the_review_surfaces_do_not_claim_every_reference_is_the_gateways',
    ),
]

if __name__ == '__main__':
    print(__doc__)
    sys.exit(run(MUTATIONS))
