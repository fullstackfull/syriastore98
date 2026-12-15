{{--
    `INV-008` — THE DISPATCH QUEUE: EVERY PARCEL OF THIS STORE, ACROSS ORDERS.

    The plan's §04-B clause is «توزيع التنفيذ على عدة مستودعات وشحنات جزئية» and §04-D repeats it as
    «شحنات جزئية ومستودعات متعددة». The owner's ruling of 2026-12-05 asked for *"the intended
    merchant-facing workflow"*, and `INV-008` delivered the half a merchant does WITH AN ORDER OPEN:
    record a parcel, move its state, see what remains. This screen is the other half, which had no
    surface at all — *which of my parcels are waiting to go out, and which are in transit* — a
    question that belongs to no single order and therefore had no home on the order detail page.

    THE REPOSITORY HAD ALREADY NAMED THIS READER AND THEN NOT BUILT IT. The shipment table's own
    migration declares `index(['store_id', 'state'])` with the comment *"THE DISPATCH BOARD'S QUERY —
    what is in draft or in transit in this store — which the merchant list screen pages."* Measured
    before this slice: `OrderShipments` held exactly one `where('state', …)`, inside its conditional
    UPDATE, so nothing paged that index.

    NOTHING HERE DECIDES ANYTHING. Every row comes from `OrderShipments::queueFor()`, every control
    is drawn from `$row->targets`, which is `ShipmentState::targetsFrom()` asked per parcel, and
    every form posts to `order.shipment.state` — the door that already existed, with the order id and
    the shipment id as route segments and `OrderPolicy::updateStatus` checked inside it. So this page
    cannot offer a move the door declines, which is the `P4-F033` defect found on the order screen:
    five hand-written lists of status integers, four of whose controls could only ever answer with a
    refusal.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references — it `@yield`s — so a view in the
    component shape renders perfect chrome, HTTP 200 and an EMPTY content area, measured in all four
    language/theme combinations. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on that shape
    because the failure is otherwise invisible.

    NOT TAILWIND. The merchant admin is Blade plus the vendored Bootstrap 5 WorkDo theme plus
    `public/css/store-syria-ds.css`; `@vite` appears in zero views and there is no build, so a
    utility class written here would simply not paint.

    NO PHYSICAL DIRECTION ANYWHERE IN THIS FILE. Only Bootstrap 5's logical utilities — `ms-*`,
    `me-*`, `text-start`, `text-end` — which flip with the layout's `dir`; their physical
    predecessors (`ml-*`, `text-left`, `float: right`) do not, and a screen that names one is correct
    in English and wrong in Arabic. `Inv008DispatchQueueScreenTest` asserts the absence over the
    COMMENT-STRIPPED source, because CLAUDE.md records eleven times a census was satisfied or broken
    by prose about the thing it measures — the sentence you are reading would be one.

    `ss-num` ON EVERY FIGURE so a number stays left-to-right on an Arabic page, and `<bdi>` on every
    reference, because a `#` is bidi-neutral and a leading neutral before a Latin run is resolved to
    the far end of it: `#ORD-2043` would render `ORD-2043#`. The order list's own identifier cell
    carries the same `<bdi>` for the same measurement.
--}}
@extends('layouts.app')

