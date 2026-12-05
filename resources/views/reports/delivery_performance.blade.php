{{-- SECTION 04-D, BULLET 10 — «تقارير أداء لشركات التوصيل من بيانات فعلية».

     "Delivery-company performance reports FROM ACTUAL DATA." Every figure on this screen is a
     count of the store's own order rows or a day count between two dates those rows really carry.

     THE MISSING METRIC IS NAMED ON THE SCREEN, NOT HIDDEN. The obvious carrier number is an
     ON-TIME RATE, and this database cannot produce one: `orders` carries six dates recording when
     things happened and none recording when anything was DUE. A screen that quietly left that out
     would read as a complete carrier report; a screen that approximated it would be the thing this
     requirement's own wording forbids. So the note below says it in the merchant's language, and
     `App\Support\Shipping\CarrierPerformance`'s docblock carries the measurement behind it.

     A TABLE AND NOT A CHART. Eight numbers per carrier, two of them averages over different sample
     sizes, is not one series — the sibling status report's docblock records what happened when an
     AREA chart was drawn over categorical data. The numbers are the content here, with a caption
     and `scope` on both axes, which is also what makes the screen readable aloud.

     NO MONEY COLUMN, deliberately: a per-carrier revenue or shipping-cost figure is pricing
     arithmetic and belongs to the owner's own decisions on `PRICE-*`.

     `@extends('layouts.app')`, not the `<x-app-layout>` slot shape: the WorkDo layouts contain zero
     `$slot` references, so the slot shape renders empty chrome at HTTP 200
     (`tests/Unit/Ui/SlotLayoutViewsRenderTest`). --}}
@extends('layouts.app')

