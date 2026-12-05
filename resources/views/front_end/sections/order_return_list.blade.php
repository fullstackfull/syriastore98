<table class="order-history-tbl">
    <thead>
        <tr>
            <th scope="col"> {{ __('Order ID') }}</th>
            <th scope="col"> {{ __('Order Date') }}</th>
            <th scope="col"> {{ __('Product') }}</th>
            <th scope="col"> {{ __('Refund Status') }}</th>
            <th scope="col"> {{ __('Refund Reason') }}</th>
            <th scope="col"> {{ __('Exchange') }}</th>
            <th scope="col"> {{ __('Action') }}</th>
        </tr>
    </thead>
    <tbody>
        @if (count($order_refunds))
            @foreach ($order_refunds as $key => $order_refund)
                @php
                    $order_data = \App\Models\Order::find($order_refund->order_id);
                    $product_refund_ids = json_decode($order_refund->product_refund_id, true);
                @endphp
                <tr>
                    <td>{{ $order_data->product_order_id }} </td>
                    <td>{{ $order_data->delivery_date }} </td>
                    <td>
                        @foreach ($product_refund_ids as $product_refund_id)
                            @php
                                $product = json_decode($order_data->product_json, true);
                                $matching_product = null;
                                foreach ($product as $item) {
                                    if ($item['product_id'] == $product_refund_id['product_refund_id']) {
                                        $matching_product = $item;
                                        break;
                                    }
                                }
                            @endphp
                            @if ($matching_product)
                                {{ $matching_product['name'] }}<br>
                            @endif
                        @endforeach
                    </td>
                    <td> {{ $order_refund->refund_status }} </td>
                    @if($order_refund->refund_reason != 'Other')
                        <td> {{ $order_refund->refund_reason }} </td>
                    @else
                        <td>{{ $order_refund->custom_refund_reason }}</td>
                    @endif
                    {{--
                        RET-003 / RET-004 / RET-007 -- WHAT HAPPENED TO THE GOODS, IN THE SHOPPER'S
                        OWN WORDS, AND WHETHER ANY MONEY IS STILL MOVING.

                        Read from `order_exchanges` by `AccountProfileController::order_return_list()`
                        under that handler's existing store and customer predicates; this file
                        decides nothing and offers no control. The original order is untouched by an
                        exchange by design -- owner ruling J41 -- which is exactly why a shopper
                        could not otherwise tell that their returned item had been swapped.

                        NO RAW PHP AND NO UTILITY CLASSES. This file already carries raw-PHP
                        blocks in the PAIRED form, and Blade's `storePhpBlocks()` ignores which form
                        opened a block, so a one-line raw-PHP directive here would pair with the
                        closing directive of a block far above and swallow the markup between --
                        measured twice on the merchant side of this same feature, both times as an
                        HTTP 500 whose message named neither a comment nor a directive. Note that
                        the directive NAMES are deliberately not spelled with their sigil anywhere
                        in this comment: `storeUncompiledBlocks()` runs BEFORE `compileComments()`,
                        so a raw-PHP directive name inside a comment opens a real block. That is the
                        same defect one step removed, and it was measured here too. Everything below
                        is a plain read of a controller-supplied array. Physical-direction utilities
                        are left out as well, because this surface renders under both an LTR and an
                        RTL layout.
                    --}}
                    <td>
                        @forelse ($exchangesByOrder[$order_refund->order_id] ?? [] as $exchange)
                            <div class="shopper-exchange">
                                <div class="shopper-exchange-item">
                                    {{ $exchangeProductNames[(int) ($exchange->replacement_product_id ?? 0)] ?? __('Replacement item') }}
                                </div>
                                <div class="shopper-exchange-units">
                                    {{ __('Units') }}: {{ (int) ($exchange->units ?? 1) }}
                                </div>
                                {{--
                                    number_format with an explicit decimal point and no thousands
                                    separator: the column is `decimal(15,2)`, which MySQL hands back
                                    as the string "70.00" and SQLite's type affinity as the number
                                    70, so a bare echo prints two shapes for one figure depending on
                                    the engine. `OrderController::order_exchange()` records the same
                                    reason for the merchant side.
                                --}}
                                {{--
                                    `J332`, 2026-12-03: «Keep these components separate: Original
                                    merchandise credit. Original shipping refund entitlement.
                                    Replacement merchandise price. Replacement shipping charge.»

                                    The shopper saw only the netted difference, so the one number
                                    they are asked to pay (or are owed) could not be checked against
                                    anything. Each component is now shown beside it. The delivery
                                    lines appear only when they carry a figure: a shopper who was
                                    charged no redelivery fee, and whose order was only partly
                                    returned, should not be shown two zeroes to puzzle over -- and a
                                    0.00 "delivery refunded" on the SECOND exchange of one order
                                    would be read as a refusal when the truth is that the first
                                    exchange already carries the charge, which is what the ruling's
                                    "do not count the original delivery charge twice" produces.
                                --}}
                                <div class="shopper-exchange-credit">
                                    {{ __('Credit for the returned item') }}:
                                    {{ number_format((float) ($exchange->original_refundable ?? 0), 2, '.', '') }}
                                </div>
                                @if (round((float) ($exchange->original_shipping_refundable ?? 0), 2) > 0)
                                    <div class="shopper-exchange-original-shipping">
                                        {{ __('Original delivery charge refunded') }}:
                                        {{ number_format((float) ($exchange->original_shipping_refundable ?? 0), 2, '.', '') }}
                                    </div>
                                @endif
                                <div class="shopper-exchange-replacement-price">
                                    {{ __('Replacement price') }}:
                                    {{ number_format((float) ($exchange->replacement_price ?? 0), 2, '.', '') }}
                                </div>
                                @if (round((float) ($exchange->replacement_shipping_charge ?? 0), 2) > 0)
                                    <div class="shopper-exchange-replacement-shipping">
                                        {{ __('Replacement delivery charge') }}:
                                        {{ number_format((float) ($exchange->replacement_shipping_charge ?? 0), 2, '.', '') }}
                                    </div>
                                @endif
                                <div class="shopper-exchange-difference">
                                    {{ __('Difference') }}:
                                    {{ number_format((float) ($exchange->difference ?? 0), 2, '.', '') }}
                                </div>
                                <div class="shopper-exchange-direction">
                                    @switch((string) ($exchange->direction ?? ''))
                                        @case('even')
                                            {{ __('An even swap: nothing to pay or receive.') }}
                                            @break
                                        @case('collect_from_customer')
                                            {{ __('You owe the difference.') }}
                                            @break
                                        @case('refund_to_customer')
                                            {{ __('The difference is owed back to you.') }}
                                            @break
                                    @endswitch
                                </div>
                                {{--
                                    AN UNCONFIRMED MOVEMENT IS NEVER SHOWN AS SETTLED. Only the
                                    stored state `settled` prints "Settled."; every other state,
                                    including one this view does not know, prints that it is not
                                    settled yet. The project's standing rule is that an unconfirmed
                                    collection may remain pending but must never be represented as
                                    settled, and a shopper is the reader for whom that matters most.
                                --}}
                                <div class="shopper-exchange-settlement">
                                    @switch((string) ($exchange->settlement_state ?? ''))
                                        @case('not_required')
                                            {{ __('Nothing to settle.') }}
                                            @break
                                        @case('settled')
                                            {{ __('Settled.') }}
                                            @break
                                        @default
                                            {{ __('Not settled yet.') }}
                                    @endswitch
                                </div>

                                {{--
                                    J330 -- THE NEXT STEP, WHICH THIS SCREEN DID NOT HAVE.

                                    Owner ruling of 2026-12-05: «Build the actual collection rail
                                    for legitimate exchanges where the customer owes a difference
                                    ... Provide an explicit payment request and customer acceptance
                                    flow ... Until the difference is genuinely settled, display an
                                    honest pending-payment state.»

                                    The direction sentence above -- "You owe the difference." -- is
                                    TRUE and is kept. What was missing was anything the shopper
                                    could do about it: the obligation was displayed with a figure
                                    and no payment request, no acceptance step and nothing that
                                    could mark it settled, which is the finding the ruling answers.
                                    So the figure now sits beside the state of a real request.

                                    EVERY VALUE IS READ FROM THE STORED ROW, supplied by
                                    `AccountProfileController::order_return_list()` under that
                                    handler's existing store AND customer predicates -- the
                                    customer one being the fix `P1-ORD-07` made to this very
                                    handler. This file decides nothing.

                                    NO RAW PHP AND NO DIRECTIVE NAME SPELLED WITH ITS SIGIL IN THIS
                                    COMMENT, for the two measured reasons the comment above gives:
                                    `storeUncompiledBlocks()` runs before `compileComments()`, and
                                    `storePhpBlocks()` ignores which form opened a block. Both
                                    traps were met on this feature, both as HTTP 500s naming
                                    neither a comment nor a directive.

                                    NO PHYSICAL-DIRECTION UTILITIES: this renders under an LTR and
                                    an RTL layout.
                                --}}
                                @if ((string) ($exchange->direction ?? '') === 'collect_from_customer'
                                    && isset($exchangeRequests[(int) ($exchange->id ?? 0)]))
                                    <div class="shopper-exchange-payment">
                                        @switch((string) ($exchangeRequests[(int) $exchange->id]->state ?? ''))
                                            @case('requested')
                                                <div class="shopper-exchange-payment-state">
                                                    {{ __('The store has asked you to pay this difference.') }}
                                                </div>
                                                <form method="POST"
                                                      action="{{ route('exchange.payment.response', [$store->slug]) }}"
                                                      class="shopper-exchange-accept">
                                                    @csrf
                                                    <input type="hidden" name="request_id"
                                                           value="{{ $exchangeRequests[(int) $exchange->id]->id ?? '' }}">
                                                    <input type="hidden" name="action" value="accept">
                                                    <button type="submit" class="btn btn-sm btn-primary">
                                                        {{ __('I will pay the difference') }}
                                                    </button>
                                                </form>
                                                <form method="POST"
                                                      action="{{ route('exchange.payment.response', [$store->slug]) }}"
                                                      class="shopper-exchange-decline">
                                                    @csrf
                                                    <input type="hidden" name="request_id"
                                                           value="{{ $exchangeRequests[(int) $exchange->id]->id ?? '' }}">
                                                    <input type="hidden" name="action" value="decline">
                                                    <button type="submit" class="btn btn-sm btn-secondary">
                                                        {{ __('I do not want to pay it') }}
                                                    </button>
                                                </form>
                                                @break
                                            @case('accepted')
                                                {{-- AGREED TO PAY IS NOT PAID, AND THIS SENTENCE IS
                                                     THE RULING'S "honest pending-payment state".
                                                     It deliberately does not contain the word the
                                                     settled arm above prints. --}}
                                                <div class="shopper-exchange-payment-state">
                                                    {{ __('Awaiting your payment. The store will send you payment instructions.') }}
                                                </div>
                                                <form method="POST"
                                                      action="{{ route('exchange.payment.response', [$store->slug]) }}"
                                                      class="shopper-exchange-decline">
                                                    @csrf
                                                    <input type="hidden" name="request_id"
                                                           value="{{ $exchangeRequests[(int) $exchange->id]->id ?? '' }}">
                                                    <input type="hidden" name="action" value="decline">
                                                    <button type="submit" class="btn btn-sm btn-secondary">
                                                        {{ __('I do not want to pay it') }}
                                                    </button>
                                                </form>
                                                @break
                                            @case('settled')
                                                <div class="shopper-exchange-payment-state">
                                                    {{ __('You have paid the difference. Thank you.') }}
                                                </div>
                                                @break
                                            @default
                                                <div class="shopper-exchange-payment-state">
                                                    {{ __('Nothing is outstanding on this exchange.') }}
                                                </div>
                                        @endswitch
                                    </div>
                                @elseif ((string) ($exchange->direction ?? '') === 'collect_from_customer')
                                    {{-- THE DIFFERENCE IS OWED AND THE STORE HAS NOT ASKED FOR IT.
                                         Said plainly rather than left blank, because "You owe the
                                         difference." with nothing after it is the sentence the
                                         ruling was about. --}}
                                    <div class="shopper-exchange-payment">
                                        <div class="shopper-exchange-payment-state">
                                            {{ __('The store has not asked you to pay it yet.') }}
                                        </div>
                                    </div>
                                @endif
                            </div>
                        @empty
                            <span class="shopper-exchange-none">&mdash;</span>
                        @endforelse
                    </td>
                    <td>
                        <button class="btn btn-sm btn-primary me-2"
                                data-url="{{ route('order.refund', [$store->slug, $order_refund->id]) }}"
                                data-size="lg"
                                data-ajax-popup="true"
                                data-title="{{ __('Order Refund') }}">
                            <i class="ti ti-eye text-white py-1"></i>
                        </button>
                    </td>
                </tr>
            @endforeach
        @else
            <tr>
                <td colspan="7"><h2>{{ __('No records found') }}</h2></td>
            </tr>
        @endif

    </tbody>