@php
    $ssState = \App\Support\Orders\ShipmentState::class;

    /* The tone per state, copied in spirit from `order/partials/shipments.blade.php` so one parcel
       does not change colour between the two screens. A draft is INFORMATIONAL and not a warning:
       a parcel nobody has handed over yet is the normal state of a new shipment. */
    $ssTones = [
        $ssState::DRAFT => 'info',
        $ssState::DISPATCHED => 'brand',
        $ssState::DELIVERED => 'success',
        $ssState::CANCELLED => 'danger',
    ];

    $ssIcons = [
        $ssState::DRAFT => 'ti ti-box',
        $ssState::DISPATCHED => 'ti ti-truck-delivery',
        $ssState::DELIVERED => 'ti ti-circle-check',
        $ssState::CANCELLED => 'ti ti-circle-x',
    ];

    /*
     * THE FALLBACKS LIVE HERE AND NOT AT THE ECHOES, for two reasons that both matter.
     *
     * ONE DEFAULT INSTEAD OF FOUR COPIES: `?? 'info'` written at each echo is the same figure
     * duplicated, and a state added to `ShipmentState::RECORDED` without a tone would paint
     * differently in different cells of the same row.
     *
     * AND IT KEEPS THE BARE-LITERAL CENSUS STRICT WITH NO EXCEPTIONS.
     * `Inv008DispatchQueueScreenTest::test_the_view_echoes_no_bare_english_literal` examines every
     * `{{ }}` expression for quoted text, and a `?? 'info'` inside one is indistinguishable from
     * untranslated prose by any rule short of "is this echo inside an attribute" — which would stop
     * the census checking `title=` and `aria-label=`, where real sentences live. So the literals are
     * moved out of the echoes rather than excused in the census. CLAUDE.md's safe-set rule, applied
     * to the view instead of to the test.
     *
     * A STATE THIS FILE DOES NOT KNOW STILL PAINTS. `ShipmentState::phraseOf()` answers
     * "Not recognised" for one, so the row says so in words; a missing tone must not blank the
     * badge as well.
     */
    $ssToneOf = static fn ($state) => $ssTones[$state] ?? 'info';
    $ssIconOf = static fn ($state) => $ssIcons[$state] ?? 'ti ti-circle';

    /* Cancelling a parcel is the destructive move, so it takes the quiet danger button and
       everything else the primary one — the same pairing `order/partials/shipments.blade.php` uses,
       and here for the same reason as the two closures above: no class name in an echo. */
    $ssMoveButtonOf = static fn ($target) => $target === $ssState::CANCELLED
        ? 'ss-btn ss-btn--sm ss-btn--danger-quiet'
        : 'ss-btn ss-btn--sm ss-btn--primary';
@endphp