@section('page-title')
    {{ __('Delivery Performance Report') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('reports.order_report') }}">{{ __('Order Report') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Delivery Performance Report') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{-- The same period control the other unfiltered report screens carry. `screen` and
         `savedPeriods` are left at their defaults on purpose: a SAVED period is a row of
         `ReportSavedPeriod::SCREENS` and carries its own `SavedViewPolicy` permission, which the
         handler's docblock explains is a separate mechanism rather than part of this screen. --}}
    <x-ss.analytics-period-filter
        :action="route('reports.delivery_performance')"
        :period-key="$periodKey"
        :period-options="$periodOptions"
        :period-from="$periodFrom"
        :period-to="$periodTo"
        :period-today="$periodToday"
        :period-clamped="$periodClamped" />

    <div class="row">
        <div class="col-12">
            <x-ss.card :title="__('Carrier performance')"
                :note="__('Each shipping method your orders were placed with, how those orders ended, and how long they took. Counts orders, not value.')">

                @if ($carrierRows === [])
                    <x-ss.empty icon="truck-delivery" :title="__('No orders to report on yet')"
                        :body="__('Once orders are placed with a shipping method, each carrier appears here with its own figures.')" />
                @else
                    <div class="ss-table-wrap">
                        <table class="table ss-table mb-0">
                            <caption class="visually-hidden">
                                {{ __('Carriers your orders were placed with, the number of orders each took, how those orders ended, and the average number of days each took to ship and to deliver, for :period', ['period' => $periodLabel]) }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Carrier') }}</th>
                                    <th scope="col">{{ __('Orders') }}</th>
                                    <th scope="col">{{ __('Delivered') }}</th>
                                    <th scope="col">{{ __('Cancelled') }}</th>
                                    <th scope="col">{{ __('Returned') }}</th>
                                    <th scope="col">{{ __('Delivered share') }}</th>
                                    <th scope="col">{{ __('Average days to ship') }}</th>
                                    <th scope="col">{{ __('Average days to deliver') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($carrierRows as $carrierRow)
                                    <tr>
                                        <th scope="row">
                                            {{-- THREE DIFFERENT FACTS, AND THE SCREEN SAYS WHICH.
                                                 A named method, an order placed with NO method
                                                 (`delivery_id` is 0 and every writer spells it
                                                 `?? 0`), and an id that does not name one of THIS
                                                 store's methods — which really happens, because
                                                 nothing validates the pair when the order is
                                                 written. The third is never resolved to a name,
                                                 since the only row it could name belongs to
                                                 another merchant. --}}
                                            @if ($carrierRow['name'] !== null)
                                                {{ $carrierRow['name'] }}
                                            @elseif ($carrierRow['carrier_id'] === \App\Support\Shipping\CarrierPerformance::NO_CARRIER)
                                                <span class="ss-muted">{{ __('No carrier recorded') }}</span>
                                            @else
                                                <span class="ss-muted">{{ __('Unknown carrier (:id)', ['id' => $carrierRow['carrier_id']]) }}</span>
                                            @endif
                                        </th>
                                        <td><span class="ss-num">{{ number_format($carrierRow['orders']) }}</span></td>
                                        <td><span class="ss-num">{{ number_format($carrierRow['delivered']) }}</span></td>
                                        <td><span class="ss-num">{{ number_format($carrierRow['cancelled']) }}</span></td>
                                        <td><span class="ss-num">{{ number_format($carrierRow['returned']) }}</span></td>
                                        <td>
                                            @if ($carrierRow['delivered_share'] === null)
                                                <span class="ss-muted">{{ __('Nothing delivered yet') }}</span>
                                            @else
                                                <span class="ss-num">{{ $carrierRow['delivered_share'] }}%</span>
                                            @endif
                                        </td>

                                        {{-- AN AVERAGE IS PRINTED WITH THE SAMPLE IT IS OVER.
                                             A cancelled order has no shipped date, so "4 days"
                                             over one order and over four hundred are different
                                             claims and the merchant cannot tell them apart
                                             without the count. An empty sample prints as words,
                                             never as 0 — a 0 in a "days to deliver" column reads
                                             as "same day", which is the opposite of what it
                                             means. --}}
                                        <td>
                                            @if ($carrierRow['avg_days_to_ship'] === null)
                                                <span class="ss-muted">{{ __('Not enough data') }}</span>
                                            @else
                                                <span class="ss-num">{{ $carrierRow['avg_days_to_ship'] }}</span>
                                                <span class="ss-field__hint">
                                                    {{ trans_choice('over :count order|over :count orders', $carrierRow['ship_sample'], ['count' => number_format($carrierRow['ship_sample'])]) }}
                                                </span>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($carrierRow['avg_days_to_deliver'] === null)
                                                <span class="ss-muted">{{ __('Not enough data') }}</span>
                                            @else
                                                <span class="ss-num">{{ $carrierRow['avg_days_to_deliver'] }}</span>
                                                <span class="ss-field__hint">
                                                    {{ trans_choice('over :count order|over :count orders', $carrierRow['delivery_sample'], ['count' => number_format($carrierRow['delivery_sample'])]) }}
                                                </span>
                                            @endif

                                            @if ($carrierRow['unusable_dates'] > 0)
                                                {{-- Shown only when it is non-zero, so a healthy
                                                     store carries no empty warning, but never
                                                     dropped: an order whose shipped or delivery
                                                     date is EARLIER than the order itself is
                                                     excluded from the averages above, and a
                                                     merchant who cannot see that would read the
                                                     sample as a bug. --}}
                                                <span class="ss-badge ss-badge--info">
                                                    {{ __('Orders with dates out of sequence, not in these averages: :count', ['count' => number_format($carrierRow['unusable_dates'])]) }}
                                                </span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <x-slot:footer>
                    <p class="ss-field__hint" style="margin:0">
                        {{ __('Total orders') }}:
                        <span class="ss-num">{{ number_format($carrierTotals['orders']) }}</span>
                        ·
                        {{ __('Carriers') }}:
                        <span class="ss-num">{{ number_format($carrierTotals['carriers']) }}</span>
                        ({{ $periodLabel }})
                    </p>

                    {{-- THE HONEST LIMIT, IN THE MERCHANT'S OWN LANGUAGE. Not a disclaimer: it is
                         the answer to the first question a merchant asks of a carrier report, and
                         saying nothing would leave them to assume one of these columns is it. --}}
                    <p class="ss-field__hint" style="margin:0">
                        {{ __('There is no on-time figure here because no expected delivery date is recorded against an order. These columns are the dates your orders really carry.') }}
                    </p>
                </x-slot:footer>
            </x-ss.card>
        </div>
    </div>
@endsection
