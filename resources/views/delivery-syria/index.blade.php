@extends('layouts.app')

@section('page-title', __('Delivery Syria'))

@section('breadcrumb')

    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Delivery Syria') }}
    </li>
@endsection

@section('content')
    <div class="row">

        {{-- Wallet --}}
        <div class="col-12">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0">{{ __('Wallet') }}</h5>
                </div>

                <div class="card-body">
                    @php
                        $balances = $wallet['balances_by_currency'] ?? [];
                        $walletDetails = $wallet['details'] ?? [];
                    @endphp

                    @if (!empty($balances))
                        <div class="row">
                            @foreach ($balances as $currency => $balance)
                                <div class="col-md-4 col-sm-6 mb-3">
                                    <div class="border rounded p-3 h-100">
                                        <div class="text-muted">
                                            {{ __('Available Balance') }}
                                        </div>

                                        <div class="fs-4 fw-bold">
                                            {{ $balance }} {{ $currency }}
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @else
                        {{-- P02-I3 residual. A PANEL IS A LIST FOR THIS PURPOSE: the requirement is
                             "every list AND PANEL has an empty state saying what to do next", and
                             this one said only that there was nothing. Nine of this screen's 28
                             translation keys were missing from `ar.json` -- including this
                             sentence, both tab labels and five of the parcels table's headers --
                             because `ArabicUiCoverageTest::SURFACES` did not glob this directory.
                             The list is widened in the same change. --}}
                        <x-ss.empty
                            :title="__('No wallet balance is available.')"
                            :body="__('A balance appears here once Delivery Syria has settled a collected-on-delivery payment to your account.')"
                            icon="wallet" />
                    @endif

                    @if (!empty($walletDetails))
                        <div class="table-responsive mt-3">
                            {{-- P2.5-TBL-RESIDUAL: see the note on the second table below. `table-bordered` is
                                 dropped: the design system rules the rows instead of boxing
                                 every cell, and a full grid of borders fights the stacked
                                 card this table becomes on a phone. --}}
                            <table class="table ss-table ss-table--stack">
                                <thead>
                                    <tr>
                                        <th>{{ __('Type') }}</th>
                                        <th>{{ __('Currency') }}</th>
                                        <th>{{ __('Balance') }}</th>
                                    </tr>
                                </thead>

                                <tbody>
                                    @foreach ($walletDetails as $detail)
                                        <tr>
                                            <td>
                                                {{ ucfirst($detail['type'] ?? '-') }}
                                            </td>

                                            <td>
                                                {{ $detail['currency'] ?? '-' }}
                                            </td>

                                            <td>
                                                {{ $detail['balance'] ?? '0.00' }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        {{-- Parcels --}}
        <div class="col-12">
            <div class="card">
                <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h5 class="mb-0">{{ __('Parcels') }}</h5>

                    <div class="btn-group">
                        <a
                            href="{{ route('delivery-syria.index', ['visible' => 0]) }}"
                            class="btn btn-sm {{ $visible === 0 ? 'btn-primary' : 'btn-outline-primary' }}"
                        >
                            {{ __('Awaiting Transfer') }}
                        </a>

                        <a
                            href="{{ route('delivery-syria.index', ['visible' => 1]) }}"
                            class="btn btn-sm {{ $visible === 1 ? 'btn-primary' : 'btn-outline-primary' }}"
                        >
                            {{ __('Transferred') }}
                        </a>
                    </div>
                </div>

                <div class="card-body">
                    @if (!empty($errorMessage))
                        <div class="alert alert-danger">
                            {{ $errorMessage }}
                        </div>
                    @endif

                    <div class="table-responsive">
                        {{-- P2.5-TBL-RESIDUAL: static markup no library initialises, so the vehicle is the design
                     system's own `.ss-table` (mirrors with `text-align: start`, dark-safe row
                     rule, sentence-case header) plus `.ss-table--stack`, which turns each row
                     into one labelled block below 768px and is what observeStackedTables()
                     selects to state the ARIA roles `display: block` would otherwise destroy. --}}
                        <table class="table ss-table ss-table--stack align-middle">
                            <thead>
                                <tr>
                                    <th>{{ __('Tracking ID') }}</th>
                                    <th>{{ __('Invoice') }}</th>
                                    <th>{{ __('Customer') }}</th>
                                    <th>{{ __('Phone') }}</th>
                                    <th>{{ __('Address') }}</th>
                                    <th>{{ __('Weight') }}</th>
           
                                    <th>{{ __('Company') }}</th>
                                    <th>{{ __('Delivery Charge') }}</th>
                                    <th>{{ __('COD') }}</th>
                                    <th>{{ __('Status') }}</th>
                                    <th>{{ __('Created At') }}</th>
                                </tr>
                            </thead>

                            <tbody>
                                @forelse ($parcels as $parcel)
                                    <tr>
                                        <td>
                                            <strong>
                                                {{ $parcel['tracking_id'] ?? '-' }}
                                            </strong>
                                        </td>

                                        <td>
                                            {{ $parcel['invoice_no'] ?? '-' }}
                                        </td>

                                        <td>
                                            {{ $parcel['customer_name'] ?? '-' }}
                                        </td>

                                        <td>
                                            {{ $parcel['customer_phone'] ?? '-' }}
                                        </td>

                                        <td style="min-width: 220px;">
                                            {{ $parcel['customer_address'] ?? '-' }}
                                        </td>

                                        <td>
                                            {{ $parcel['weight'] ?? '-' }}
                                        </td>

                            

                                        <td>
                                            {{ $parcel['company_name'] ?? '-' }}
                                        </td>

                                        <td>
                                            {{ $parcel['delivery_charge'] ?? '0.00' }}
                                        </td>

                                        <td>
                                            {{ $parcel['cod_amount'] ?? '0.00' }}
                                        </td>

                                        <td>
                                            <span class="badge bg-info">
                                                {{ $parcel['statusName'] ?? __('Unknown') }}
                                            </span>
                                        </td>

                                        <td>
                                            {{ $parcel['created_at'] ?? '-' }}
                                        </td>
                                    </tr>
                                @empty
                                    {{-- P02-I3 residual: the sentence said there were no parcels
                                         and not how one gets here. Both strings were also absent
                                         from `ar.json` -- see the panel above. --}}
                                    <tr>
                                        <td colspan="12">
                                            <x-ss.empty
                                                :title="__('No parcels found.')"
                                                :body="__('A parcel appears here once an order is handed to Delivery Syria. Use the two tabs above to switch between parcels awaiting transfer and those already transferred.')"
                                                icon="package" />
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    {{-- Pagination --}}
                    @if (!empty($meta) && ($meta['last_page'] ?? 1) > 1)
                        <div class="d-flex flex-wrap justify-content-between align-items-center mt-3">
                            <div class="text-muted">
                                {{ __('Page') }}
                                {{ $meta['current_page'] ?? 1 }}
                                {{ __('of') }}
                                {{ $meta['last_page'] ?? 1 }}

                                —
                                {{ $meta['total'] ?? 0 }}
                                {{ __('parcels') }}
                            </div>

                            <div class="btn-group">
                                @if (($meta['current_page'] ?? 1) > 1)
                                    <a
                                        href="{{ route('delivery-syria.index', [
                                            'visible' => $visible,
                                            'page' => ($meta['current_page'] ?? 1) - 1,
                                        ]) }}"
                                        class="btn btn-outline-primary btn-sm"
                                    >
                                        {{ __('Previous') }}
                                    </a>
                                @endif

                                @if (($meta['current_page'] ?? 1) < ($meta['last_page'] ?? 1))
                                    <a
                                        href="{{ route('delivery-syria.index', [
                                            'visible' => $visible,
                                            'page' => ($meta['current_page'] ?? 1) + 1,
                                        ]) }}"
                                        class="btn btn-outline-primary btn-sm"
                                    >
                                        {{ __('Next') }}
                                    </a>
                                @endif
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection