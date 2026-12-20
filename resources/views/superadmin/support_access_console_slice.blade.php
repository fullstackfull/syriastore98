{{--
    SUPPORT-004 (fourth clause) — ONE SLICE OF ONE STORE, read through one named grant.

    THE AUTHORISATION IS THE CONTROLLER'S AND IS RE-ASKED ON EVERY HIT -- grantee ownership, then
    `SupportAccessGate::grantIsActive()`, which is where revocation, expiry, the kind ceiling, the
    emergency-approval rule and the scope coverage all live. This view renders what it is handed and
    decides nothing about who may see it.

    READ-ONLY, AND THERE IS NO FORM ON THIS PAGE AT ALL. A support grant is consent to LOOK. Nothing
    here links to an edit screen, because a link an operator cannot use is worse than no link, and
    one they CAN use would be access the merchant did not agree to.

    NO SHOPPER IDENTITY ON THE ORDERS SLICE, DELIBERATELY. The orders table carries `customer_id`
    and this page does not select it: "scoped" means a merchant who consents to support seeing their
    orders has not thereby consented to support seeing who their shoppers are. That is what the
    separate customers scope is for, and a merchant can consent to one without the other.

    THE CUT IS STATED RATHER THAN HIDDEN. A reader who does not know a list is truncated reads the
    oldest row shown as the oldest row there is, and would tell a merchant so.

    AMOUNTS CARRY THE ORDER'S OWN RECORDED CURRENCY. Formatting through the admin's currency helper
    would read the ACTING principal's resolved store, which for the platform operator is a hardcoded
    `1` -- so every merchant's totals would be labelled with store 1's symbol, which reads as a fact.

    `@extends` + `@section`, never the component-slot shape; `ss-btn` rather than the host theme's
    primary control (measured at 2.58:1 in both dark combinations); not Tailwind on this side.

    THE DATA HANDLES: `data-ss-support-access-console-slice` carries the slice name so a door test
    can assert WHICH page it landed on, not merely that it got a 200.
--}}
@extends('layouts.app')

@section('page-title')
    {{ $sliceLabel }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('platform.support_access_console.index') }}">{{ __('Support console') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ $sliceLabel }}
    </li>
@endsection

@section('content')
@php
    /* A RAW BUILDER ROW GIVES A STRING, NOT A CARBON. `DB::table()` never reaches the model layer,
       so nothing casts these -- and `Carbon::parse(null)` is "now", which would print today's date
       beside a row that has no date at all. Hence the explicit null, and the sentence rather than a
       dash: an empty cell in a support view is read as "nothing happened". */
    $when = function ($value) {
        if ($value === null || $value === '') {
            return __('Not recorded');
        }

        try {
            return \Illuminate\Support\Carbon::parse($value)->toDayDateTimeString();
        } catch (\Throwable $e) {
            return (string) $value;
        }
    };
@endphp

