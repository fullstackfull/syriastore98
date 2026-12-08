#!/usr/bin/env python3
"""
`P04-COD-01` -- PROVING THE CASH-COLLECTION CARD'S TESTS BITE.

Every case in `CodCollectionCardTest` and `CodCollectionScreenToDoorTest` passed on its FIRST run,
which under this project's stricter TDD rule is a reason for suspicion rather than confidence: the
card and the tests were written in one sitting, so a case could be agreeing with a mistake instead
of catching one. Each mutation below is a change a reasonable author might really make -- not a
syntax break -- and the one it must be caught by is named.

TWO ARE DECLARED `survives`, WITH THEIR REASON, because a harness that reports everything caught is
indistinguishable from one that reports red for any edit.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

CARD = 'resources/views/order/partials/cod-collection.blade.php'
PAGE = 'resources/views/order/view.blade.php'
CONTROLLER = 'app/Http/Controllers/OrderController.php'

UI = 'tests/Unit/Ui/CodCollectionCardTest.php'
E2E = 'tests/Feature/Commerce/CodCollectionScreenToDoorTest.php'

MUTATIONS = [
    # ─────────────────────────────── the card is reachable from the real screen at all
    Mutation(
        name='the card is not included on the order screen',
        path=PAGE,
        old="                    @include('order.partials.cod-collection')",
        new="                    {{-- mutant: the card is not drawn --}}",
        test_file=E2E,
        filter='test_the_order_screen_offers_the_recording_form_on_a_cod_order',
    ),

    # ───────────────────── the five states: each must be distinguishable from the others
    Mutation(
        name='a non-COD order draws the card anyway',
        path=CONTROLLER,
        old="""                $ssCodApplies = $ssOrderModel !== null
                    && app(\\App\\Services\\PaymentVerificationService::class)
                        ->isCashOnDelivery($ssOrderModel->payment_type ?? null);""",
        new="                $ssCodApplies = $ssOrderModel !== null;",
        test_file=E2E,
        filter='test_the_screen_draws_no_card_on_an_order_that_is_not_cash_on_delivery',
    ),
    Mutation(
        name='a reader who may not record is offered the form',
        path=CONTROLLER,
        old="""                    $ssCodMayRecord = \\Illuminate\\Support\\Facades\\Gate::allows(
                        'recordCashCollection',
                        $ssOrderModel
                    );""",
        new="                    $ssCodMayRecord = true;",
        test_file=E2E,
        filter='test_a_merchant_without_manage_order_sees_the_state_and_no_form',
    ),
    Mutation(
        name='an already-recorded collection is not read, so the form is offered again',
        path=CONTROLLER,
        old="""                    $ssCodCollection = app(\\App\\Services\\CodCollectionService::class)
                        ->verifiedCollectionFor($ssOrderModel);""",
        new='                    $ssCodCollection = null;',
        test_file=E2E,
        filter='test_once_recorded_the_screen_shows_the_record_and_withdraws_the_form',
    ),
    Mutation(
        name='the unavailable installation reads as "nothing collected yet"',
        path=CARD,
        old="                    {{ __('Cash collection recording is not available on this installation yet.') }}",
        new="                    {{ __('No cash collection is recorded for this order yet.') }}",
        test_file=UI,
        filter='test_an_installation_without_the_table_says_so_and_offers_no_form',
    ),
    Mutation(
        name='the unauthorised reader gets no reason, only a blank state',
        path=CARD,
        old="                    {{ __('You do not have permission to record a cash collection on this order.') }}",
        new='                    {{-- mutant: the reason is not named --}}',
        test_file=UI,
        filter='test_a_reader_who_may_not_record_sees_the_state_and_no_form',
    ),

    # ───────────────────────────── the refusal the whole slice exists to answer
    Mutation(
        name='the refusal sentence is never asked for, so the screen cannot show it',
        path=CONTROLLER,
        old="""                    $ssCodSettlementRefusal = \\App\\Services\\CodSettlementRule::refusalForAssertedSettlement(
                        $ssOrderModel,
                        \\App\\Services\\PaymentVerificationService::STATUS_PAID
                    );""",
        new='                    $ssCodSettlementRefusal = null;',
        test_file=E2E,
        filter='test_the_order_screen_offers_the_recording_form_on_a_cod_order',
    ),

    # ─────────────── the agreement with the door: a field name the door does not read
    Mutation(
        name='the evidence field is renamed, so the door never receives it',
        path=CARD,
        old='                                      name="evidence" rows="2" maxlength="16000" required></textarea>',
        new='                                      name="evidence_text" rows="2" maxlength="16000" required></textarea>',
        test_file=E2E,
        filter='test_posting_the_fields_the_rendered_form_carries_records_the_collection',
    ),
    Mutation(
        name='the hidden order_id is dropped from the form',
        path=CARD,
        old="""                    <input type="hidden" name="order_id" value="{{ (int) $order['id'] }}">""",
        new='                    {{-- mutant: the order is not carried --}}',
        test_file=E2E,
        filter='test_posting_the_fields_the_rendered_form_carries_records_the_collection',
    ),

    # ─────────────────── the vocabulary comes from the service, not from a copy in Blade
    Mutation(
        name='the collector select is hand-written instead of read from the service',
        path=CARD,
        old="""                                @foreach ($ssCodCollectorTypes as $ssCodType)
                                    <option value="{{ $ssCodType }}">{{ __(ucwords(str_replace('_', ' ', (string) $ssCodType))) }}</option>
                                @endforeach""",
        new="""                                <option value="merchant">{{ __('Merchant') }}</option>
                                <option value="courier">{{ __('Courier') }}</option>""",
        test_file=UI,
        filter='test_the_collector_vocabulary_comes_from_the_service_and_is_not_a_second_copy',
    ),

    # ───────────────────────────────────────────────── bilingual and direction-free
    Mutation(
        name='a label is printed without __()',
        path=CARD,
        old="            <h4 class=\"mb-2\">{{ __('Cash Collection') }}</h4>",
        new="            <h4 class=\"mb-2\">{{ 'Cash Collection' }}</h4>",
        test_file=UI,
        filter='test_the_card_carries_no_bare_literal_and_no_physical_direction',
    ),
    Mutation(
        name='a physical direction is used instead of a logical one',
        path=CARD,
        old='                    <dt class="col-sm-4 ss-dl__term">{{ __(\'Collector\') }}</dt>',
        new='                    <dt class="col-sm-4 ss-dl__term text-left">{{ __(\'Collector\') }}</dt>',
        test_file=UI,
        filter='test_the_card_carries_no_bare_literal_and_no_physical_direction',
    ),

    # ───────────────────────────────── the tenant boundary, which is the door's and not the card's
    Mutation(
        name='the store the collection is read under comes from the caller, not the order',
        path=CONTROLLER,
        old="""                    $ssCodCollection = app(\\App\\Services\\CodCollectionService::class)
                        ->verifiedCollectionFor($ssOrderModel);""",
        new="""                    $ssCodCollection = app(\\App\\Services\\CodCollectionService::class)
                        ->verifiedCollectionForOrder((int) $ssOrderModel->id, getCurrentStore());""",
        test_file=E2E,
        filter='test_another_stores_merchant_is_not_shown_an_existing_collection',
        # DECLARED SURVIVOR, MEASURED AND KEPT. Reading under the CALLER's store makes a stranger
        # see nothing -- which is what that case asserts -- so the case cannot tell this apart from
        # the correct code. It is the OTHER direction that this mutation breaks: the platform
        # operator, who legitimately opens another store's order, would be shown an empty card for
        # an order that has a collection. That is why the controller takes the store from the ORDER
        # and the authorization is asked separately; the honest record is that this test does not
        # cover it, rather than a claim that it does.
        expected='survives',
    ),
    Mutation(
        name='the amount prefill is dropped',
        path=CONTROLLER,
        old="                    $ssCodAmountDue = number_format((float) ($ssOrderModel->final_price ?? 0), 2, '.', '');",
        new="                    $ssCodAmountDue = null;",
        test_file=E2E,
        filter='test_posting_the_fields_the_rendered_form_carries_records_the_collection',
        # DECLARED SURVIVOR. The prefill is a convenience and never the check: the end-to-end case
        # posts its own amount, and `PaymentVerificationService::codMayBeSettled()` compares the
        # recorded amount with `orders.final_price` whatever the field held. A test that went red
        # here would be asserting a default rather than a rule.
        expected='survives',
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