</table>
@if(isset($order_refunds) && $order_refunds->total() > 10)
<div class="right-result-tbl text-right">
    <b>Showing {{ $order_refunds->firstItem() }}</b> to {{ $order_refunds->lastItem() }} of {{ $order_refunds->currentPage() }} ({{ $order_refunds->lastPage() }} Pages)
</div>

<div class="form-container">
    <div class="d-flex acc-back-btn-wrp align-items-center justify-content-end">
        @php
            $previousPageUrl = '';
            $nextPageUrl = '';
            if ($order_refunds->currentPage() < 1) {
                $previousPageUrl = $order_refunds->previousPageUrl();
            }
            if ($order_refunds->lastPage() > 1 && $order_refunds->currentPage() != $order_refunds->lastPage()) {
                $nextPageUrl = $order_refunds->nextPageUrl();
            }
        @endphp
        <button class="btn-secondary back-btn-acc" onclick="get_order('{{ $previousPageUrl }}')">
            <svg xmlns="http://www.w3.org/2000/svg" width="35" height="14" viewBox="0 0 35 14" fill="none">
                <path d="M25.0749 14L35 7L25.0805 0L29.12 6.06667H0V7.93333H29.12L25.0749 14Z"></path>
            </svg>
            {{ __('Back') }}
        </button>
        <button class="btn continue-btn" onclick="get_order('{{ $nextPageUrl }}')">
            {{ __('Next') }}
            <svg xmlns="http://www.w3.org/2000/svg" width="35" height="14" viewBox="0 0 35 14" fill="none">
                <path d="M25.0749 14L35 7L25.0805 0L29.12 6.06667H0V7.93333H29.12L25.0749 14Z"></path>
            </svg>
        </button>
    </div>
</div>
@endif