<div class="row mb-4" data-ss-support-access-console-slice="{{ $slice }}">
    <div class="col-12">
        <p class="ss-muted">
            {{ __(':what for :store, through the access that merchant agreed to. This page is read-only, and opening it has been recorded on their own screen.', [
                'what' => $sliceLabel,
                'store' => $storeName ?? __('Store :id', ['id' => $grant->store_id]),
            ]) }}
        </p>

        <p class="ss-muted">
            {{ $truncated
                ? __('Showing the newest :shown of :total. This is a look at the store, not an export of it.', ['shown' => $rowLimit, 'total' => $total])
                : __('Showing all :total.', ['total' => $total]) }}
        </p>

        <p class="ss-muted">
            {{ __('This access runs out on :date.', [
                'date' => $grant->expires_at ? $grant->expires_at->toDayDateTimeString() : __('a time that was not recorded'),
            ]) }}
        </p>

        <a class="ss-btn ss-btn--secondary" href="{{ route('platform.support_access_console.index') }}">
            {{ __('Back to the support console') }}
        </a>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <div class="ss-card">
            <div class="ss-card__body ss-card__body--flush">
                @if (count($rows) === 0)
                    <x-ss.empty
                        icon="inbox"
                        :title="__('Nothing to show')"
                        :body="__('This store has no rows of this kind. That is what the store holds, not a limit of your access.')" />
                @else
                    <div class="ss-table-wrap">
                        @if ($slice === \App\Support\SupportAccess\SupportAccessConsole::SLICE_ORDERS)
                            <table class="table ss-table ss-table--stack mb-0">
                                <caption class="ss-visually-hidden">
                                    {{ __('This store\'s orders, newest first, with how each was paid for and where it has got to. Shoppers are not named here.') }}
                                </caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Order') }}</th>
                                        <th scope="col">{{ __('When') }}</th>
                                        <th scope="col">{{ __('Paid by') }}</th>
                                        <th scope="col">{{ __('Payment') }}</th>
                                        <th scope="col">{{ __('Where it has got to') }}</th>
                                        <th scope="col">{{ __('Total') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr>
                                            <th scope="row" dir="ltr">{{ $row->product_order_id ?: $row->id }}</th>
                                            <td>{{ $when($row->order_date ?? $row->created_at) }}</td>
                                            <td>{{ $row->payment_type ?: __('Not recorded') }}</td>
                                            <td>{{ $row->payment_status ?: __('Not recorded') }}</td>
                                            <td>{{ $row->delivered_status ?: __('Not recorded') }}</td>
                                            <td dir="ltr">
                                                {{ trim(($row->currency_symbol ?: '') . ' ' . number_format((float) $row->final_price, 2)) }}
                                                @if ($row->currency_code)
                                                    <span class="ss-muted">{{ $row->currency_code }}</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @elseif ($slice === \App\Support\SupportAccess\SupportAccessConsole::SLICE_CATALOGUE)
                            <table class="table ss-table ss-table--stack mb-0">
                                <caption class="ss-visually-hidden">
                                    {{ __('This store\'s products, newest first, with their prices and what stock they have. Prices are in the store\'s own currency.') }}
                                </caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Product') }}</th>
                                        <th scope="col">{{ __('Price') }}</th>
                                        <th scope="col">{{ __('Sale price') }}</th>
                                        <th scope="col">{{ __('In stock') }}</th>
                                        <th scope="col">{{ __('Stock state') }}</th>
                                        <th scope="col">{{ __('Published') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr>
                                            <th scope="row">{{ $row->name }}</th>
                                            <td dir="ltr">{{ number_format((float) $row->price, 2) }}</td>
                                            <td dir="ltr">
                                                {{ $row->sale_price === null || $row->sale_price === ''
                                                    ? __('None')
                                                    : number_format((float) $row->sale_price, 2) }}
                                            </td>
                                            <td dir="ltr">{{ (int) $row->product_stock }}</td>
                                            <td>{{ $row->stock_status ?: __('Not recorded') }}</td>
                                            <td>{{ (int) $row->status === 1 ? __('Yes') : __('No') }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @else
                            <table class="table ss-table ss-table--stack mb-0">
                                <caption class="ss-visually-hidden">
                                    {{ __('The shoppers registered with this store, newest first, with how to reach them.') }}
                                </caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Name') }}</th>
                                        <th scope="col">{{ __('Email') }}</th>
                                        <th scope="col">{{ __('Mobile') }}</th>
                                        <th scope="col">{{ __('Active') }}</th>
                                        <th scope="col">{{ __('Registered') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr>
                                            <th scope="row">
                                                {{ trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? '')) ?: __('No name recorded') }}
                                            </th>
                                            <td dir="ltr">{{ $row->email ?: __('Not recorded') }}</td>
                                            <td dir="ltr">{{ $row->mobile ?: __('Not recorded') }}</td>
                                            <td>{{ (int) $row->status === 1 ? __('Yes') : __('No') }}</td>
                                            <td>{{ $when($row->created_at) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @endif
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
