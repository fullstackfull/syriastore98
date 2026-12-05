{{--
    RET-003 / RET-004 / RET-007 — THE EXCHANGES RECORDED AGAINST THIS ORDER.

    Owner ruling J41 (2026-12-02): «Implement exchanges as auditable operations linked to the
    original delivered order. Do not reopen the delivered order.» `App\Services\OrderExchange`
    honours the second clause in the strongest available way: no statement in it writes `orders`,
    not even `updated_at`, and no second order row is created — one would be a second sale in
    `GrossMerchandiseValue`, `Customer::total_spend()`, `OrderExport`, `ReportController` and six
    more revenue readers.

    WHICH IS PRECISELY WHY THIS CARD HAS TO EXIST. Because nothing on the order moves, a merchant
    looking at this screen saw NO SIGN that goods had been swapped: same status, same total, same
    lines. The record sat in `order_exchanges` and the only surface reading it was the
    refund-details screen of that one order. RET-007 is «keep the original order and sales record
    without erasing it» — met for the columns, and not for the person who has to read them. The
    card says both things at once: what was exchanged, and that the order itself is untouched.

    NOTHING HERE DECIDES ANYTHING AND NOTHING HERE IS A CONTROL. Every value is read from the
    stored row by `OrderController::order_view()`, so this screen cannot disagree with the record.
    There is no form, no button and no link: recording an exchange is done on the refund-details
    screen, where the returned line and its condition are, and a second entry point for one money
    operation is how two surfaces come to hold two ideas of the same rule.

    READABLE BY ANYONE WHO MAY OPEN THIS SCREEN, like the fulfilment card above it and unlike the
    Order Notes card below. A packer holding `Show Order` should be able to see that these goods
    were swapped; a Laratrust `@permission` here would also be the wrong gate, because it answers
    nothing about WHICH store's order this is and `Order` is not in `config/tenancy.php`'s
    `scoped_models`. The tenancy answer is the store predicate in the controller's read.

    NO PHYSICAL DIRECTION IN THIS FILE. Only Bootstrap 5's logical utilities — `ms-*`, `me-*`,
    `text-start`, `text-end` — which flip with the layout's `dir`. Their physical predecessors are
    correct in English and wrong in Arabic, which is half of what every UI change here is checked
    for. The card introduces no colour of its own: it reuses `ss-card`, `text-sm` and the `badge`
    tones already on this screen.
--}}
@if (! empty($ssExchanges))
    <div class="ss-card p-0 order-exchange-record">
        <div class="ss-card__header d-flex justify-content-between pb-0">
            <h4 class="mb-4">{{ __('Exchanges') }}</h4>
        </div>
        <div class="card-body ss-card__body">

            {{-- Said plainly and first, because it is the ruling and because a merchant reading a
                 money figure on an order screen will reasonably assume the order moved. --}}
            <p class="text-sm mb-3">
                {{ __('The original order and its sales record are unchanged. Each exchange below is recorded against it.') }}
            </p>

            <div class="table-responsive">
                <table class="table ss-table mb-0">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Returned item') }}</th>
                            <th scope="col">{{ __('Replacement item') }}</th>
                            <th scope="col">{{ __('Units') }}</th>
                            <th scope="col" class="text-end">{{ __('Credit for the returned item') }}</th>
                            <th scope="col" class="text-end">{{ __('Quoted replacement price') }}</th>
                            <th scope="col" class="text-end">{{ __('Difference') }}</th>
                            <th scope="col">{{ __('Settlement') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($ssExchanges as $ssExchange)
                            <tr class="order-exchange-row">
                                <td class="text-sm">
                                    {{ $ssExchangeProductNames[(int) ($ssExchange->product_id ?? 0)] ?? '-' }}
                                </td>
                                <td class="text-sm">
                                    {{ $ssExchangeProductNames[(int) ($ssExchange->replacement_product_id ?? 0)] ?? '-' }}
                                </td>
                                <td class="text-sm">{{ (int) ($ssExchange->units ?? 1) }}</td>

                                {{-- number_format with an explicit decimal point and no thousands
                                     separator, for the reason `OrderController::order_exchange()`
                                     records: the columns are `decimal(15,2)` and the two engines
                                     hand them back differently -- MySQL the string "200.00",
                                     SQLite's type affinity the number 200 -- so a bare cast would
                                     print two different shapes for one figure depending on the
                                     engine, and the answer must not move with the locale either. --}}
                                <td class="text-sm text-end">
                                    {{ number_format((float) ($ssExchange->original_refundable ?? 0), 2, '.', '') }}
                                </td>
                                <td class="text-sm text-end">
                                    {{ number_format((float) ($ssExchange->replacement_price ?? 0), 2, '.', '') }}
                                </td>
                                <td class="text-sm text-end">
                                    {{ number_format((float) ($ssExchange->difference ?? 0), 2, '.', '') }}
                                    <span class="d-block">
                                        @switch((string) ($ssExchange->direction ?? ''))
                                            @case('even')
                                                {{ __('An even swap: nothing to collect or refund.') }}
                                                @break
                                            @case('collect_from_customer')
                                                {{ __('The customer owes the difference.') }}
                                                @break
                                            @case('refund_to_customer')
                                                {{ __('The difference is owed back to the customer.') }}
                                                @break
                                        @endswitch
                                    </span>
                                </td>

                                {{-- THE SETTLEMENT STATE IS SHOWN AS WHAT IT IS, INCLUDING WHEN IT
                                     IS NOT SETTLED. The project's standing rule is that an
                                     unconfirmed collection may remain pending but must never be
                                     represented as settled, so each state gets its own sentence
                                     and `@default` prints nothing rather than a storage key. --}}
                                <td class="text-sm">
                                    @switch((string) ($ssExchange->settlement_state ?? ''))
                                        @case('not_required')
                                            {{ __('Nothing to settle.') }}
                                            @break
                                        @case('settled')
                                            {{ __('Settled.') }}
                                            @break
                                        @case('collection_due')
                                            {{ __('Awaiting collection from the customer.') }}
                                            @break
                                        @case('awaiting_provider_confirmation')
                                            {{ __('Awaiting the payment provider.') }}
                                            @break
                                        @case('refund_rail_not_yet_asked')
                                            {{ __('The refund has not been requested yet.') }}
                                            @break
                                        @case('refund_rail_unavailable')
                                            {{ __('No refund rail is available for this payment.') }}
                                            @break
                                        @case('refund_rejected_by_provider')
                                            {{ __('The payment provider rejected the refund.') }}
                                            @break
                                        @default
                                            {{ __('Not recorded.') }}
                                    @endswitch
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endif
