{{--
    `ORD-009` — «يحتاج متابعة»: WHICH ORDERS ARE WAITING ON ME, AND WHY.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape: `layouts/app.blade.php` is the
    WorkDo layout and contains zero `$slot` references, so a view in that shape renders perfect
    chrome, HTTP 200 and an EMPTY content area. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on
    it because the failure is otherwise invisible.

    WHAT A MERCHANT HAD INSTEAD: three badge counts on the order list
    (`OrderController::orderAttentionCounts()`), with no reason attached to any row.

    ---------------------------------------------------------------------------------------------
    GROUPED BY REASON, NOT FILTERED TO ONE.

    An order can be waiting for more than one thing — a partially-paid order whose payment record
    says `paid` is both `PARTIALLY_PAID` and `PAYMENT_CONTRADICTS` — so it appears under every
    reason that applies. Collapsing to the first would hide the contradiction behind the ordinary
    case, and the contradiction is the one with money on the other side of it.

    The group order is `OrderFollowUp::REASONS`, read from the class rather than written here, so
    the screen's urgency order and the engine's answer cannot disagree.

    ---------------------------------------------------------------------------------------------
    NO AGE THRESHOLD, AND THE SCREEN SAYS SO.

    "Pending for more than three days" is the obvious implementation and it is an invented business
    rule — a merchant selling made-to-order furniture and one selling sandwiches do not share it,
    and `CLAUDE.md` §2 reserves business rules to the owner. So every row carries its AGE, the list
    is oldest first, and the sentence below states that nothing is hidden by age. The merchant reads
    the age and decides. `OrderFollowUp`'s docblock carries the whole argument.

    ---------------------------------------------------------------------------------------------
    NOTHING ON THIS SCREEN WRITES ANYTHING. Every row links to the order, where the existing
    controls live — a second set of status buttons here would be a second definition of which
    transitions are permitted, and `FulfilmentStateMachine` is the one that exists.

    `ss-num` on every figure and every date so it stays left-to-right on an Arabic page. No
    physical-direction utility anywhere below: the panel must mirror under `dir="rtl"`, and an
    `ms-`/`me-` pair chosen for English is wrong in Arabic only — the direction nobody checks first.

    TEST SEAMS: `data-ss-followup-group="<reason>"` on each group and
    `data-ss-followup-order="<id>-<reason>"` on each row. A page with several groups and the same
    order ids repeated across them has no other way to assert *"this order appears under THAT
    reason"* — an assertion on a bare order number is satisfied by any group.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Needs follow-up') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Needs follow-up') }}</li>
@endsection

@section('content')
<div class="row mb-4">
    <div class="col-12">
        <p class="ss-muted">
            {{ __('Orders that are waiting on you, and what each one is waiting for. Oldest first.') }}
        </p>
        <p class="ss-stat__hint">
            {{ __('Nothing here is hidden because of how old it is — every order that is waiting is listed, with its age, so you can decide what counts as late for your shop.') }}
        </p>
    </div>
</div>

@php
    /* Which reasons actually have a row on this page. Read from `$counts`, which the controller
       built from the engine's own answers, so a reason with no rows is not drawn as an empty
       table. */
    $ssGroupsWithRows = array_filter(
        \App\Support\Orders\OrderFollowUp::REASONS,
        static fn (string $reason) => ($counts[$reason] ?? 0) > 0
    );
@endphp

@if (empty($ssGroupsWithRows))
    <div class="row">
        <div class="col-12">
            <x-ss.empty
                :title="__('Nothing needs following up')"
                :message="__('No order in this store is waiting for a decision, a confirmation or the rest of a payment.')" />
        </div>
    </div>
@else
    @foreach ($ssGroupsWithRows as $ssReason)
        <div class="row mb-4">
            <div class="col-12">
                <x-ss.card :title="\App\Support\Orders\OrderFollowUp::label($ssReason)">
                    <div data-ss-followup-group="{{ $ssReason }}">
                        <p class="ss-stat__hint mb-3">
                            {{ \App\Support\Orders\OrderFollowUp::guidance($ssReason) }}
                        </p>

                        <div class="table-responsive">
                            <table class="table ss-table">
                                <caption class="ss-visually-hidden">
                                    {{ \App\Support\Orders\OrderFollowUp::label($ssReason) }}
                                </caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Order') }}</th>
                                        <th scope="col">{{ __('Placed') }}</th>
                                        <th scope="col">{{ __('Waiting') }}</th>
                                        <th scope="col">{{ __('Also waiting for') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($orders as $ssOrder)
                                        @php
                                            $ssRowReasons = $reasons[$ssOrder->id] ?? [];
                                        @endphp

                                        @if (in_array($ssReason, $ssRowReasons, true))
                                            <tr data-ss-followup-order="{{ $ssOrder->id }}-{{ $ssReason }}">
                                                <th scope="row">
                                                    {{--
                                                        `order-view/{id}` takes a `Crypt::encrypt`ed
                                                        id, which is the form every other link to
                                                        this screen uses. NOT an authorization
                                                        control -- `APP_KEY` is in git history, so an
                                                        encrypted id in a URL is forgeable and
                                                        `OrderDocumentAccessGuard` is what decides
                                                        the row. It is used here because it is the
                                                        shape the route expects.
                                                    --}}
                                                    <a class="ss-link"
                                                       href="{{ route('order.view', \Illuminate\Support\Facades\Crypt::encrypt($ssOrder->id)) }}">
                                                        <span class="ss-num">{{ $ssOrder->product_order_id ?: $ssOrder->id }}</span>
                                                    </a>
                                                </th>

                                                <td>
                                                    @if (!empty($ssOrder->order_date))
                                                        <span class="ss-num">{{ \Illuminate\Support\Carbon::parse($ssOrder->order_date)->toDateString() }}</span>
                                                    @else
                                                        {{-- NOT guessed from `created_at`. The column
                                                             is nullable and an absent order date is an
                                                             absence, not a date -- naming one would be
                                                             the fabrication `Order::orderSourceLabel()`
                                                             refuses for a NULL source. --}}
                                                        <span class="ss-muted">{{ __('Not recorded') }}</span>
                                                    @endif
                                                </td>

                                                <td>
                                                    @if (!empty($ssOrder->order_date))
                                                        <span class="ss-num">{{ \Illuminate\Support\Carbon::parse($ssOrder->order_date)->diffForHumans(['parts' => 1]) }}</span>
                                                    @else
                                                        <span class="ss-muted">—</span>
                                                    @endif
                                                </td>

                                                <td>
                                                    @php
                                                        $ssOthers = array_values(array_diff($ssRowReasons, [$ssReason]));
                                                    @endphp

                                                    @if (empty($ssOthers))
                                                        <span class="ss-muted">—</span>
                                                    @else
                                                        {{-- Named, not counted: "1 other reason" tells
                                                             a merchant there is something and not what,
                                                             so they have to open the order to find out
                                                             -- which defeats the point of a centre. --}}
                                                        @foreach ($ssOthers as $ssOther)
                                                            <x-ss.status-badge tone="warning"
                                                                :label="\App\Support\Orders\OrderFollowUp::label($ssOther)" />
                                                        @endforeach
                                                    @endif
                                                </td>
                                            </tr>
                                        @endif
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </x-ss.card>
            </div>
        </div>
    @endforeach

    <div class="row">
        <div class="col-12">
            {{-- ONE PAGINATOR FOR THE WHOLE SCREEN, and it is worth saying why rather than leaving
                 a reader to wonder: the groups are views of ONE page of candidate orders, so an
                 order on page 2 is on page 2 of every group. Paginating each group separately would
                 need one query per reason and would let the same order appear on different pages
                 under different reasons. --}}
            {{ $orders->links('layouts.global-pagination') }}
        </div>
    </div>
@endif
@endsection
