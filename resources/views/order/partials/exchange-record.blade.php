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
                            {{-- `J332`, 2026-12-03: «Keep these components separate: Original
                                 merchandise credit. Original shipping refund entitlement.
                                 Replacement merchandise price. Replacement shipping charge.» Four
                                 columns, because the ruling forbids merging them and because a
                                 merchant reading one netted figure cannot tell a delivery charge
                                 that was refunded from one that was not. The difference is their
                                 netting and stays beside them rather than replacing them. --}}
                            <th scope="col" class="text-end">{{ __('Credit for the returned item') }}</th>
                            <th scope="col" class="text-end">{{ __('Original delivery charge refunded') }}</th>
                            <th scope="col" class="text-end">{{ __('Quoted replacement price') }}</th>
                            <th scope="col" class="text-end">{{ __('Replacement delivery charge') }}</th>
                            <th scope="col" class="text-end">{{ __('Difference') }}</th>
                            <th scope="col">{{ __('Settlement') }}</th>
                            <th scope="col">{{ __('Collection') }}</th>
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
                                {{-- `J332` COMPONENT 2. The figure is the entitlement engine's own
                                     `shipping` for the whole original order, and AT MOST ONE
                                     exchange on an order carries it -- «do not count the original
                                     delivery charge twice». So a 0.00 here needs its reason beside
                                     it, or a merchant reads "this order refunds no carriage" where
                                     the truth is "another exchange already carries it". --}}
                                <td class="text-sm text-end">
                                    {{ number_format((float) ($ssExchange->original_shipping_refundable ?? 0), 2, '.', '') }}
                                    @if (round((float) ($ssExchange->original_shipping_refundable ?? 0), 2) <= 0)
                                        <span class="d-block">
                                            @switch((string) ($ssExchange->original_shipping_source ?? ''))
                                                @case('original_shipping_already_granted_on_this_order')
                                                    {{ __('Already refunded on another exchange for this order.') }}
                                                    @break
                                                @case('store_does_not_offer_a_shipping_refund')
                                                    {{ __('Your refund settings do not refund the delivery charge.') }}
                                                    @break
                                                @case('partial_return')
                                                    {{ __('Only part of this order came back, so the delivery charge is not refundable.') }}
                                                    @break
                                                @case('order_entitlement_remainder_cannot_carry_it')
                                                    {{ __('This order has no entitlement left to cover the delivery charge.') }}
                                                    @break
                                            @endswitch
                                        </span>
                                    @endif
                                </td>
                                <td class="text-sm text-end">
                                    {{ number_format((float) ($ssExchange->replacement_price ?? 0), 2, '.', '') }}
                                </td>
                                {{-- `J332` COMPONENT 4: the merchant's EXPLICITLY QUOTED carriage
                                     charge for sending the replacement. Never inferred from a
                                     shipping table or from the original order's own delivery
                                     charge -- clause 4's posture, applied to the component beside
                                     the price. --}}
                                <td class="text-sm text-end">
                                    {{ number_format((float) ($ssExchange->replacement_shipping_charge ?? 0), 2, '.', '') }}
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

                                {{--
                                    J330 -- THE COLLECTION, AND THE ONE CONTROL ON THIS CARD.

                                    Owner ruling of 2026-12-05: «Build the actual collection rail
                                    for legitimate exchanges where the customer owes a difference
                                    ... Until the difference is genuinely settled, display an honest
                                    pending-payment state.» Until that ruling this card said "The
                                    customer owes the difference" and "Awaiting collection from the
                                    customer" and offered the merchant nothing to do about it,
                                    because `OrderExchange` recorded the amount as due with the
                                    rail named absent and no code path could ever settle it.

                                    THE NOTE AT THE TOP OF THIS FILE SAID THERE WAS NO FORM AND NO
                                    BUTTON HERE, FOR A REASON THAT STILL HOLDS AND DOES NOT COVER
                                    THIS. It said recording an EXCHANGE belongs on the
                                    refund-details screen, "where the returned line and its
                                    condition are", and that a second entry point for one money
                                    operation is how two surfaces come to hold two ideas of one
                                    rule. Asking for the difference is a different operation on a
                                    row that already exists, it has exactly one entry point -- this
                                    one -- and it has no inputs at all: the amount, the currency,
                                    the customer and the store are read off the exchange row by
                                    `ExchangeDifferenceCollection`, and the form below posts only
                                    an id and an action. A merchant looking at a recorded exchange
                                    is the person who needs it.

                                    EVERY VALUE IS READ FROM THE STORED ROW. The request row comes
                                    from `OrderController::order_view()` keyed by exchange id, and
                                    which request GOVERNS an exchange is the service's answer, not
                                    this file's -- a declined one does not.

                                    NO RAW PHP AND NO DIRECTIVE NAME SPELLED WITH ITS SIGIL IN THIS
                                    COMMENT. Blade's `storeUncompiledBlocks()` runs BEFORE
                                    `compileComments()`, so a raw-PHP directive name inside a
                                    comment opens a real block to the next closing directive; this
                                    feature has already produced three HTTP 500s that way, none of
                                    whose messages named a comment. The row is read inline instead.

                                    NO PHYSICAL DIRECTION: only Bootstrap 5's logical utilities,
                                    which flip with the layout's `dir`.
                                --}}
                                {{-- THE STATE A MERCHANT READS IS A DESIGN-SYSTEM TONE, NOT A HOST
                                     UTILITY, AND THAT IS A CONTRAST FIX RATHER THAN A STYLE
                                     PREFERENCE. The vendored theme REDEFINES the `.bg-*` and
                                     `.text-danger` utilities with both a background and a
                                     foreground, each !important -- style.css's `.bg-warning`
                                     rule paints #f4b41a on a 15% tint of itself, 1.68:1 on a
                                     light card, and its `.text-danger` rule resolves
                                     `--bs-danger-rgb` to #ff3a6e, 3.45:1 light and 4.12:1 dark
                                     (and custom.css then overrides that with plain `red`, which
                                     is no better). `.bg-success` is the worst and looks the
                                     best: white on var(--theme-color), the MERCHANT'S OWN
                                     brand, so its ratio is whatever they picked (1.39:1 for a
                                     light one). No CSS override is open, for the reason the
                                     reasoning block above `.ss-text-danger` in
                                     store-syria-ds.css records in full, so the markup is the fix
                                     -- as it already is in the SIBLING partial on this same
                                     screen, shipments.blade.php, which uses `.ss-text-danger`.
                                     Cited by SELECTOR because the first form of this comment
                                     cited `style.css:3302` for a rule that lives at 9414.

                                     THE LABEL IS A PROP AND NEVER A SLOT:
                                     status-badge.blade.php prints the `label` prop and ignores
                                     the slot, so content passed as a slot compiles and renders
                                     an empty 6px dot. Named rather than quoted on purpose: an
                                     echo inside a Blade comment is stripped correctly, but this
                                     compiler runs storeUncompiledBlocks() BEFORE
                                     compileComments(), so prose about Blade syntax is the one
                                     place in this file where being literal is a hazard.
                                     Measured and pinned by
                                     ExchangeCollectionStateLegibilityTest. --}}
                                <td class="text-sm exchange-collection-cell">
                                    @if ((string) ($ssExchange->direction ?? '') !== 'collect_from_customer')
                                        <span class="text-muted">&mdash;</span>
                                    @elseif (isset($ssExchangeRequests[(int) ($ssExchange->id ?? 0)]))
                                        @switch((string) ($ssExchangeRequests[(int) $ssExchange->id]->state ?? ''))
                                            @case('requested')
                                                <x-ss.status-badge tone="warning" :label="__('Payment requested')" class="exchange-collection-state" />
                                                <span class="d-block mt-1">{{ __('The customer has been asked and has not answered yet.') }}</span>
                                                @break
                                            @case('accepted')
                                                <x-ss.status-badge tone="info" :label="__('Awaiting payment')" class="exchange-collection-state" />
                                                <span class="d-block mt-1">{{ __('The customer agreed to pay. The money has not arrived.') }}</span>
                                                @break
                                            @case('settled')
                                                <x-ss.status-badge tone="success" :label="__('Difference paid')" class="exchange-collection-state" />
                                                <span class="d-block mt-1">
                                                    {{ __('Confirmed by the payment provider.') }}
                                                </span>
                                                @break
                                            @default
                                                <span class="exchange-collection-state">{{ __('Not recorded.') }}</span>
                                        @endswitch

                                        {{-- WITHDRAWN ONLY WHILE UNPAID. A settled request cannot be
                                             withdrawn -- reopening a paid obligation is how one
                                             difference would be collected twice -- and the service
                                             refuses it as well, so this is the screen agreeing with
                                             the door rather than deciding anything. --}}
                                        @if (! empty($ssExchangeMayCollect)
                                            && in_array((string) ($ssExchangeRequests[(int) $ssExchange->id]->state ?? ''), ['requested', 'accepted'], true))
                                            <form method="POST" action="{{ route('order.exchange.collection') }}" class="mt-2 exchange-collection-withdraw">
                                                @csrf
                                                <input type="hidden" name="id" value="{{ $ssExchange->original_order_id ?? '' }}">
                                                <input type="hidden" name="request_id" value="{{ $ssExchangeRequests[(int) $ssExchange->id]->id ?? '' }}">
                                                <input type="hidden" name="action" value="withdraw">
                                                <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">
                                                    {{ __('Withdraw the request') }}
                                                </button>
                                            </form>
                                        @endif
                                    @else
                                        <span class="d-block exchange-collection-state">{{ __('No payment has been requested yet.') }}</span>

                                        {{-- THE STATE IS READ BY ANYONE WHO MAY READ THE ORDER; THE
                                             ASK IS OFFERED ONLY TO A PRINCIPAL THE DOOR ADMITS.
                                             This page is admitted on `Show Order` and the door
                                             authorises `updateStatus` -- `Manage Order` -- so
                                             order-desk staff were being offered a button that could
                                             only answer 403. Hiding it decides nothing: the handler
                                             asks the same gate again. --}}
                                        @if (! empty($ssExchangeMayCollect))
                                            <form method="POST" action="{{ route('order.exchange.collection') }}" class="mt-2 exchange-collection-request">
                                                @csrf
                                                <input type="hidden" name="id" value="{{ $ssExchange->original_order_id ?? '' }}">
                                                <input type="hidden" name="exchange_id" value="{{ $ssExchange->id ?? '' }}">
                                                <input type="hidden" name="action" value="request">
                                                <button type="submit" class="ss-btn ss-btn--primary ss-btn--sm">
                                                    {{ __('Ask the customer to pay the difference') }}
                                                </button>
                                            </form>
                                        @endif
                                    @endif

                                    {{-- J330: «Do not perform irreversible fulfilment or financial
                                         effects that depend on unpaid settlement.» The platform
                                         cannot stop a human handing goods over, so it withholds
                                         permission and says why. The stock for the replacement was
                                         already RESERVED when the exchange was recorded --
                                         `OrderExchange::record()` decrements before it inserts, so
                                         a row can never exist for goods that could not be shipped
                                         -- and a reservation is reversible while a handover is
                                         not. --}}
                                    @if ((string) ($ssExchange->direction ?? '') === 'collect_from_customer'
                                        && (string) ($ssExchange->settlement_state ?? '') !== 'settled')
                                        <span class="d-block mt-2 ss-text-danger exchange-collection-hold">
                                            {{ __('Do not hand over the replacement until the difference is paid.') }}
                                        </span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- `J371`: one of these figures rests on a shipping-refund preference the merchant has
                 never confirmed, and the switch that sets it was labelled backwards in both
                 languages until GAP-1114. Read from the STORED ROW rather than re-asked of the
                 policy, because the question is about the figure as it was recorded -- and because
                 re-asking would put a second opinion about one merchant's disclosed terms on this
                 screen, which is the defect GAP-1102 closed. --}}
            @if (collect($ssExchanges)->contains(fn ($row) => ! (bool) ($row->shipping_policy_confirmed ?? false)))
                <p class="text-sm mt-3 mb-0" role="note">
                    {{ __('Some of these figures were recorded before your shipping-refund policy was confirmed. Confirm it on the Refund tab of your settings. Figures already recorded are not changed.') }}
                </p>
            @endif
        </div>
    </div>
@endif
