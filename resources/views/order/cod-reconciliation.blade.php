{{--
     `P04-COD-01` — «مطابقة التحصيل النقدي», THE CASH-ON-DELIVERY RECONCILIATION SCREEN.
     ============================================================================================

     `@extends('layouts.app')` AND NOT `<x-app-layout>`. `layouts/app.blade.php` is the WorkDo
     layout and contains ZERO `$slot` references, so a view in the component shape renders perfect
     chrome, HTTP 200 and an EMPTY content area — measured, in all four language/direction
     combinations, and `SlotLayoutViewsRenderTest` fails on the shape because the failure is
     otherwise invisible.

     EVERY FIGURE HERE IS `CodReconciliationReport`'s AND EVERY LABEL IS
     `CodCollectionState::label()`'s. This view computes no state, no total and no verdict. The one
     thing it decides is TONE, which is presentation: a parcel awaiting collection is not a fault
     (`neutral`), a recorded collection that cannot settle yet is something to look at (`warning`),
     and a non-zero variance is a finding (`danger`) — because the recorded cash no longer equals
     what the order says it is worth.

     `.ss-table` AND NOT `.dataTable`, for the reason `customer/loyalty-history.blade.php` records:
     `public/js/custom.js` builds a simpleDatatables instance on every `.dataTable` and paginates
     it to ten rows while discarding the handle, so a reconciliation table would silently show ten
     of N parcels with nothing to say it was truncated. On a cash screen that is the one failure
     mode that must not be available.

     BIDI: `<bdi>` ON EVERY NUMERIC RUN, never `dir="ltr"` on a block. The variance column is the
     worst case in this screen — in an RTL paragraph an unisolated `-12.00` can render with the
     minus at the wrong end, which INVERTS the finding: "the driver handed over 12 too little"
     becomes "12 too much". `customer/grid.blade.php` records why the attribute form is wrong: it
     flips the block's inherited `text-align: start`.

     EVERY STRING GOES THROUGH `__()` AND HAS AN ARABIC ENTRY. A missing entry returns the ENGLISH
     string, so the Arabic page renders perfectly, in the right direction, with English words in it
     — HTTP 200 and no log line. `CodReconciliationStringsAreTranslatedTest` is the census that
     catches it.

     THE EMPTY STATES ARE THREE DIFFERENT FACTS AND ARE WORDED AS THREE. "The mechanism is not
     available here", "this window holds no cash-on-delivery orders" and "there are too many orders
     to total" are not interchangeable, and a single "nothing to show" would state the first as the
     second — which on a money screen reads as "you are owed nothing".
--}}

@extends('layouts.app')

@section('page-title')
    {{ __('Cash collection reconciliation') }}
@endsection

@section('page-subtitle')
    {{ __('What your couriers and staff have collected, what has been settled to your wallet, and what is still outstanding.') }}
@endsection

@section('breadcrumb')
    {{-- The `<x-ss.breadcrumb>` component in `layouts/app.blade.php` supplies the Home crumb, so a
         screen declares only its own trail; a second Dashboard link here would duplicate Home, and
         Bootstrap's `breadcrumb-item` is refused by `BreadcrumbContractTest`. One leaf crumb, marked
         current, not a link. --}}
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Cash collection reconciliation') }}</li>
@endsection

