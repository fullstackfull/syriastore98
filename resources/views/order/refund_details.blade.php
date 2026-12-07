@extends('layouts.app')

@section('page-title', __('Order Refund Request'))

@section('action-button')
@endsection

@section('breadcrumb')
<li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('refund-request.index') }}">{{ __('Order Refund Request') }}</a></li>
<li aria-current="page" class="ss-breadcrumb__item">{{ $order['order_id'] }}</li>
@endsection

@section('content')
<div class="row">
    <div class="col-sm-12">
        <div class="row" id="printableArea">
            <div class="col-xxl-7">
                <div class="card">
                    <div class="row">
                        <div class="col-md-6 col-sm-12 col-lg-6 ">
                            <div class="">
                                <div class="p-4 d-flex gap-3">
                                    <div class="ss-iconbadge ss-iconbadge--info" aria-hidden="true">
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 36 36" fill="none">
                                        <path d="M16.98 28.055C17.0959 28.2289 17.291 28.3333 17.5 28.3333C17.709 28.3333 17.9041 28.2289 18.02 28.055C19.4992 25.8364 21.6778 23.0963 23.196 20.3096C24.4099 18.0815 25 16.1811 25 14.5C25 10.3645 21.6355 7 17.5 7C13.3645 7 10 10.3645 10 14.5C10 16.1811 10.5901 18.0815 11.804 20.3096C13.3211 23.0942 15.5039 25.841 16.98 28.055ZM17.5 8.25C20.9462 8.25 23.75 11.0538 23.75 14.5C23.75 15.9668 23.2097 17.6716 22.0983 19.7116C20.7897 22.1137 18.9222 24.5503 17.5 26.5987C16.078 24.5506 14.2104 22.1138 12.9017 19.7116C11.7903 17.6716 11.25 15.9668 11.25 14.5C11.25 11.0538 14.0538 8.25 17.5 8.25Z" fill="currentColor"/>
                                        <path d="M17.5 18.25C19.5677 18.25 21.25 16.5677 21.25 14.5C21.25 12.4323 19.5677 10.75 17.5 10.75C15.4323 10.75 13.75 12.4323 13.75 14.5C13.75 16.5677 15.4323 18.25 17.5 18.25ZM17.5 12C18.8785 12 20 13.1215 20 14.5C20 15.8785 18.8785 17 17.5 17C16.1215 17 15 15.8785 15 14.5C15 13.1215 16.1215 12 17.5 12Z" fill="currentColor"/>
                                      </svg>
                                    </div>
                                    <h5 class="d-flex align-items-center mb-0">{{ __('Shipping Information') }}</h5>
                                </div>
                                <div class="card-body pt-0">
                                    <address class="mb-0 text-sm">
                                        <dl class="row mt-4 align-items-center">
                                            <dt class="col-sm-3 h6 text-sm">{{ __('Name') }}</dt>
                                            <dd class="col-sm-9 text-sm"> {{ !empty($order['delivery_informations']['name']) ? $order['delivery_informations']['name'] : '' }}</dd>
                                            <dt class="col-sm-3 h6 text-sm">{{ __('Email') }}</dt>
                                            <dd class="col-sm-9 text-sm"> {{ !empty($order['delivery_informations']['email']) ? $order['delivery_informations']['email'] : '' }}</dd>
                                            <dt class="col-sm-3 h6 text-sm">{{ __('City') }}</dt>
                                            <dd class="col-sm-9 text-sm">{{ !empty($order['delivery_informations']['city']) ? $order['delivery_informations']['city'] : '' }}</dd>
                                            <dt class="col-sm-3 h6 text-sm">{{ __('State') }}</dt>
                                            <dd class="col-sm-9 text-sm">{{ !empty($order['delivery_informations']['state']) ? $order['delivery_informations']['state'] : '' }}</dd>
                                            <dt class="col-sm-3 h6 text-sm">{{ __('Country') }}</dt>
                                            <dd class="col-sm-9 text-sm">{{ !empty($order['delivery_informations']['country']) ? $order['delivery_informations']['country'] : '' }}</dd>
                                            <dt class="col-sm-3 h6 text-sm">{{ __('Postal Code') }}</dt>
                                            <dd class="col-sm-9 text-sm">{{ !empty($order['delivery_informations']['post_code']) ? $order['delivery_informations']['post_code'] : '' }}</dd>
                                            <dt class="col-sm-3 h6 text-sm">{{ __('Phone') }}</dt>
                                            <dd class="col-sm-9 text-sm">
                                                <a href="https://api.whatsapp.com/send?phone={{ !empty($order['delivery_informations']['phone']) ? $order['delivery_informations']['phone'] : '' }}&amp;text=Hi"
                                                    target="_blank">
                                                    {{ !empty($order['delivery_informations']['phone']) ? $order['delivery_informations']['phone'] : '' }}
                                                </a>
                                            </dd>
                                        </dl>
                                    </address>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6 col-sm-12 col-lg-6 ">
                            <div class="">
                                <div class="p-4 d-flex gap-3">
                                    <div class="ss-iconbadge ss-iconbadge--danger" aria-hidden="true">
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 36 36" fill="none">
                                        <path d="M27.1475 22.2505V22.2605C27.1421 22.9341 26.5923 23.4806 25.9175 23.4806H10.0834C9.40525 23.4806 8.85336 22.9287 8.85336 22.2505V13.0835C8.85336 12.4053 9.40525 11.8534 10.0834 11.8534H25.9175C26.5956 11.8534 27.1475 12.4053 27.1475 13.0835V22.2505ZM25.9175 10.98H10.0834C8.924 10.98 7.98 11.924 7.98 13.0835V22.2506C7.98 23.41 8.924 24.354 10.0834 24.354H25.9175C27.0769 24.354 28.0209 23.41 28.0209 22.2506V13.0835C28.0209 11.924 27.0769 10.98 25.9175 10.98Z" fill="currentColor" stroke="currentColor" stroke-width="0.04"/>
                                        <path d="M27.1475 15.9801H8.85336V14.3534H27.1475V15.9801ZM27.5842 13.48H8.4167C8.17564 13.48 7.98 13.6756 7.98 13.9167V16.4168C7.98 16.6579 8.17564 16.8535 8.4167 16.8535H27.5843C27.8253 16.8535 28.021 16.6579 28.021 16.4168V13.9167C28.0209 13.6756 27.8253 13.48 27.5842 13.48Z" fill="currentColor" stroke="currentColor" stroke-width="0.04"/>
                                        <path d="M14.2503 19.314H10.9168C10.6757 19.314 10.4801 19.5096 10.4801 19.7507C10.4801 19.9917 10.6757 20.1873 10.9168 20.1873H14.2503C14.4913 20.1873 14.687 19.9917 14.687 19.7506C14.687 19.5096 14.4913 19.314 14.2503 19.314Z" fill="currentColor" stroke="currentColor" stroke-width="0.04"/>
                                        <path d="M16.7504 20.98H10.9168C10.6757 20.98 10.4801 21.1756 10.4801 21.4167C10.4801 21.6578 10.6757 21.8534 10.9168 21.8534H16.7504C16.9914 21.8534 17.1871 21.6578 17.1871 21.4167C17.1871 21.1756 16.9914 20.98 16.7504 20.98Z" fill="currentColor" stroke="currentColor" stroke-width="0.04"/>
                                      </svg>
                                    </div>
                                    <h5 class="d-flex align-items-center mb-0">{{ __('Billing Information') }}</h5>
                                </div>
                                <div class="card-body pt-0">
                                    <dl class="row mt-4 align-items-center">
                                        <dt class="col-sm-3 h6 text-sm">{{ __('Name') }}</dt>
                                        <dd class="col-sm-9 text-sm"> {{ !empty($order['billing_informations']['name']) ? $order['billing_informations']['name'] : '' }}</dd>
                                        <dt class="col-sm-3 h6 text-sm">{{ __('Email') }}</dt>
                                        <dd class="col-sm-9 text-sm"> {{ !empty($order['billing_informations']['email']) ? $order['billing_informations']['email'] : '' }}</dd>
                                        <dt class="col-sm-3 h6 text-sm">{{ __('City') }}</dt>
                                        <dd class="col-sm-9 text-sm">{{ !empty($order['billing_informations']['city']) ? $order['billing_informations']['city'] : '' }}</dd>
                                        <dt class="col-sm-3 h6 text-sm">{{ __('State') }}</dt>
                                        <dd class="col-sm-9 text-sm">{{ !empty($order['billing_informations']['state']) ? $order['billing_informations']['state'] : '' }}</dd>
                                        <dt class="col-sm-3 h6 text-sm">{{ __('Country') }}</dt>
                                        <dd class="col-sm-9 text-sm">{{ !empty($order['billing_informations']['country']) ? $order['billing_informations']['country'] : '' }}</dd>
                                        <dt class="col-sm-3 h6 text-sm">{{ __('Postal Code') }}</dt>
                                        <dd class="col-sm-9 text-sm">{{ !empty($order['billing_informations']['post_code']) ? $order['billing_informations']['post_code'] : '' }}</dd>
                                        <dt class="col-sm-3 h6 text-sm">{{ __('Phone') }}</dt>
                                        <dd class="col-sm-9 text-sm">
                                            <a href="https://api.whatsapp.com/send?phone={{ !empty($order['billing_informations']['phone']) ? $order['billing_informations']['phone'] : '' }}&amp;text=Hi"
                                                target="_blank">
                                                {{ !empty($order['billing_informations']['phone']) ? $order['billing_informations']['phone'] : '' }}
                                            </a>
                                        </dd>
                                    </dl>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="card">
                    <div class="card-header d-flex justify-content-between">
                        <h5 class="mb-0">{{ __('Items from Order') }} {{ $order['order_id'] }} </h5>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table ss-table">
                                <thead>
                                    <tr>
                                        <th>{{ __('Item') }}</th>
                                        <th>{{ __('Quantity') }}</th>
                                        <th>{{ __('Total') }}</th>
                                        <th>{{ __('Condition') }}</th>
                                        <th>{{ __('Exchange') }}</th>
                                    </tr>
                                </thead>

                                <tbody>
                                    @foreach($productRefundData as $productRefundId => $data)
                                    <tr>
                                        <td class="total">
                                            <span class="h6 text-sm"> <a href="#">{{ $data['product_name'] }}</a> </span> <br>
                                        </td>
                                        <td>
                                            <input type="hidden" value="{{ $data["quantity"] }}" class="product_refund_qty">
                                            @if ($order['paymnet_type'] == 'POS')
                                                {{ $data["quantity"] }}
                                            @else
                                                {{ $data["quantity"] }}
                                            @endif
                                        </td>
                                        <td>
                                            <input type="hidden" value="{{ $data['return_price'] }}" class="product_refund_price">
                                            @if ($order['paymnet_type'] == 'POS')
                                                {{ $data["return_price"] }}
                                            @else
                                                {{ $data["return_price"] }}
                                            @endif
                                        </td>
                                        <td class="return-condition-cell">
                                            <label class="form-label mb-1" for="return_condition_{{ $productRefundId }}">
                                                {{ __('Condition of the returned item') }}
                                            </label>
                                            <select class="form-select form-select-sm return-condition-select"
                                                    id="return_condition_{{ $productRefundId }}"
                                                    data-product-id="{{ $productRefundId }}"
                                                    data-variant-id="{{ $data['variant_id'] ?? 0 }}"
                                                    aria-describedby="return_condition_{{ $productRefundId }}-help">
                                                <option value="">{{ __('Not inspected yet') }}</option>
                                                @foreach (($returnVerdicts ?? []) as $verdict => $isResellable)
                                                    <option value="{{ $verdict }}"
                                                            @if (($data['inspection']['verdict'] ?? null) === $verdict) selected @endif>
                                                        @switch($verdict)
                                                            @case('resellable')
                                                                {{ __('Inspected - can go back on sale') }}
                                                                @break
                                                            @case('damaged')
                                                                {{ __('Inspected - damaged, not for sale') }}
                                                                @break
                                                            @case('quarantined')
                                                                {{ __('Held for inspection - not for sale') }}
                                                                @break
                                                            @case('not_received')
                                                                {{ __('Never arrived - nothing to put back') }}
                                                                @break
                                                            @default
                                                                {{ $verdict }}
                                                        @endswitch
                                                    </option>
                                                @endforeach
                                            </select>
                                            <x-ss.field-help for="return_condition_{{ $productRefundId }}">{{ __('Only an item inspected and marked as able to go back on sale is returned to stock. Choose a condition, then save it.') }}</x-ss.field-help>
                                            <button type="button"
                                                    class="ss-btn ss-btn--secondary ss-btn--sm mt-2 save-return-condition"
                                                    data-product-id="{{ $productRefundId }}">{{ __('Save Condition') }}</button>
                                        </td>

                                        {{-- RET-003 / RET-004, owner ruling J41. The exchange a
                                             merchant could not reach until GAP-1003: the service
                                             and the route shipped and no view referenced them.

                                             THREE STATES, NEVER A BARE CELL. The panel when the
                                             engine says this line can be exchanged; the recorded
                                             figures once one has been; otherwise the reason, in a
                                             sentence, so a merchant is told why instead of
                                             guessing. Eligibility is the engine's own answer
                                             (OrderExchange::eligibilityFor), asked with the
                                             principal, so the control appears exactly where the
                                             door would accept it. --}}
                                        <td class="exchange-cell">
                                            @if (($data['exchange']['offered'] ?? false) === true)
                                                <div class="exchange-panel" id="exchange_panel_{{ $productRefundId }}"
                                                     data-product-id="{{ $productRefundId }}"
                                                     data-variant-id="{{ $data['variant_id'] ?? 0 }}">

                                                    <label class="form-label mb-1" for="replacement_product_{{ $productRefundId }}">
                                                        {{ __('Replacement item') }}
                                                    </label>
                                                    <select class="form-select form-select-sm exchange-replacement"
                                                            id="replacement_product_{{ $productRefundId }}"
                                                            aria-describedby="replacement_product_{{ $productRefundId }}-help">
                                                        <option value="">{{ __('Choose a replacement item') }}</option>
                                                        @foreach (($exchangeReplacements ?? []) as $candidate)
                                                            <option value="{{ $candidate->id }}">{{ $candidate->name }}</option>
                                                        @endforeach
                                                    </select>
                                                    <x-ss.field-help for="replacement_product_{{ $productRefundId }}">{{ __('Only items from this store can be sent as a replacement.') }}</x-ss.field-help>

                                                    <label class="form-label mb-1 mt-2" for="replacement_price_{{ $productRefundId }}">
                                                        {{ __('Quoted price of the replacement') }}
                                                    </label>
                                                    <input type="number" step="0.01" min="0"
                                                           class="form-control form-control-sm exchange-price"
                                                           id="replacement_price_{{ $productRefundId }}"
                                                           aria-describedby="replacement_price_{{ $productRefundId }}-help">
                                                    <x-ss.field-help for="replacement_price_{{ $productRefundId }}">{{ __('The total for all units being sent, not a per-unit price. It is never taken from the catalogue.') }}</x-ss.field-help>

                                                    <label class="form-label mb-1 mt-2" for="exchange_units_{{ $productRefundId }}">
                                                        {{ __('Units being replaced') }}
                                                    </label>
                                                    <input type="number" step="1" min="1"
                                                           @if (($data['exchange']['returned_units'] ?? null) !== null) max="{{ $data['exchange']['returned_units'] }}" @endif
                                                           value="1"
                                                           class="form-control form-control-sm exchange-units"
                                                           id="exchange_units_{{ $productRefundId }}"
                                                           aria-describedby="exchange_units_{{ $productRefundId }}-help">
                                                    <x-ss.field-help for="exchange_units_{{ $productRefundId }}">
                                                        @if (($data['exchange']['returned_units'] ?? null) !== null)
                                                            {{ __('This line records :units unit(s) as returned.', ['units' => $data['exchange']['returned_units']]) }}
                                                        @else
                                                            {{ __('Cannot be more than this line records as returned.') }}
                                                        @endif
                                                    </x-ss.field-help>

                                                    <label class="form-label mb-1 mt-2" for="exchange_notes_{{ $productRefundId }}">
                                                        {{ __('Note (optional)') }}
                                                    </label>
                                                    <input type="text" maxlength="255"
                                                           class="form-control form-control-sm exchange-notes"
                                                           id="exchange_notes_{{ $productRefundId }}">

                                                    <button type="button"
                                                            class="ss-btn ss-btn--secondary ss-btn--sm mt-2 record-exchange"
                                                            data-product-id="{{ $productRefundId }}">{{ __('Record Exchange') }}</button>

                                                    {{-- The server's own figures land here. Nothing
                                                         is computed in this page: the credit, the
                                                         difference and its direction are the
                                                         entitlement engine's answer, returned by
                                                         the door at the moment it commits. --}}
                                                    <div class="exchange-outcome mt-2" id="exchange_outcome_{{ $productRefundId }}" role="status" aria-live="polite"></div>
                                                </div>
                                            @elseif (isset($recordedExchanges[(int) $productRefundId]))
                                                {{-- NO ONE-LINE RAW-PHP DIRECTIVE HERE, AND THAT IS
                                                     NOT A STYLE CHOICE. This file carries a PAIRED
                                                     raw-PHP block further down, and Blade's
                                                     storePhpBlocks() ignores which form opened a
                                                     block -- so the one-line form above it opens a
                                                     raw block running to that closing directive,
                                                     swallowing this branch's own else and endif.
                                                     Measured: HTTP 500, "unexpected end of file,
                                                     expecting elseif or else or endif", naming
                                                     neither a comment nor a directive.

                                                     AND NO DIRECTIVE NAME IS SPELLED WITH ITS
                                                     SIGIL IN THIS COMMENT, for a second measured
                                                     reason: a first draft of these very lines
                                                     wrote the two directive names out, Blade
                                                     COMPILED them out of the comment, and the file
                                                     gained one unmatched closing directive -- a
                                                     500 whose message named no comment either.
                                                     CLAUDE.md records both traps; the row is read
                                                     inline instead. --}}
                                                <div class="exchange-recorded">
                                                    <span class="h6 text-sm d-block">{{ __('Exchange recorded') }}</span>
                                                    <dl class="row mb-0 text-sm">
                                                        <dt class="col-7">{{ __('Credit for the returned item') }}</dt>
                                                        <dd class="col-5 text-end">{{ number_format((float) ($recordedExchanges[(int) $productRefundId]->original_refundable ?? 0), 2, '.', '') }}</dd>
                                                        <dt class="col-7">{{ __('Quoted replacement price') }}</dt>
                                                        <dd class="col-5 text-end">{{ number_format((float) ($recordedExchanges[(int) $productRefundId]->replacement_price ?? 0), 2, '.', '') }}</dd>
                                                        <dt class="col-7">{{ __('Difference') }}</dt>
                                                        <dd class="col-5 text-end">{{ number_format((float) ($recordedExchanges[(int) $productRefundId]->difference ?? 0), 2, '.', '') }}</dd>
                                                    </dl>
                                                    <span class="d-block text-sm mt-1">
                                                        @switch((string) ($recordedExchanges[(int) $productRefundId]->direction ?? ''))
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

                                                    {{-- J330, owner ruling of 2026-12-05: «Until
                                                         the difference is genuinely settled,
                                                         display an honest pending-payment state.»
                                                         The state is MIRRORED here and the control
                                                         is not: asking for the difference has one
                                                         entry point, the order view's exchange
                                                         card, for the reason that card's own note
                                                         gives -- a second entry point for one money
                                                         operation is how two surfaces come to hold
                                                         two ideas of the same rule. Read from the
                                                         stored row supplied by this handler. --}}
                                                    @if ((string) ($recordedExchanges[(int) $productRefundId]->direction ?? '') === 'collect_from_customer')
                                                        <span class="d-block text-sm mt-1 exchange-collection-mirror">
                                                            @switch((string) ($recordedExchangeRequests[(int) $productRefundId]->state ?? ''))
                                                                @case('requested')
                                                                    {{ __('The customer has been asked and has not answered yet.') }}
                                                                    @break
                                                                @case('accepted')
                                                                    {{ __('The customer agreed to pay. The money has not arrived.') }}
                                                                    @break
                                                                @case('settled')
                                                                    {{ __('Confirmed by the payment provider.') }}
                                                                    @break
                                                                @default
                                                                    {{ __('No payment has been requested yet.') }}
                                                            @endswitch
                                                        </span>
                                                    @endif
                                                </div>
                                            @elseif (in_array(($data['exchange']['reason'] ?? null), [
                                                \App\Services\OrderExchange::REFUSED_NOT_AUTHORISED,
                                                \App\Services\OrderExchange::REFUSED_TABLE_ABSENT,
                                            ], true))
                                                {{-- Deliberately silent. A principal who may not
                                                     change this order, and an installation with no
                                                     exchange table, are both told nothing rather
                                                     than advertised a feature they cannot use. --}}
                                            @else
                                                <span class="exchange-not-offered text-sm">
                                                    @switch(($data['exchange']['reason'] ?? null))
                                                        @case(\App\Services\OrderExchange::REFUSED_LINE_NOT_RETURNED)
                                                            {{ __('Mark the item returned first; there is nothing to exchange yet.') }}
                                                            @break
                                                        @case(\App\Services\OrderExchange::REFUSED_REFUND_IN_FLIGHT)
                                                            {{ __('A refund on this order is approved and not yet paid. Settle or cancel it first.') }}
                                                            @break
                                                        @case(\App\Services\OrderExchange::REFUSED_NOT_DELIVERED)
                                                            {{ __('An exchange can only be recorded for a delivered order.') }}
                                                            @break
                                                        @case(\App\Services\OrderExchange::REFUSED_ALREADY_EXCHANGED)
                                                            {{ __('This item has already been exchanged.') }}
                                                            @break
                                                        @case(\App\Services\OrderExchange::REFUSED_LINE_NOT_ON_ORDER)
                                                            {{ __('That item is not on this order.') }}
                                                            @break
                                                        @default
                                                            {{ __('No exchange can be offered for this item.') }}
                                                    @endswitch
                                                </span>
                                            @endif
                                        </td>
                                    </tr>
                                    @endforeach
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <td>  </td>
                                        <td>
                                            {{-- GAP-1102. The condition was
                                                 `$RefundStatus['shiping_deduct'] ?? '' && $RefundStatus['shiping_deduct'] == '1'`
                                                 -- a SECOND read of the store's deduct-shipping
                                                 setting, Eloquent and unordered, while the server's
                                                 refusal read the same rows raw with `orderBy('id')`.
                                                 Two staff of one store make two rows per name
                                                 (`updateStatus()` writes one per user), so the two
                                                 could pick different ones and this screen could
                                                 render a box the server answers 422 to -- telling a
                                                 merchant to switch on a setting their own screen
                                                 shows as on.

                                                 `shipping_offered` is the answer
                                                 `RefundIntegrityService::refundEntitlementLimit()`
                                                 actually took, which is the same answer the
                                                 refusal and the ceiling read. One answer, so the
                                                 disagreement is unexpressible rather than unlikely.
                                                 Absent (the order could not be loaded) means no
                                                 box: the screen has no figures then either.

                                                 GAP-1221 adds the RETURN STATE, which is the axis
                                                 GAP-1102 did not cover. The ceiling's shipping arm
                                                 is `$wholeOrderReturned ? ... : 0.0`, so on a
                                                 PARTIALLY returned order the server pays no
                                                 shipping whatever the policy says -- and this box
                                                 was on that screen, offering a control whose only
                                                 effect is to add a delivery charge the ceiling
                                                 then clamps away, and whose tick was recorded in
                                                 audit_logs as a column write that never happened.
                                                 Both keys are the entitlement's OWN answers, so
                                                 the box and the payout still cannot disagree. --}}
                                            @if (($refundEntitlement['shipping_offered'] ?? false)
                                                && ($refundEntitlement['whole_order_returned'] ?? false))
                                                @if(isset($plan->shipping_method) && $plan->shipping_method == 'on')
                                                    <div class="col-md-4">
                                                        {{-- GAP-060 / WS I4. TWO THINGS, and only the
                                                             second is this row's subject.

                                                             The caption carried `for=""` -- an empty
                                                             `for` reads as an attribute that is
                                                             present and associates the words with no
                                                             control at all, so clicking them toggled
                                                             nothing and no reader tied them to the
                                                             checkbox. It now names the checkbox, and
                                                             the empty sibling label that followed is
                                                             gone rather than left to announce a second
                                                             nameless control.

                                                             The instruction is the requirement: ticking
                                                             this ADDS `delivered_charge` to the refund
                                                             and POSTs to `updateFinalPrice` on the
                                                             click, so the total changes and is stored
                                                             before the merchant presses anything else.
                                                             Nothing on the screen said either half. --}}
                                                        <label class="form-check-label" for="customCheckdef1trending"><b>{{ __('Refund Shipping Amount')}} : </b></label>
                                                        <input type="hidden" name="trending" value="0">
                                                        {!! Form::checkbox("trending", 1, null, ["class" => "form-check-input input-primary check-shipp", "id"=>"customCheckdef1trending", "aria-describedby" => "refund_shipping-help"]) !!}
                                                        <x-ss.field-help for="refund_shipping">{{ __('Tick this to add the delivery charge to the refund. The refund total is saved as soon as you tick it.') }}</x-ss.field-help>
                                                    </div>
                                                @endif
                                            @endif

                                            {{-- `J371` / `J332` — THE SHIPPING-REFUND POLICY THIS
                                                 SCREEN'S FIGURES REST ON IS NOT CONFIRMED.

                                                 The owner ruled on 2026-12-03 that merchants must
                                                 confirm their actual shipping-refund policy once,
                                                 because the switch that sets it was labelled
                                                 BACKWARDS in English and Arabic until GAP-1114 --
                                                 so the stored value may be the opposite of what the
                                                 merchant meant, and since J1 it decides a payout. A
                                                 store that has never opened the Refund tab has
                                                 disclosed nothing at all.

                                                 IT CHANGES NOTHING ON THIS SCREEN. The box above
                                                 renders on the entitlement's own `shipping_offered`
                                                 exactly as before and the payout is unmoved; this
                                                 is the ask, not a gate. `shipping_policy_disclosure`
                                                 is the entitlement's own key, so this prompt and the
                                                 ceiling cannot come to disagree -- the same reason
                                                 GAP-1102 moved the box's condition here. --}}
                                            @if (($refundEntitlement['shipping_policy_disclosure'] ?? '')
                                                === \App\Services\RefundPolicy::DISCLOSURE_AWAITING_CONFIRMATION)
                                                <p class="text-sm mt-2 mb-0" role="note">
                                                    {{ __('Your shipping-refund policy has not been confirmed yet. Confirm it on the Refund tab of your settings; nothing about this refund changes until you do.') }}
                                                </p>
                                            @endif
                                        </td>
                                        <input type="hidden" value="{{ $refund_requests->product_refund_price }}" name="refunded_amount" class="refunded_amount">
                                        <td class="refunded_amount"><b>{{ $refund_requests->product_refund_price }}</b></td>
                                        <td></td>
                                        {{-- The Exchange column's footer cell. Present so the
                                             footer row still has one cell per header: a short
                                             `tfoot` row silently shifts every cell above it. --}}
                                        <td></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>

                        {{-- J39-a / owner decision 2026-11-30 (batch five).

                             THE MERCHANT COULD NOT SEE WHAT THEY WERE PAYING OUT, AND THAT IS
                             HALF OF WHY THE TAX RULING WAS NOT MET. Measured before this block:
                             this file contained ZERO occurrences of `tax` (case-insensitive) and
                             ZERO editable `refund_amount` inputs, and the figure the refund button
                             posts is the TEXT of the cell above. So the only figure on the screen
                             was the goods -- the shopper's own posted sub-total -- and the tax the
                             platform now pays out appeared nowhere at all.

                             EVERY FIGURE HERE IS SERVER-COMPUTED, by the same method that bounds
                             the payout (`RefundIntegrityService::refundEntitlementLimit()`), so the
                             screen cannot disagree with the settlement. Nothing here is posted
                             anywhere: it is a disclosure, not an input, which is deliberate --
                             making the tax client-supplied is exactly what the ruling forbids. --}}
                        @if(! empty($refundEntitlement))
                            <div class="mt-4" data-ss-refund-breakdown>
                                <h6 class="mb-2">{{ __('Refund breakdown') }}</h6>
                                {{-- `aria-describedby`, because the hint below is the TABLE's
                                     description and the design system's own component docblock
                                     forbids an orphan: "a hint nothing points at is decoration --
                                     on screen for a sighted mouse user and absent from the
                                     accessible description". --}}
                                <table class="table ss-table mb-0" aria-describedby="refund_breakdown-help">
                                    <tbody>
                                        <tr>
                                            <th scope="row" class="fw-normal">{{ __('Returned goods') }}</th>
                                            <td class="text-end">{{ $refundEntitlement['goods'] }}</td>
                                        </tr>
                                        <tr>
                                            {{-- GAP-1100. This row read `Shipping charged`, and the
                                                 figure beside it is the entitlement's SHIPPING ARM --
                                                 what this refund may pay, not what the order charged.
                                                 The two were the same number until the arm acquired
                                                 conditions; it is 0.00 on a partial return, and since
                                                 J1 also 0.00 for a store whose disclosed policy
                                                 deducts the shipping -- which is every store that has
                                                 never saved the Refund tab. So a merchant was told
                                                 `Shipping charged 0.00` about an order that charged
                                                 20.00. GAP-316's standing rule is that a figure names
                                                 what it is; the label now does, and the SHARED
                                                 `Shipping charged` string is left alone because the
                                                 reports card uses it for the figure it really means
                                                 (pinned by SalesStatsPassesItsCollectionFigureTest). --}}
                                            <th scope="row" class="fw-normal">{{ __('Shipping refundable') }}</th>
                                            <td class="text-end">{{ $refundEntitlement['shipping'] }}</td>
                                        </tr>
                                        <tr>
                                            <th scope="row" class="fw-normal">{{ __('Tax paid') }}</th>
                                            <td class="text-end">{{ $refundEntitlement['tax'] }}</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">{{ __('Most that can be refunded') }}</th>
                                            <td class="text-end"><b>{{ $refundEntitlement['limit'] }}</b></td>
                                        </tr>
                                    </tbody>
                                </table>
                                {{-- `F1` OF THE SECOND INDEPENDENT FINANCIAL REVIEW RESHAPED THIS
                                     CHAIN, and the reason is worth keeping with it. The clamp and
                                     the tax used to be ONE arm, keyed on `bounded_by_what_was_paid`
                                     -- so a couponed order was told "the refund is limited to what
                                     was paid and no tax is added", and the second half of that
                                     sentence WAS the defect. They are two independent facts: a
                                     couponed order is bounded AND carries its tax; an inclusive
                                     order may be neither. So the chain below answers only the tax
                                     question, and the bound is a second sentence after it. --}}
                                {{-- GAP-1224. THREE NIL CAUSES, NOT TWO, AND EACH NAMES A DIFFERENT
                                     REMEDY. `BASIS_ALREADY_REFUNDED` arrived with GAP-1103 and the
                                     server got its own refusal for it while this chain did not, so
                                     a fully refunded order fell through to a TAX arm and the
                                     merchant read a sentence about the order's decomposition beside
                                     a 0.00 ceiling. This one's remedy is that there is none -- the
                                     money has been returned -- which is exactly why it cannot share
                                     an arm with "record the payment" or "record the total".

                                     `?? false` ON EVERY FLAG. The controller populates all of them
                                     today, so none of these is a live defect; the reads are one
                                     missing key away from taking the screen down, and `show()`
                                     catches every throwable and redirects with "Something Went
                                     wrong." -- a 500 that reads as a bug rather than as a missing
                                     disclosure. --}}
                                <x-ss.field-help for="refund_breakdown">
                                    @if($refundEntitlement['nothing_paid'] ?? false)
                                        {{ __('Nothing has been recorded as paid on this order, so no amount can be refunded against it yet.') }}
                                    @elseif($refundEntitlement['no_recorded_amount'] ?? false)
                                        {{ __('This order records neither a total nor a payment amount, so no amount can be refunded against it yet. Record the order total first.') }}
                                    @elseif($refundEntitlement['already_refunded_in_full'] ?? false)
                                        {{ __('This order has already been refunded in full, so there is nothing left to refund against it.') }}
                                    @else
                                        @if($refundEntitlement['tax_inside_the_lines'] ?? false)
                                            {{ __('The tax on this order is already inside the item prices, so returning the items gives it back and no tax is added on top.') }}
                                        @elseif($refundEntitlement['tax_not_decomposable'] ?? false)
                                            {{ __('This order\'s goods, shipping and tax do not add up to the amount it records as charged, so no tax is added automatically.') }}
                                        @elseif($refundEntitlement['includes_tax'] ?? false)
                                            {{ __('This is a full return, so the tax on the amount being refunded is added automatically.') }}
                                        @else
                                            {{ __('A refund cannot exceed this amount. The tax is added only when the whole order comes back.') }}
                                        @endif
                                        @if($refundEntitlement['bounded_by_what_was_paid'] ?? false)
                                            {{ __('The amount is also limited to what this order records as paid.') }}
                                        @endif
                                    @endif
                                </x-ss.field-help>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
            <div class="col-xxl-5">
                <div class="card  p-4">
                    <div class="card-header p-0 d-flex justify-content-between pb-0 border-0">
                        <h5 class="mb-4">{{ __('Order Refund Information') }}</h5>
                    </div>
                    <div class="card-body p-3 rounded" style="background: var(--ss-surface-sunken);">
                        <div class="">
                            <div class="">
                                    @php
                                        $image = $refund_requests['attachments'];
                                        $cdecef = json_decode($image);
                                    @endphp
                                    <div class="d-flex align-items-center gap-3 ">
                                        <p>{{ __('Refund Reason') }} :</p>
                                        @if($refund_requests->refund_reason != 'Other')
                                            <p class="text-break">{{ $refund_requests['refund_reason'] }}</p>
                                        @else
                                            <p class="text-break">{{ $refund_requests['custom_refund_reason'] }}</p>
                                        @endif
                                    </div>
                                    {{-- THE RETURN WINDOW, ON THE SCREEN WHERE THE MERCHANT
                                         DECIDES.  `P04-RET-02`, Owner Decision 10's *"expose the
                                         policy consistently through the storefront, merchant
                                         interface and Flutter where applicable."*

                                         MEASURED BEFORE THIS LINE: this screen showed the
                                         shopper's REASON and nothing about the policy, while
                                         `show()` has already called `Order::order_detail()` and so
                                         held the five window keys all along. So the merchant
                                         approving or declining could not see whether the request
                                         arrived inside the window they themselves configured, nor
                                         whether the stated reason is one the setting cannot bound.

                                         NOT THE STOREFRONT'S FIVE-STATE PARTIAL, AND NOT A SECOND
                                         COPY OF IT EITHER. That partial is Tailwind and this is the
                                         Bootstrap 5 WorkDo admin (CLAUDE.md: the merchant admin is
                                         not Tailwind), and more to the point the merchant is
                                         reading a DIFFERENT statement: not "when may I return
                                         this", but "was this request within the window, and does
                                         the window even apply to the reason given". Two facts, in
                                         words, for a decision -- which is why this is not the
                                         five-way switch that `order/view.blade.php` carries.

                                         THE REASON IS THE SHOPPER'S STORED ONE, judged by
                                         `ReturnWindowPolicy::isStatutoryProtected()` -- the same
                                         exact-match predicate the two shopper doors enforce, so the
                                         screen cannot disagree with what the server did. `Other`
                                         carries the free-text field, which is never statutory.

                                         MEANING IN THE WORDS, NOT THE COLOUR: every branch prints a
                                         full sentence, so the line survives dark mode and either
                                         text direction, and the only styling is the muted class the
                                         neighbouring lines already use. --}}
                                    @php
                                        $ssWindowState = $order['return_window_state'] ?? null;
                                        $ssWindowCloses = ($order['return_window_closes_on'] ?? null)
                                            ? \Carbon\Carbon::parse($order['return_window_closes_on'])->translatedFormat('F j, Y')
                                            : null;
                                        /* THE STORED SELECT VALUE AND NOT THE FREE TEXT, because
                                           that is what the two shopper doors judge: both pass
                                           `refund_reason` to `ReturnWindowPolicy::refusalFor()`,
                                           so a shopper who picks `Other` has stated no protected
                                           reason however they filled the box in. An earlier draft
                                           of this block read `custom_refund_reason` for `Other`
                                           and would have told the merchant a request was
                                           statutorily protected where the SERVER had refused it --
                                           the screen looser than the door, which is worse than no
                                           line at all. Pinned by
                                           `test_a_free_text_reason_containing_a_protected_phrase_is_not_called_statutory`. */
                                        $ssStatutory = \App\Services\ReturnWindowPolicy::isStatutoryProtected(
                                            $refund_requests->refund_reason ?? ''
                                        );
                                    @endphp
                                    @if ($ssWindowState === \App\Services\ReturnWindowPolicy::STATE_OPEN)
                                        <div class="d-flex align-items-center gap-3" data-merchant-return-window="open">
                                            <p>{{ __('Return window') }} :</p>
                                            <p class="text-break text-muted">{{ __('Returns are open until :date', ['date' => $ssWindowCloses]) }}</p>
                                        </div>
                                    @elseif ($ssWindowState === \App\Services\ReturnWindowPolicy::STATE_CLOSED)
                                        <div class="d-flex align-items-center gap-3" data-merchant-return-window="closed">
                                            <p>{{ __('Return window') }} :</p>
                                            <p class="text-break text-muted">
                                                {{ __('Returns closed on :date', ['date' => $ssWindowCloses]) }}
                                                @if ($ssStatutory)
                                                    {{ __('This reason keeps its statutory return rights regardless of the window.') }}
                                                @endif
                                            </p>
                                        </div>
                                    @elseif ($ssWindowState === \App\Services\ReturnWindowPolicy::STATE_DELIVERY_DATE_NOT_RECORDED)
                                        <div class="d-flex align-items-center gap-3" data-merchant-return-window="delivery_date_not_recorded">
                                            <p>{{ __('Return window') }} :</p>
                                            <p class="text-break text-muted">{{ __('This order has no recorded delivery date, so no return window can be shown.') }}</p>
                                        </div>
                                    @endif
                                    {{-- `not_delivered` and `policy_not_recorded` print nothing
                                         here, for the reason the storefront partial gives: an
                                         unbound order has no window to report, and a refund request
                                         on an undelivered order is already refused upstream by the
                                         shopper door's own rule, so a window line would be noise
                                         beside a decision that is not about the window. --}}
                                    @if(!empty($refund_requests->attachments))
                                    <div class="d-flex align-items-center gap-4">
                                        <p>{{ __('Refund Image') }} :</p>
                                            <p>
                                                @foreach ($cdecef as $imagePath)
                                                    <a href="{{ get_file($imagePath ) }}" target="_blank">
                                                        <img src="{{ get_file($imagePath ) }}" alt="Image" class="refund-image">
                                                    </a>
                                                @endforeach
                                            </p>
                                        </div>
                                    @endif
                                    <input type="hidden" class="refund_id" value="{{ $refund_requests['id'] }}">
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="text-end">
        <button type="button" class="ss-btn ss-btn--primary ss-btn--sm mt-2 accept-button" data-refund-id="{{ $refund_requests['id'] }}">{{ __('Accept Request') }}</button>
        <button type="button" class="ss-btn ss-btn--danger-quiet ss-btn--sm mt-2 cancel-button" data-refund-id="{{ $refund_requests['id'] }}">{{ __('Cancel Request') }}</button>
            @if ($RefundStatus['manage_stock'] ?? '' && $RefundStatus['manage_stock'] ?? '' == '1')
                <button type="button" class="ss-btn ss-btn--secondary ss-btn--sm mt-2" id="manage-button">{{ __('Manage Stock')}}</button>
            @endif
        <button type="button" class="ss-btn ss-btn--primary ss-btn--sm mt-2" id="refund-amount">{{ __('Refund Amount')}}</button>
    </div>
</div>
@endsection
@push('custom-script')
<script>
    /*
     * P2.5 refund-silent-ajax-failures. Four of the five AJAX calls on this screen declared only
     * a success handler, so every non-2xx answer was discarded and the two buttons that restock
     * goods and pay money out looked dead rather than refused. The fifth declared an error
     * handler that threw the server's own message away for a hardcoded English sentence.
     *
     * MEASURED, and the reason this is status-first rather than body-first: a stale CSRF token
     * answers 419 with a body of its own, and an unhandled 500 answers "Server Error" or the raw
     * exception text when debug is on. Preferring the body wherever it is non-empty therefore
     * shows the merchant framework English on a money path and leaves the translated strings
     * below permanently unreachable. So the body is trusted only for the statuses this
     * controller itself writes through refundDenied.
     *
     * Deliberately does NOT hide a control and does NOT write manageButtonClicked or
     * refundedClicked: a refusal must leave the button usable once the permission is granted, and
     * those keys were read on every later page load. No loader fade either -- loader.js only ever
     * fades the loader in for an input[type="submit"], and these triggers are buttons, so the
     * fadeOut calls on this screen are a measured no-op.
     */
    function refundAjaxRefusal(xhr) {
        var authored = (xhr.status === 403 || xhr.status === 404 || xhr.status === 409 || xhr.status === 422);
        var body = (authored && xhr.responseJSON && typeof xhr.responseJSON.message === 'string')
            ? xhr.responseJSON.message
            : '';

        if (body !== '') {
            show_toastr('{{ __('Error') }}', body, 'error');
            return;
        }

        if (xhr.status === 403) {
            show_toastr('{{ __('Error') }}', '{{ __('You are not allowed to do this.') }}', 'error');
        } else if (xhr.status === 419) {
            show_toastr('{{ __('Error') }}', '{{ __('Your session has expired. Please reload the page.') }}', 'error');
        } else {
            show_toastr('{{ __('Error') }}', '{{ __('Something went wrong. Please try again.') }}', 'error');
        }
    }

    /*
     * ONE AUTHORITATIVE VISIBILITY PASS, and it is the database that decides.
     *
     * This branch used to run inside a bare deferred timer, which gave it no delay but did put
     * it in its own macrotask. In jQuery 3.6 every ready handler already runs in its own
     * macrotask, so that accidentally made this the LAST visibility writer -- it overrode two
     * further handlers below that set the same buttons from browser-global localStorage keys.
     * All four controls therefore painted first and rearranged in front of the merchant.
     *
     * Removing the timeout alone would have been worse than the flash: those two writers would
     * have become authoritative, and because refundedClicked carries no refund-request id, one
     * completed refund would have hidden Refund Amount on every later refund request in that
     * browser with no way back but clearing site data. They are gone with it, so the status from
     * the database is the only thing that decides what is reachable.
     */
    $(document).ready(function() {
        var initialStatus = '{{ $refund_requests["refund_status"] }}';

        if (initialStatus === 'Processing') {
            $('#manage-button').hide();
            $('#refund-amount').hide();
            $('.accept-button').show();
            $('.cancel-button').show();
        }
        else if (initialStatus === 'Accept') {
            $('#manage-button').show();
            $('#refund-amount').show();
            $('.accept-button').hide();
            $('.cancel-button').hide();
        }
        else if (initialStatus === 'Cancel') {
            $('.accept-button').hide();
            $('.cancel-button').hide();
            $('#manage-button').hide();
            $('#refund-amount').hide();
        }
        else if (initialStatus === 'Refunded') {
            $('.accept-button').hide();
            $('.cancel-button').hide();
            $('#manage-button').hide();
            $('#refund-amount').hide();
        }
        else {
            /* refund_status is a plain string column with no database constraint, so an
               unrecognised value must not leave every action live on a money path. */
            $('.accept-button').hide();
            $('.cancel-button').hide();
            $('#manage-button').hide();
            $('#refund-amount').hide();
        }
    });

    /*
     * RET-002 -- RECORD THE INSPECTED CONDITION OF ONE RETURNED LINE.
     *
     * It posts the product id AND the variant id the SERVER resolved from the order's own
     * product_json, never 0 for a variant line: the gate the three restock doors consult keys a
     * verdict on (store, order, product, variant), so a verdict filed under the wrong variant would
     * show the merchant "damaged" while the goods went back on sale.
     *
     * Uses refundAjaxRefusal() like every other call on this screen, so a 403, 404, 422 or 500 is
     * shown with the server's own reason instead of looking dead. It hides no control and sets no
     * localStorage key, for the reason that function's own note gives.
     */
    $('.save-return-condition').click(function() {
        var productId = $(this).data('product-id');
        var $select = $('#return_condition_' + productId);
        var verdict = $select.val();

        if (!verdict) {
            show_toastr('{{ __('Error') }}', '{{ __('Choose a condition for the returned item.') }}', 'error');
            return;
        }

        $.ajax({
            type: 'POST',
            url: '{{ route('order.return.inspection') }}',
            data: {
                _token: '{{ csrf_token() }}',
                id: '{{ $order['id'] }}',
                product_id: productId,
                variant_id: $select.data('variant-id'),
                verdict: verdict
            },
            success: function(data) {
                show_toastr('{{ __('Success') }}', data.message, 'success');
            },
            error: function(xhr) {
                refundAjaxRefusal(xhr);
            }
        });
    });

    /*
     * RET-003 / RET-004 -- RECORD AN EXCHANGE AGAINST THIS DELIVERED ORDER. Owner ruling J41.
     *
     * NOTHING IS COMPUTED HERE. The credit, the difference and its direction come back from the
     * door, which gets them from RefundIntegrityService at the moment it commits. A page that did
     * its own arithmetic would be a second answer to a money question, and the two would disagree
     * the first time a bound moved.
     *
     * The variant id is the one the SERVER resolved from the order's own product_json -- the same
     * value the condition control above posts, and for the same reason: the engine matches a line
     * on (product_id, variant_id), so posting 0 for a variant line would miss the line entirely.
     *
     * Refusals go through refundAjaxRefusal() like every other call on this screen, so the
     * server's own sentence is shown. The door answers 403 only for the authorisation refusal and
     * 422 for everything else, each with a `state` a reader can branch on and a worded `message`.
     */
    $('.record-exchange').click(function() {
        var productId = $(this).data('product-id');
        var $panel = $('#exchange_panel_' + productId);
        var $button = $(this);
        var replacement = $('#replacement_product_' + productId).val();
        var price = $('#replacement_price_' + productId).val();

        if (!replacement) {
            show_toastr('{{ __('Error') }}', '{{ __('Choose a replacement item.') }}', 'error');
            return;
        }

        if (price === '' || price === null) {
            show_toastr('{{ __('Error') }}', '{{ __('Enter the price of the replacement item.') }}', 'error');
            return;
        }

        /* Disabled for the duration, so a second click cannot start a second exchange of one
           line. The engine refuses the duplicate anyway -- one exchange per returned line, by a
           unique index -- so this is courtesy, not the control. */
        $button.prop('disabled', true);

        $.ajax({
            type: 'POST',
            url: '{{ route('order.exchange') }}',
            data: {
                _token: '{{ csrf_token() }}',
                id: '{{ $order['id'] }}',
                product_id: productId,
                variant_id: $panel.data('variant-id'),
                replacement_product_id: replacement,
                replacement_price: price,
                units: $('#exchange_units_' + productId).val(),
                notes: $('#exchange_notes_' + productId).val()
            },
            success: function(data) {
                show_toastr('{{ __('Success') }}', data.message, 'success');

                var settled = {
                    'even': '{{ __('An even swap: nothing to collect or refund.') }}',
                    'collect_from_customer': '{{ __('The customer owes the difference.') }}',
                    'refund_to_customer': '{{ __('The difference is owed back to the customer.') }}'
                };

                /* .text() and not .html(): every value below is a server figure, and building
                   markup out of a response is how a reflected value becomes script. */
                $('#exchange_outcome_' + productId).text(
                    '{{ __('Credit') }}: ' + data.original_refundable +
                    ' | {{ __('Quoted') }}: ' + data.replacement_price +
                    ' | {{ __('Difference') }}: ' + data.difference +
                    ' — ' + (settled[data.direction] || '')
                );

                /* The panel is spent: one exchange per returned line. The merchant sees the
                   figures rather than a form that would now be refused. */
                $panel.find('.exchange-replacement, .exchange-price, .exchange-units, .exchange-notes, .record-exchange')
                      .prop('disabled', true);
            },
            error: function(xhr) {
                $button.prop('disabled', false);
                refundAjaxRefusal(xhr);
            }
        });
    });

    $('.accept-button').click(function() {
        var refundId = $(this).data('refund-id');
        localStorage.setItem('actionPerformed', 'Accept');
        $.ajax({
            type: 'POST',
            url: '{{ route('update-refund-status') }}',
            data: { _token: '{{ csrf_token() }}', refund_id: refundId },
            success: function(data) {
                $('#loader').fadeOut();
                if (data.status === 'Accept') {
                    $('.accept-button').hide();
                    $('.cancel-button').hide();
                    $('#manage-button').show();
                    $('#refund-amount').show();
                    show_toastr('Success', data.message, 'success');

                    localStorage.setItem('actionPerformed', true);
                } else {
                    $('#manage-button').hide();
                    $('#refund-amount').hide();
                    $('.accept-button').show();
                    $('.cancel-button').show();
                    show_toastr('Error', data.message, 'error');
                }
            },
            error: function (xhr) {
                refundAjaxRefusal(xhr);
            },
        });
    });

    $('.cancel-button').click(function (e) {
        e.preventDefault();

        /* Read the DOM BEFORE the dialog: `this` is the button only in this scope, and the
           reads must happen while the page is untouched. */
        var refundId = $(this).data('refund-id');
        var product_refund_qty = $('.product_refund_qty').val();
        var subtotalString = $('.product_refund_price').val();
        var subtotal = parseFloat(subtotalString.replace('USD', '').trim());

        /*
         * This action is terminal: LEGAL_TRANSITIONS leaves no way back out of the state it
         * writes, so the server refuses any later change and a stray click is not undoable
         * through this screen at all. SweetAlert rather than the shared confirmation class
         * bound in custom.js: that handler ends in form.submit() on closest('form'), this
         * view has no form, and its own preventDefault does not stop the separately-bound
         * handler below -- so the dialog would open while the request posted regardless.
         */
        Swal.mixin({
            customClass: { confirmButton: 'btn btn-success', cancelButton: 'btn btn-danger' },
            buttonsStyling: false
        }).fire({
            title: '{{ __('Are You Sure?') }}',
            text: '{{ __('This action can not be undone. Do you want to continue?') }}',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: '{{ __('Yes') }}',
            cancelButtonText: '{{ __('No') }}',
            reverseButtons: true
        }).then(function (result) {
            if (!result.isConfirmed) {
                return;
            }

            $.ajax({
                type: 'POST',
                url: '{{ route('cancel.refund.status') }}',
                data: {
                    _token: '{{ csrf_token() }}',
                    refund_id: refundId,
                    product_refund_qty: product_refund_qty,
                    subtotal: subtotal,
                },

                success: function(data) {
                    $('#loader').fadeOut();
                    if (data.status === 'Cancel') {
                        $('.accept-button').hide();
                        $('.cancel-button').hide();
                        $('#manage-button').hide();
                        $('#refund-amount').hide();
                        show_toastr('Success', data.message, 'success');

                        localStorage.setItem('actionPerformed', true);
                    } else {
                        $('#manage-button').hide();
                        $('#refund-amount').hide();
                        $('.accept-button').show();
                        $('.cancel-button').show();
                        show_toastr('Error', data.message, 'error');
                    }
                },
                error: function (xhr) {
                    refundAjaxRefusal(xhr);
                },
            });

            localStorage.setItem('actionPerformed', 'Cancel');
        });
    });


    $(document).ready(function() {
        $(document).on('click', '#manage-button', function(e) {
            var refundId = $('.refund_id').val();
            var product_refund_qty = $('.product_refund_qty').val();

            localStorage.setItem('actionPerformed', 'Accept');
            var data = {
                refundId: refundId,
                product_refund_qty: product_refund_qty,
            }
            $.ajax({
                url: '{{ route('refund.stock') }}',
                method: 'POST',
                data: data,
                context: this,
                success: function(response) {
                    $('#loader').fadeOut();
                    $('#manage-button').hide();
                    /* WRITE RETAINED, READER DELETED. Nothing reads this key any more. The
                       reader that used to hide #manage-button from it is gone, because the key is
                       browser-global rather than per-refund -- one merchant's click changed what
                       they saw on every OTHER refund, and clearing site data restored buttons for
                       work already done. Visibility is now decided solely by the server-rendered
                       `refund_status` pass. The write is left in place because removing it is a
                       behaviour change to a money path for no gain: dead state, not a live
                       dependency. Do not go looking for the consumer.

                       This note deliberately does NOT quote the old reader call. The guard at
                       RefundActionBarHierarchyTest::test_no_browser_global_localstorage_key_decides_what_the_merchant_can_reach
                       scans the raw source for that literal with no comment stripping, so quoting
                       it here fails the test -- which is the guard working, not a flaw in it. */
                    localStorage.setItem('manageButtonClicked', 'true');
                    show_toastr('Success', response.message, 'success');
                },
                error: function (xhr) {
                    refundAjaxRefusal(xhr);
                },
            });
        });
    });



    $(document).ready(function () {
        $('.check-shipp').click(function () {
            var trendingChecked = $('#customCheckdef1trending').is(':checked');
            var subtotalString = $('.refunded_amount').val();

            var subtotal = parseFloat(subtotalString.replace('$', '').trim());
            var deliveryPrice = parseFloat('{{ $order['delivered_charge'] }}');
            var refundId = $('.refund_id').val();

            var finalPrice = trendingChecked ? subtotal + deliveryPrice : subtotal;
            var finalPriceFormatted = finalPrice.toFixed(2);

            $.ajax({
                url: '{{ route('updateFinalPrice', $order['id']) }}',
                method: 'POST',
                data: {
                    finalPrice: finalPrice,
                    refundId: refundId,
                    _token: '{{ csrf_token() }}'
                },
                success: function (response) {
                    $('#loader').fadeOut();
                    $('.refunded_amount').html('<b class="abc">' + response.refund_amount + '</b>');
                    show_toastr('Success', response.message, 'success');
                },
                error: function (xhr) {
                    refundAjaxRefusal(xhr);
                }
            });
        });
    });



    $(document).ready(function() {
        $(document).on('click', '#refund-amount', function(e) {
            e.preventDefault();

            /* Read the DOM BEFORE the dialog, while the page is untouched. */
            var refundId = $('.refund_id').val();
            var refund_amount = $("td.refunded_amount b").text();
            var isTrendingChecked = $('#customCheckdef1trending').is(':checked');

            var data = {
                refundId: refundId,
                refund_amount: refund_amount,
                isTrendingChecked: isTrendingChecked,
            }

            /*
             * This action is terminal: LEGAL_TRANSITIONS leaves no way back out of the state it
             * writes, so the server refuses any later change and a stray click is not undoable
             * through this screen at all. SweetAlert rather than the shared confirmation class
             * bound in custom.js: that handler ends in form.submit() on closest('form'), this
             * view has no form, and its own preventDefault does not stop the separately-bound
             * handler below -- so the dialog would open while the request posted regardless.
             */
            Swal.mixin({
                customClass: { confirmButton: 'btn btn-success', cancelButton: 'btn btn-danger' },
                buttonsStyling: false
            }).fire({
                title: '{{ __('Are You Sure?') }}',
                text: '{{ __('This action can not be undone. Do you want to continue?') }}',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: '{{ __('Yes') }}',
                cancelButtonText: '{{ __('No') }}',
                reverseButtons: true
            }).then(function (result) {
                if (!result.isConfirmed) {
                    return;
                }

                $.ajax({
                    url: '{{ route('refund.amount', $order['id']) }}',
                    method: 'POST',
                    data: data,
                    context: this,
                    success: function(response) {
                        $('#loader').fadeOut();
                        if (response.status === 'Refunded') {
                            $('#refund-amount').hide();
                            /* WRITE RETAINED, READER DELETED -- same as the note on the
                               manage-stock key above. The reader that hid #refund-amount from
                               this key is gone; `refund_status` governs it now. Dead state,
                               deliberately left. */
                            localStorage.setItem('refundedClicked', 'true');
                            show_toastr('Success', response.message, 'success');
                        } else {
                            $('#refund-amount').show();
                            show_toastr('Error', response.message, 'error');
                        }
                    },
                    error: function (xhr) {
                        refundAjaxRefusal(xhr);
                    },
                });
            });
        });
    });

</script>

@endpush