@section('page-title')
    {{ __('Parcels to dispatch') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        {{-- `ss-breadcrumb__link` IS NOT OPTIONAL, and `BreadcrumbContractTest` is what says so:
             without it the link keeps the host theme's own brand colour instead of the token the
             design system redefines per theme. Caught by that guard on this file's first run. --}}
        <a class="ss-breadcrumb__link" href="{{ route('order.index') }}">{{ __('Orders') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Parcels to dispatch') }}</li>
@endsection

@section('content')
<div class="row mb-4">
    <div class="col-12">
        <p class="ss-muted">
            {{ __('Every parcel you have recorded, newest first. A draft is packed and still with you; a dispatched parcel is with the carrier.') }}
        </p>

        @if (! $ssQueue['available'])
            {{--
                THE TABLES ARE NOT INSTALLED HERE, AND THE SCREEN SAYS SO.

                No production migration is authorised for `INV-008`, so on a real installation both
                tables are absent and `OrderShipments::available()` is false. An empty table with no
                explanation would be a confident lie — "you have nothing to ship" — and a redirect
                would be a menu item that goes nowhere for no stated reason. The sentence is the one
                both write doors already flash, so a merchant reads the same words wherever they
                meet it.
            --}}
            <div class="ss-scope ss-alert ss-alert--warning" role="status">
                <div class="ss-alert__content">
                    {{ __('Shipments are not available on this installation yet.') }}
                </div>
            </div>
        @elseif (! $ssQueue['readable'])
            {{-- A READ FAILURE IS NOT AN EMPTY QUEUE, and `queueFor()` keeps the two apart with a
                 `readable` flag for exactly this. Reporting "nothing to ship" for a question that
                 could not be asked is the mistake `ShipmentState::ORDER_UNREADABLE` exists to
                 prevent, one surface further out. --}}
            <div class="ss-scope ss-alert ss-alert--danger" role="status">
                <div class="ss-alert__content">
                    {{ __('Your parcels could not be read just now. Please try again in a moment.') }}
                </div>
            </div>
        @endif
    </div>
</div>

@if ($ssQueue['available'] && $ssQueue['readable'])
<div class="row mb-4">
    <div class="col-12">
        {{--
            THE STATE FILTER. A plain GET form with no JavaScript, the same mechanism as the order
            list's filter bar, and the same reason: one form, no second leg to keep in step.

            EVERY STATE IS OFFERED EVEN WHEN ITS COUNT IS ZERO, and the count is printed beside it.
            A select that hid the empty states would answer "we have none of those" by omission,
            which reads as "that is not a thing this platform records" — and the counts are what
            make the screen a queue rather than a list: a merchant wants to know there are four
            parcels waiting before they decide to work them.
        --}}
        <form method="GET" action="{{ route('order.shipment.queue') }}"
              class="ss-scope ss-filterbar" role="search" aria-label="{{ __('Filter parcels') }}">
            <div class="ss-filterbar__field">
                <label class="ss-label" for="ss-filter-shipment-state">{{ __('Parcel state') }}</label>
                <select class="ss-select" id="ss-filter-shipment-state" name="ss_shipment_state">
                    <option value="">{{ __('Any state') }}</option>
                    @foreach ($ssState::RECORDED as $ssOption)
                        <option value="{{ $ssOption }}" @selected($ssAskedState === $ssOption)>
                            {{ __($ssState::phraseOf($ssOption)) }}
                            ({{ $ssQueue['counts'][$ssOption] ?? 0 }})
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="ss-filterbar__actions">
                <button type="submit" class="ss-btn ss-btn--primary">{{ __('Apply filters') }}</button>

                @if ($ssAskedState !== '')
                    {{-- A LINK, not `type="reset"`: reset restores the form's initial values, which
                         on a filtered page are the filter itself. --}}
                    <a class="ss-btn ss-btn--ghost" href="{{ route('order.shipment.queue') }}">{{ __('Clear filters') }}</a>
                @endif
            </div>
        </form>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <x-ss.card :title="__('Parcels to dispatch')">
            @if (count($ssQueue['rows']) > 0)
                <div class="table-responsive">
                    <table class="table ss-table">
                        <caption class="ss-visually-hidden">
                            {{ __('Your recorded parcels, newest first') }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Reference') }}</th>
                                <th scope="col">{{ __('Order') }}</th>
                                <th scope="col">{{ __('Carrier') }}</th>
                                <th scope="col">{{ __('Tracking number') }}</th>
                                <th scope="col">{{ __('Units') }}</th>
                                <th scope="col">{{ __('Lines') }}</th>
                                <th scope="col">{{ __('State') }}</th>
                                <th scope="col">{{ __('Action') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($ssQueue['rows'] as $ssRow)
                                <tr>
                                    <th scope="row">
                                        <bdi>{{ $ssRow->reference }}</bdi>
                                    </th>

                                    <td>
                                        @if ($ssRow->order_reference === null)
                                            {{-- NAMED AS AN ABSENCE RATHER THAN FILLED IN. `queueFor()`
                                                 answers `null` when the parcel's order is missing or
                                                 carries another store, and printing the raw id here
                                                 would present a number the screen cannot vouch for as
                                                 the merchant's own invoice reference. --}}
                                            <span class="ss-muted">{{ __('The order for this parcel could not be read.') }}</span>
                                        @else
                                            <a class="ss-dt-ident__link"
                                               href="{{ route('order.view', \Illuminate\Support\Facades\Crypt::encrypt($ssRow->order_id)) }}"
                                               title="{{ __('Invoice ID') }}">
                                                <bdi>#{{ $ssRow->order_reference }}</bdi>
                                            </a>
                                        @endif
                                    </td>

                                    <td>
                                        @if (trim((string) $ssRow->carrier) === '')
                                            <span class="ss-muted">{{ __('Not recorded') }}</span>
                                        @else
                                            {{ $ssRow->carrier }}
                                        @endif
                                    </td>

                                    <td>
                                        @if (trim((string) $ssRow->tracking_number) === '')
                                            <span class="ss-muted">{{ __('Not recorded') }}</span>
                                        @else
                                            <bdi>{{ $ssRow->tracking_number }}</bdi>
                                        @endif
                                    </td>

                                    {{-- TWO PLAIN COLUMNS AND NO `trans_choice`. A pluralised phrase
                                         would need an Arabic form for each of that language's six
                                         plural categories, and a wrong one is the quietest failure
                                         on this screen -- the page renders perfectly in the right
                                         direction saying something a reader would not write. A
                                         number in its own column needs no grammar. --}}
                                    <td class="ss-num">{{ $ssRow->units }}</td>
                                    <td class="ss-num">{{ $ssRow->line_count }}</td>

                                    <td>
                                        <span class="ss-badge ss-badge--{{ $ssToneOf($ssRow->state) }}">
                                            <i class="{{ $ssIconOf($ssRow->state) }}" aria-hidden="true"></i>
                                            {{ __($ssState::phraseOf($ssRow->state)) }}
                                        </span>
                                    </td>

                                    <td>
                                        {{-- THE CONTROLS ARE THE DOOR'S OWN TARGETS, and the form posts
                                             to the route that already existed. The order id and the
                                             shipment id are ROUTE SEGMENTS, never body keys:
                                             `Request::__get` reads `all()` before the route
                                             parameters, so a posted `id` would win over the URL —
                                             measured on `order-status-change`, where a POST carrying a
                                             victim's id acted on the victim (`P1-ORD-04`). --}}
                                        @forelse ($ssRow->targets as $ssTarget)
                                            <form method="POST"
                                                  action="{{ route('order.shipment.state', ['id' => $ssRow->order_id, 'shipment' => $ssRow->id]) }}"
                                                  class="d-inline-block ms-1">
                                                @csrf
                                                <input type="hidden" name="state" value="{{ $ssTarget }}">
                                                <button type="submit"
                                                        class="{{ $ssMoveButtonOf($ssTarget) }}">
                                                    <i class="{{ $ssIconOf($ssTarget) }}" aria-hidden="true"></i>
                                                    @switch($ssTarget)
                                                        @case($ssState::DISPATCHED)
                                                            {{ __('Mark as dispatched') }}
                                                            @break
                                                        @case($ssState::DELIVERED)
                                                            {{ __('Mark as delivered') }}
                                                            @break
                                                        @default
                                                            {{ __('Cancel this shipment') }}
                                                    @endswitch
                                                </button>
                                            </form>
                                        @empty
                                            {{-- A delivered or cancelled parcel is terminal. The reason
                                                 is NAMED rather than left as an empty cell, because a
                                                 merchant looking for the button needs to know it is
                                                 finished and not missing. --}}
                                            <span class="ss-muted">{{ __('No further step.') }}</span>
                                        @endforelse
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{--
                    PAGING THROUGH `layouts.global-pagination`, the paginator six other admin
                    screens already name, built by `OrderShipmentController::pagerFor()`.

                    THE VIEW NAME IS NOT OPTIONAL. `->links()` with no argument renders Laravel's
                    TAILWIND paginator, and this admin has no Tailwind build -- `@vite` appears in
                    zero views -- so the controls would not paint at all.
                    `warehouses/stock.blade.php` carries the same note for the same measurement.

                    THE TOTAL IS ALSO STATED IN WORDS, because a pager tells a merchant where they
                    are and not how much work is waiting, which on a dispatch queue is the figure
                    they came for.
                --}}
                <p class="ss-muted">
                    {{ __('Showing :shown of :total parcels', [
                        'shown' => count($ssQueue['rows']),
                        'total' => $ssQueue['total'],
                    ]) }}
                </p>

                {{ $ssParcels->links('layouts.global-pagination') }}
            @else
                {{--
                    THE EMPTY STATE SAYS WHICH EMPTINESS IT IS.

                    A filtered queue with no rows and an unfiltered one with no rows are different
                    facts, and a single sentence for both is how a merchant concludes the feature is
                    broken. The second sentence names where parcels come from, because this screen
                    cannot create one: recording a parcel happens on the order.
                --}}
                @if ($ssAskedState !== '')
                    <p class="ss-muted">
                        {{ __('No parcel of yours is in that state. Clear the filter to see them all.') }}
                    </p>
                @else
                    <p class="ss-muted">
                        {{ __('You have not recorded a parcel yet. Open an order and record a shipment on it, and it will appear here.') }}
                    </p>
                @endif

                <a class="ss-btn ss-btn--primary" href="{{ route('order.index') }}">{{ __('Go to your orders') }}</a>
            @endif
        </x-ss.card>
    </div>
</div>
@endif
@endsection
