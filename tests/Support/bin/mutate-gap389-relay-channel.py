#!/usr/bin/env python3
"""
`GAP-389` -- MUTATION RUN. The relay checkout's channel gate, all THREE doors, both directions.

Each mutation below is a one-line change that SHOULD break a named test. A mutation that SURVIVES
means the test it is paired with passes for a reason other than the one it claims.

The mutations are chosen for the properties the fix actually promises, and the owner's acceptance
condition is one of them:

  THE CHANNEL COMES FROM THE MATCHED ROUTE. Mutation 4 puts it back on the body, which is the
  obvious implementation and the wrong one: a predicate built from caller-supplied input compares
  the caller's own two values. It is killed only because the refusal assertions are keyed on the
  REASON -- with the channel taken from the body, a mismatched post is still refused, by the FLAG
  limb instead of the channel limb, so a test that asked only "was it refused" could not see it.
  That is the point of `RelayChannelOrderGateTest::assertRelayRefusal()`.

  THE STORE COMES FROM THE ROUTE TOO. Mutation 5 lets the BODY name the store whose flag is read,
  which is the shape of four separate defects recorded in `CLAUDE.md`.

  THE FLAG IS THE LITERAL `on`. Mutation 3 is `!empty()`, which admits `off`, `1` and `true`.

  EACH LIMB SEPARATELY. Mutations 1, 2, 6, 7 and 8 remove one refusal at a time, so neither limb
  can be resting on the other.

  AND THE TWO DIRECTIONS THAT WOULD BE WORSE THAN THE DEFECT. Mutation 9 refuses an ENABLED store's
  relay order and mutation 10 widens the `order-save` rule to every `payment_type` -- a control that
  stops a store selling is the failure this project names worst, and the owner's acceptance
  condition is that an enabled store sees no change at all.

DOOR 3, ADDED 2026-11-30 (mutations 13 to 18). `PaymentController::getProductStatus()` -- the
generic storefront gateway return -- reached the same end state from a stored `whatsapp` checkout
with no channel flag and no principal, and was measured doing so on the tree that had already closed
the other two doors. Its gate has no channel limb (there is no matched channel on a route that
serves roughly forty rails), so the mutations are different in kind:

  THE SOURCE OF THE PAYMENT TYPE AND OF THE STORE. Mutation 17 lets the request BODY name the store
  whose flag is read and mutation 18 reads the ROUTE's store instead of the store the order is
  actually written to -- which is NOT the same store: a checkout initiated on store A and returned
  through `{B-slug}/get-payment-status` writes A's order, measured.

  AND THE TWO DIRECTIONS AGAIN, SHARPER HERE THAN ON DOOR 1. This handler is every legitimate
  gateway return's writer, so mutation 15 (refuse an enabled store) and mutation 16 (judge a
  NON-relay `payment_type`) are the mutations that matter most: 16 is the one that would break every
  `cod`, `stripe` and `payu` checkout on the platform.

Run: `python3 tests/Support/bin/mutate-gap389-relay-channel.py` from the repository root.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CHANNEL = 'app/Support/Commerce/RelayChannel.php'
RELAY = 'app/Http/Controllers/PaymentController.php'
RULE = 'app/Rules/StoreOffersRelayChannel.php'
API = 'app/Http/Controllers/Api/ApiController.php'

TEST = 'tests/Feature/Security/RelayChannelOrderGateTest.php'

MUTATIONS = [
    Mutation(
        name='1. the channel-match limb is dropped',
        path=CHANNEL,
        old='if ($channel === null || self::canonicalise($paymentType) !== $channel) {',
        new='if ($channel === null) {',
        test_file=TEST,
        filter='test_the_telegram_uri_refuses_a_body_naming_the_other_channel',
    ),
    Mutation(
        name='2. the flag limb is dropped',
        path=CHANNEL,
        old='return self::isEnabledFor($channel, $storeId) ? null : self::DISABLED_REFUSAL;',
        new='return null;',
        test_file=TEST,
        filter='test_a_store_that_never_enabled_the_channel_takes_no_relay_order',
    ),
    Mutation(
        name='3. the flag check accepts anything non-empty instead of the literal on',
        path=CHANNEL,
        old="return Utility::GetValueByName($flag, $storeId) === 'on';",
        new='return ! empty(Utility::GetValueByName($flag, $storeId));',
        test_file=TEST,
        filter='test_a_channel_flag_that_is_not_on_is_not_enabled',
    ),
    Mutation(
        name='4. the channel is resolved from the BODY instead of the matched route',
        path=CHANNEL,
        old='$channel = self::forRouteName($request->route() ? $request->route()->getName() : null);',
        new='$channel = self::canonicalise($paymentType);',
        test_file=TEST,
        filter='test_the_whatsapp_uri_refuses_a_body_naming_the_other_channel',
    ),
    Mutation(
        name="5. the BODY may name the store whose flag is read",
        path=RELAY,
        old="RelayChannel::refusalFor($request, $store->id, $requests_data['payment_type'] ?? null)",
        new="RelayChannel::refusalFor($request, $requests_data['store_id'] ?? $store->id, $requests_data['payment_type'] ?? null)",
        test_file=TEST,
        filter='test_one_stores_enabled_channel_does_not_open_anothers',
    ),
    Mutation(
        name='6. the whole gate is removed from the relay order writer',
        path=RELAY,
        old="if ($ssRelayRefusal = \\App\\Support\\Commerce\\RelayChannel::refusalFor($request, $store->id, $requests_data['payment_type'] ?? null)) {",
        new='if (false) {',
        test_file=TEST,
        filter='test_a_store_that_never_enabled_the_channel_takes_no_relay_order',
    ),
    Mutation(
        name="7. the rule is detached from order-save's validation",
        path=API,
        old="['required', new \\App\\Rules\\StoreOffersRelayChannel($store->id)]",
        new="'required'",
        test_file=TEST,
        filter='test_order_save_refuses_a_relay_channel_the_store_does_not_offer',
    ),
    Mutation(
        name='8. the rule stops failing',
        path=RULE,
        old='if (! RelayChannel::isEnabledFor($channel, $this->storeId)) {',
        new='if (false) {',
        test_file=TEST,
        filter='test_order_save_refuses_the_other_relay_channel_as_well',
    ),
    Mutation(
        name='9. an ENABLED store is refused too (the control that stops a store selling)',
        path=CHANNEL,
        old='return self::isEnabledFor($channel, $storeId) ? null : self::DISABLED_REFUSAL;',
        new='return self::DISABLED_REFUSAL;',
        test_file=TEST,
        filter='test_an_enabled_store_still_takes_a_whatsapp_relay_order_with_the_same_figures',
    ),
    Mutation(
        name='11. the gate reads payment_type from the BODY instead of the handler\'s own state',
        path=RELAY,
        old="RelayChannel::refusalFor($request, $store->id, $requests_data['payment_type'] ?? null)",
        new="RelayChannel::refusalFor($request, $store->id, $request->input('payment_type'))",
        test_file=TEST,
        filter='test_the_shipped_relay_journey_still_completes_with_the_servers_own_state',
    ),
    Mutation(
        name='12. an empty store id is allowed through to the unpredicated settings read',
        path=CHANNEL,
        old="if ($flag === '' || empty($storeId)) {",
        new="if ($flag === '') {",
        test_file=TEST,
        filter='test_an_empty_store_id_is_not_enabled_even_when_another_store_has_the_channel_on',
    ),
    Mutation(
        name='10. the order-save rule is widened to EVERY payment type',
        path=RULE,
        old='            return;\n        }',
        new='            $channel = RelayChannel::WHATSAPP;\n        }',
        test_file=TEST,
        filter='test_order_save_still_takes_an_ordinary_cod_checkout',
    ),

    # ---------------------------------------------------------------------------------------------
    #  DOOR 3 -- the generic storefront gateway return, `store.payment.status`.
    # ---------------------------------------------------------------------------------------------

    Mutation(
        name='13. the whole gate is removed from the generic storefront return',
        path=RELAY,
        old="if ($ssRelayFlagRefusal = \\App\\Support\\Commerce\\RelayChannel::flagRefusalFor($ssRelayStore->id ?? null, $requests_data['payment_type'] ?? null)) {",
        new='if (false) {',
        test_file=TEST,
        filter='test_the_storefront_return_takes_no_relay_order_for_a_channel_the_store_never_enabled',
    ),
    Mutation(
        name="14. the flag limb is dropped, so door 3 refuses nothing",
        path=CHANNEL,
        old='return self::isEnabledFor($channel, $storeId) ? null : self::DISABLED_REFUSAL;',
        new='return null;',
        test_file=TEST,
        filter='test_the_storefront_return_refuses_a_telegram_relay_state_as_well',
    ),
    Mutation(
        name='15. an ENABLED store is refused at the generic return (every gateway stops selling)',
        path=CHANNEL,
        old='return self::isEnabledFor($channel, $storeId) ? null : self::DISABLED_REFUSAL;',
        new='return self::DISABLED_REFUSAL;',
        test_file=TEST,
        filter='test_an_enabled_store_still_completes_the_storefront_return_with_the_same_figures',
    ),
    Mutation(
        name='16. a NON-relay payment type is judged too (cod, stripe and payu all refused)',
        path=CHANNEL,
        old='$channel = self::canonicalise($paymentType);',
        new='$channel = self::canonicalise($paymentType) ?? self::WHATSAPP;',
        test_file=TEST,
        filter='test_the_storefront_return_is_untouched_for_a_non_relay_payment_type',
    ),
    Mutation(
        name="17. the request BODY names the store whose flag is read",
        path=RELAY,
        old="RelayChannel::flagRefusalFor($ssRelayStore->id ?? null, $requests_data['payment_type'] ?? null)",
        new="RelayChannel::flagRefusalFor($request->input('store_id') ?? $ssRelayStore->id ?? null, $requests_data['payment_type'] ?? null)",
        test_file=TEST,
        filter='test_a_store_id_posted_on_the_storefront_return_does_not_choose_the_flag',
    ),
    Mutation(
        name="18. the ROUTE's store is judged instead of the store the order lands on",
        path=RELAY,
        old="RelayChannel::flagRefusalFor($ssRelayStore->id ?? null, $requests_data['payment_type'] ?? null)",
        new="RelayChannel::flagRefusalFor($store->id ?? null, $requests_data['payment_type'] ?? null)",
        test_file=TEST,
        filter='test_the_storefront_return_judges_the_store_the_order_lands_on_not_the_routes',
    ),
    Mutation(
        name="19. door 3's flag check accepts anything non-empty instead of the literal on",
        path=CHANNEL,
        old="return Utility::GetValueByName($flag, $storeId) === 'on';",
        new='return ! empty(Utility::GetValueByName($flag, $storeId));',
        test_file=TEST,
        filter='test_the_storefront_return_is_refused_when_the_flag_is_not_the_literal_on',
    ),
    Mutation(
        name='20. the 48-hour claim and the forget are taken ABOVE the gate, stranding a refused checkout',
        path=RELAY,
        old="        $ssRelaySlug = $requests_data['slug'] ?? null;",
        new="        $this->claimGatewayReturn($request, 'storefront-return', $requests_data);\n        Session::forget('request_data');\n        $ssRelaySlug = $requests_data['slug'] ?? null;",
        test_file=TEST,
        filter='test_a_refused_storefront_return_consumes_neither_the_state_nor_the_claim',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