@section('content')
    @php
        /*
         * Read defensively. This view is rendered by one controller which always supplies the whole
         * array, but a missing key must not 500 a screen a merchant reaches with `Manage Order`.
         */
        $ssAvailable = (bool) ($ssCod['available'] ?? false);
        $ssTruncated = (bool) ($ssCod['truncated'] ?? false);
        $ssRows = $ssCod['rows'] ?? [];
        $ssTotals = $ssCod['totals'] ?? [];
        $ssFrom = (string) ($ssCod['from'] ?? '');
        $ssTo = (string) ($ssCod['to'] ?? '');

        $ssWindow = __('From :from to :to', ['from' => $ssFrom, 'to' => $ssTo]);

        /* Money through the store's own formatter, so the symbol and the separators are the ones
           every other merchant screen uses. A bare `number_format` here would print a figure in a
           different convention from the order screen it is reconciling against. */
        $ssMoney = static fn ($value) => currency_format_with_sym($value, getCurrentStore());

        $ssBucketTones = [
            'awaiting' => 'neutral',
            'pending' => 'warning',
            'verified' => 'info',
            'settled' => 'success',
        ];
    @endphp

    {{-- The title and subtitle are rendered ONCE, by the layout's header, from `@section('page-title')`
         and `@section('page-subtitle')` above. A `<x-ss.page-header>` here as well would print the h1
         twice — `MerchantPageHeadingOutlineTest` refuses a view that both sets `page-title` and renders
         the component. --}}
    @if (! $ssAvailable)
        {{--
             THE HONEST UNAVAILABLE STATE. `cod_collection_events` is migrated in development and
             testing only, under the owner's decision 3 of 2026-12-05, so on an environment without
             it `CodSettlementRule::mechanismIsAvailable()` is false and no collection can be
             recorded at all. An empty table here would read as "nothing has been collected", which
             is a different and false statement about money.
        --}}
        <div class="alert alert-info" role="status">
            {{ __('Cash collection recording is not switched on for this installation, so there are no collection records to reconcile yet.') }}
        </div>
    @else
        <form method="GET" action="{{ route('cod.reconciliation') }}" class="mb-4">
            <div class="row g-3 align-items-end">
                <div class="col-sm-4 col-md-3">
                    <label class="form-label" for="ss-cod-from">{{ __('From') }}</label>
                    <input type="date" class="form-control" id="ss-cod-from" name="from" value="{{ $ssFrom }}">
                </div>
                <div class="col-sm-4 col-md-3">
                    <label class="form-label" for="ss-cod-to">{{ __('To') }}</label>
                    <input type="date" class="form-control" id="ss-cod-to" name="to" value="{{ $ssTo }}">
                </div>
                <div class="col-sm-4 col-md-3">
                    <button type="submit" class="btn btn-primary">{{ __('Show this period') }}</button>
                </div>
            </div>
        </form>

        @if ($ssTruncated)
            {{--
                 NOT A TOTAL. The report refuses to add up more than its cap, because a partial sum
                 on a cash reconciliation is the one output it must never produce quietly. The
                 merchant is told what to do rather than shown a smaller number.
            --}}
            <div class="alert alert-warning" role="alert">
                {{ __('This period holds too many cash-on-delivery orders to total accurately. Choose a shorter period.') }}
            </div>
        @else
            <x-ss.stats :label="__('Cash collection summary')">
                <x-ss.stat :label="__('Cash-on-delivery orders')"
                           :value="(int) ($ssTotals['orders'] ?? 0)"
                           :period="$ssWindow"
                           :hint="__('Orders placed in this period whose payment method is cash on delivery. This is a count of orders, not an amount.')" />

                <x-ss.stat :label="__('Still to collect')"
                           :value="$ssMoney($ssTotals['awaiting_amount'] ?? 0)"
                           :period="$ssWindow"
                           :hint="__('The order totals of parcels with no recorded collection. This money is not yours yet.')" />

                <x-ss.stat :label="__('Collected, awaiting settlement')"
                           :value="$ssMoney(($ssTotals['verified_amount'] ?? 0) + ($ssTotals['pending_amount'] ?? 0))"
                           :period="$ssWindow"
                           :hint="__('Cash that has been recorded as collected but has not yet been settled to your wallet.')" />

                <x-ss.stat :label="__('Settled')"
                           :value="$ssMoney($ssTotals['settled_amount'] ?? 0)"
                           :period="$ssWindow"
                           :hint="__('Collected and credited to your wallet. This is the only figure here that has reached your balance.')" />

                <x-ss.stat :label="__('Cash recorded')"
                           :value="$ssMoney($ssTotals['recorded_amount'] ?? 0)"
                           :period="$ssWindow"
                           :hint="__('The sum of the amounts written on the collection records themselves.')" />

                <x-ss.stat :label="__('Difference to reconcile')"
                           :value="$ssMoney($ssTotals['variance_amount'] ?? 0)"
                           :period="$ssWindow"
                           :hint="__('Recorded cash less what those same orders are worth today. Anything other than zero means an order changed after its cash was recorded — a return or a refund — and needs checking before you bank the money.')" />
            </x-ss.stats>

            @if (empty($ssRows))
                <x-ss.empty
                    icon="inbox"
                    :title="__('No cash-on-delivery orders in this period')"
                    :body="__('Change the dates above to look at another period. Orders paid by card or bank transfer are not shown here, because there is no cash to collect for them.')" />
            @else
                <x-ss.card :title="__('Every cash-on-delivery order in this period')">
                    <div class="table-responsive">
                        <table class="table ss-table">
                            <caption class="visually-hidden">
                                {{ __('Every cash-on-delivery order in this period, with its collection record and what is still outstanding') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Order') }}</th>
                                    <th scope="col">{{ __('Date') }}</th>
                                    <th scope="col">{{ __('Collection state') }}</th>
                                    <th scope="col">{{ __('Collected by') }}</th>
                                    <th scope="col" class="ss-table__num">{{ __('Order total') }}</th>
                                    <th scope="col" class="ss-table__num">{{ __('Cash recorded') }}</th>
                                    <th scope="col" class="ss-table__num">{{ __('Difference') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($ssRows as $ssRow)
                                    <tr>
                                        <th scope="row">
                                            <a href="{{ route('order.view', \Illuminate\Support\Facades\Crypt::encrypt($ssRow['order_id'])) }}">
                                                <bdi>{{ $ssRow['reference'] !== '' ? $ssRow['reference'] : $ssRow['order_id'] }}</bdi>
                                            </a>
                                        </th>
                                        <td>
                                            <bdi>{{ \App\Models\Utility::dateFormat($ssRow['order_date']) }}</bdi>
                                        </td>
                                        <td>
                                            <x-ss.status-badge
                                                :tone="$ssBucketTones[$ssRow['bucket']] ?? 'neutral'"
                                                :label="$ssRow['state_label']" />

                                            @if (! empty($ssRow['pending_reason']))
                                                {{--
                                                     THE REASON, SHOWN. A badge saying "awaiting
                                                     confirmation" with no reason leaves a merchant
                                                     with nothing to act on, and the rule already
                                                     produced one.
                                                --}}
                                                <span class="d-block ss-muted">{{ $ssRow['pending_reason'] }}</span>
                                            @endif
                                        </td>
                                        <td>
                                            @if (empty($ssRow['collector_label']))
                                                <span class="ss-muted">{{ __('Nobody yet') }}</span>
                                            @else
                                                {{ $ssRow['collector_label'] }}

                                                @if ($ssRow['attribution'] === \App\Support\Orders\CodCollectionState::ATTRIBUTION_REPORTED)
                                                    {{--
                                                         `J270`: a collector type the recorder TYPED
                                                         is a claim, and one derived from who was
                                                         signed in is confirmed. The difference is
                                                         the whole of that ruling and a merchant
                                                         reconciling cash needs to see it.
                                                    --}}
                                                    <span class="d-block ss-muted">{{ __('As reported by whoever recorded it') }}</span>
                                                @endif

                                                @if (! empty($ssRow['collected_at']))
                                                    <span class="d-block ss-muted">
                                                        <bdi>{{ \App\Models\Utility::dateFormat($ssRow['collected_at']) }}</bdi>
                                                    </span>
                                                @endif
                                            @endif
                                        </td>
                                        <td class="ss-table__num"><bdi>{{ $ssMoney($ssRow['owed']) }}</bdi></td>
                                        <td class="ss-table__num">
                                            @if ($ssRow['recorded'] === null)
                                                <span class="ss-muted">{{ __('Nothing recorded') }}</span>
                                            @else
                                                <bdi>{{ $ssMoney($ssRow['recorded']) }}</bdi>
                                            @endif
                                        </td>
                                        <td class="ss-table__num">
                                            @if ($ssRow['variance'] === null)
                                                <span class="ss-muted">&mdash;</span>
                                            @elseif (abs((float) $ssRow['variance']) < 0.005)
                                                <bdi>{{ $ssMoney(0) }}</bdi>
                                            @else
                                                <x-ss.status-badge tone="danger" :label="$ssMoney($ssRow['variance'])" />
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </x-ss.card>
            @endif
        @endif
    @endif
@endsection
