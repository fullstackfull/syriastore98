{{-- SAAS-001 «الفواتير» — ONE SUBSCRIPTION INVOICE.

     WHAT THIS REPLACES: `resources/views/plans/receipt.blade.php`, a one-cell DataTable fragment
     that emitted the GATEWAY's hosted receipt for Stripe, the MERCHANT's own uploaded bank slip for
     a transfer, prose for a manual or free-coupon purchase, and a literal `-` for every other
     gateway. The requirement's own row recorded that as *"NOT delivered"*: no number series, no
     issuer identity, no tax treatment, no line items.

     EVERY FIELD IS READ FROM THE STORED ROW AND NOTHING IS RECOMPUTED HERE. `plan_invoices` holds
     snapshots on purpose — the plan can be renamed, re-priced or deleted and the platform's own name
     can change, and an invoice issued in March must still say what it said in March. A view that
     joined `plans` to show "the current price" would undo the whole point of the table.

     NO TAX RATE IS RENDERED, BECAUSE NONE IS RECORDED. `tax_note` is a sentence stored at issue.
     Printing a computed rate on a document a merchant may file with an authority would be
     fabricating a legal fact; the platform records no tax registration for its own sales.

     NO FIGURE IS ADDED ACROSS CURRENCIES AND THE CODE IS PRINTED BESIDE EVERY AMOUNT, which is the
     rule `SAAS-007` established for the platform revenue screen and which applies at least as
     strongly to a document.

     `@extends('layouts.app')`, not the `<x-app-layout>` slot shape — see
     `tests/Unit/Ui/SlotLayoutViewsRenderTest`. The print control is a browser print and not a PDF
     renderer: this project ships no PDF library for merchant documents, and a stylesheet that
     prints is a real capability where a fabricated download link is not. --}}
@extends('layouts.app')

@section('page-title', __('Invoice :number', ['number' => $invoice['number']]))

{{-- THE LAYOUT'S HEADER, for the reason given in `subscription/index.blade.php`: setting the
     section AND rendering `<x-ss.page-header>` prints the title twice. --}}
@section('page-subtitle', __('A subscription payment you made to the platform.'))

@section('action-button')
    {{--
        THE SAME UTILITY AS `subscription/index.blade.php`'s footer, which measured 4.08:1 light and
        3.36:1 dark on 2026-12-06. Converted with it rather than left for a later pass: the two
        screens are one journey, and a merchant who reaches an invoice got here through the control
        that was fixed above.

        NOT re-measured on this screen, and that is stated rather than implied: reaching it needs an
        issued `plan_invoices` row, and the operator-side read deliberately passes
        `$issueMissing = false` so no instrument creates one as a side effect of looking. The
        conversion is safe in both directions -- `.ss-btn--secondary` measured 16.88:1 / 11.81:1 on
        this chrome -- so it is applied, while the MEASUREMENT for this surface stays owed.
    --}}
    <button type="button" class="btn ss-btn ss-btn--secondary" onclick="window.print()">{{ __('Print') }}</button>
    <a class="btn ss-btn ss-btn--secondary" href="{{ route('subscription.index') }}">{{ __('Back to subscription') }}</a>
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('subscription.index') }}">{{ __('Subscription') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ $invoice['number'] }}</li>
@endsection

@section('content')

    <div class="row">
        <div class="col-xl-8">
            <x-ss.card>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <h2 class="ss-card__title">{{ __('From') }}</h2>
                        <p class="mb-0">{{ $invoice['issuer_name'] }}</p>
                        @if ($invoice['issuer_detail'])
                            <p class="ss-page-header__subtitle mb-0">{{ $invoice['issuer_detail'] }}</p>
                        @endif
                    </div>
                    <div class="col-md-6 mb-3">
                        <h2 class="ss-card__title">{{ __('To') }}</h2>
                        <p class="mb-0">{{ $invoice['merchant_name'] ?: __('Not available') }}</p>
                        @if ($invoice['merchant_email'])
                            <p class="ss-page-header__subtitle mb-0">{{ $invoice['merchant_email'] }}</p>
                        @endif
                    </div>
                </div>

                <dl class="ss-deflist mb-0">
                    <dt class="ss-deflist__key">{{ __('Invoice number') }}</dt>
                    <dd class="ss-deflist__val"><span class="ss-num">{{ $invoice['number'] }}</span></dd>

                    <dt class="ss-deflist__key">{{ __('Issued') }}</dt>
                    <dd class="ss-deflist__val">
                        <span class="ss-num">{{ \Illuminate\Support\Str::before((string) $invoice['issued_at'], ' ') }}</span>
                    </dd>

                    <dt class="ss-deflist__key">{{ __('Payment method') }}</dt>
                    <dd class="ss-deflist__val">{{ $invoice['payment_type'] ?: __('Not available') }}</dd>

                    <dt class="ss-deflist__key">{{ __('Payment status') }}</dt>
                    <dd class="ss-deflist__val">
                        <x-ss.status-badge tone="success" :label="$invoice['payment_status'] ?: __('Not available')" />
                    </dd>
                </dl>
            </x-ss.card>

            <x-ss.card :title="__('What this invoice covers')" class="mt-3">
                <div class="ss-table-wrap">
                    <table class="table ss-table ss-table--stack mb-0">
                        <caption class="visually-hidden">
                            {{ __('The plan this payment bought, the period it covers and the amounts') }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Description') }}</th>
                                <th scope="col">{{ __('Period paid for') }}</th>
                                <th scope="col">{{ __('Amount') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <th scope="row" data-label="{{ __('Description') }}">
                                    {{ $invoice['plan_name'] }}
                                    @if ($invoice['plan_duration'])
                                        <span class="ss-page-header__subtitle d-block">
                                            @switch($invoice['plan_duration'])
                                                @case('Month') {{ __('One month') }} @break
                                                @case('Year') {{ __('One year') }} @break
                                                @case('Unlimited') {{ __('No fixed term') }} @break
                                                @default {{ $invoice['plan_duration'] }}
                                            @endswitch
                                        </span>
                                    @endif
                                </th>
                                <td data-label="{{ __('Period paid for') }}">
                                    @if ($invoice['period_start'] && $invoice['period_end'])
                                        <span class="ss-num">{{ $invoice['period_start'] }} — {{ $invoice['period_end'] }}</span>
                                    @elseif ($invoice['period_start'])
                                        <span class="ss-num">{{ $invoice['period_start'] }}</span>
                                        <span class="ss-page-header__subtitle d-block">{{ __('No fixed term') }}</span>
                                    @else
                                        {{ __('Not available') }}
                                    @endif
                                </td>
                                <td data-label="{{ __('Amount') }}">
                                    <span class="ss-num">{{ number_format((float) $invoice['gross_amount'], 2) }}</span>
                                    <span>{{ $invoice['currency_code'] }}</span>
                                </td>
                            </tr>
                        </tbody>
                        <tfoot>
                            @if ((float) $invoice['discount_amount'] > 0)
                                <tr>
                                    <th scope="row" colspan="2" data-label="{{ __('Description') }}">
                                        {{ __('Discount') }}
                                        @if ($invoice['coupon_code'])
                                            <span class="ss-page-header__subtitle d-block">
                                                {{ __('Coupon :code', ['code' => $invoice['coupon_code']]) }}
                                            </span>
                                        @endif
                                    </th>
                                    <td data-label="{{ __('Amount') }}">
                                        <span class="ss-num">-{{ number_format((float) $invoice['discount_amount'], 2) }}</span>
                                        <span>{{ $invoice['currency_code'] }}</span>
                                    </td>
                                </tr>
                            @endif
                            <tr>
                                <th scope="row" colspan="2" data-label="{{ __('Description') }}">{{ __('Total paid') }}</th>
                                <td data-label="{{ __('Amount') }}">
                                    <span class="ss-num">{{ number_format((float) $invoice['net_amount'], 2) }}</span>
                                    <span>{{ $invoice['currency_code'] }}</span>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                {{-- THE TAX SENTENCE COMES FROM THE PRODUCER, which renders the platform's own
                     configured text verbatim when there is one and the translated default when
                     there is not. A stored default would be frozen in whichever language first
                     rendered the invoice -- measured, and the reason `tax_note` is nullable. --}}
                <p class="ss-page-header__subtitle mt-3 mb-0">
                    {{ \App\Support\Saas\SubscriptionInvoices::noteFor($invoice) }}
                </p>
            </x-ss.card>
        </div>
    </div>
@endsection
