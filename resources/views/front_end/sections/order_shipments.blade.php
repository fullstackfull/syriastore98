{{--
    INV-008 -- THE SHOPPER'S PARCELS, ON THE ORDER THEY ARE WAITING FOR. Owner ruling, 2026-12-05.

    The plan's 04-B clause is the partial-shipment one and 04-D repeats it. INV-008 built the
    merchant's recording workflow and the admin API; MEASURED before this file, the storefront said
    NOTHING about parcels -- so a shopper whose order went out in two boxes was shown a single
    order-status label, which cannot express "part of it is on its way".

    EVERY FIGURE IS ALREADY DECIDED. This file reads only the customer_shipment keys
    App\Support\Orders\ShopperShipments::payloadFor puts on Order::order_detail, so the page,
    the storefront API and the order list cannot disagree about how many items have left. Nothing
    here counts, compares or formats a quantity of its own. What the shopper is NOT shown, and why,
    is in that class's header: a draft parcel, the reconciliation verdict, the warehouse, the
    internal notes.

    MEANING IS IN THE WORDS, NOT IN THE COLOUR -- the rule the sibling return-window partial
    records. Every parcel prints a full sentence naming its state, so the card is readable with no
    stylesheet at all, in either text direction, and at any contrast. Claude B's verification found
    option names rendering at 1.00:1 white-on-white in a dark mode, and a state carried only by a
    colour is that failure waiting to happen.

    NO PHYSICAL DIRECTION ANYWHERE IN THIS FILE: only Bootstrap 5's logical utilities, which flip
    with the layout's dir. Their physical predecessors are correct in English and wrong in Arabic.
    Asserted over the comment-stripped source by Inv008ShopperShipmentScreenTest, because CLAUDE.md
    records eight occasions on which a census was satisfied or broken by prose about the thing it
    measures -- a sentence here naming one of them would be the ninth.

    WHY `front_end/sections` AND NOT `front_end/pages/partials` BESIDE THE RETURN-WINDOW PARTIAL,
    which is the obvious place and is the wrong one. `ViewServiceProvider` registers a composer on
    `front_end.pages.*`, and a composer fires on EVERY view render, an @include included. So a
    partial under that path (a) looks a store up, reads two setting bags and runs a Category query
    per include -- on the order LIST that is once per order row -- and (b) cannot be rendered in a
    test at all: with no `storeSlug` route parameter the composer `abort(404)`s, which is how this
    file came to be here. MEASURED, not reasoned: the first version of this partial lived at
    `front_end.pages.partials.shipments` and seven cases of
    `Tests\Unit\Ui\Inv008ShopperShipmentScreenTest` failed with `NotFoundHttpException` out of
    `ViewServiceProvider:99`. `front_end.sections.*` is in none of the composer's four patterns --
    `front_end.sections.order_view`, the page this is included from, is itself proof -- so the
    fragment renders on its own and costs nothing per include. The sibling return-window partial is
    NOT moved here: it ships, it works, and moving somebody else's file to tidy a directory is a
    change with no test behind it.

    @param  array  $order  the array Order::order_detail returned
--}}
@php
    $ssParcels = is_array($order['customer_shipments'] ?? null) ? $order['customer_shipments'] : [];
    $ssShipmentLines = is_array($order['customer_shipment_lines'] ?? null) ? $order['customer_shipment_lines'] : [];
    $ssShipmentRemaining = (int) ($order['customer_shipment_remaining'] ?? 0);
    $ssShipmentShipped = (int) ($order['customer_shipment_shipped'] ?? 0);
    $ssShipmentFulfilment = (string) ($order['customer_shipment_fulfilment_label'] ?? '');

    $ssShipmentDate = function ($stamp) {
        return $stamp ? \Carbon\Carbon::parse($stamp)->translatedFormat('F j, Y') : null;
    };
@endphp

@if ($ssParcels !== [])
    <div class="card mt-3" data-shopper-shipments="1">
        <div class="card-header d-flex justify-content-between">
            <b>{{ __('Shipments') }}</b>
            {{-- The order-level sentence comes from the server's own vocabulary
                 (ShipmentState::ORDER_FULFILMENTS), so a new value cannot appear here without that
                 published list growing. --}}
            @if ($ssShipmentFulfilment !== '')
                <small class="text-sm" data-shopper-shipment-fulfilment="1">{{ $ssShipmentFulfilment }}</small>
            @endif
        </div>
        <div class="card-body pt-0">
            {{-- THE REMAINDER IS STATED IN WORDS AND FIRST, because it is the question a shopper
                 looking at a part-shipped order actually has. "Shipped" alone leaves them to work
                 out what is missing. --}}
            <p class="text-sm mt-3 mb-3" data-shopper-shipment-summary="1">
                @if ($ssShipmentRemaining > 0)
                    {{-- Two labelled figures rather than a sentence with a number in it: ":1 items
                         have been shipped" is wrong in English at one and wrong in Arabic at two,
                         three and eleven, and this platform has no plural forms in its JSON
                         catalogues. --}}
                    {{ __('Shipped so far: :shipped. Still to come: :remaining.', ['shipped' => $ssShipmentShipped, 'remaining' => $ssShipmentRemaining]) }}
                @else
                    {{ __('Every item on this order has been shipped.') }}
                @endif
            </p>

            @foreach ($ssParcels as $ssParcel)
                <div class="mb-3" data-shopper-shipment="{{ $ssParcel['reference'] }}">
                    <dl class="row align-items-center mb-0">
                        <small class="col-sm-5 col-6 text-sm"><b>{{ __('Shipment') }}</b></small>
                        <small class="col-sm-7 col-6 text-sm">{{ $ssParcel['reference'] }}</small>

                        <small class="col-sm-5 col-6 text-sm"><b>{{ __('Status') }}</b></small>
                        <small class="col-sm-7 col-6 text-sm"
                               data-shopper-shipment-state="{{ $ssParcel['state'] }}">{{ $ssParcel['state_label'] }}</small>

                        @if (!empty($ssParcel['carrier']))
                            <small class="col-sm-5 col-6 text-sm"><b>{{ __('Carrier') }}</b></small>
                            <small class="col-sm-7 col-6 text-sm">{{ $ssParcel['carrier'] }}</small>
                        @endif

                        {{-- A tracking number is PLAIN TEXT and not a link. The carrier is free text a
                             merchant typed, so there is no trustworthy URL to build from it, and
                             guessing one would send a shopper to a stranger's site with their
                             consignment number in the query string. --}}
                        @if (!empty($ssParcel['tracking_number']))
                            <small class="col-sm-5 col-6 text-sm"><b>{{ __('Tracking number') }}</b></small>
                            <small class="col-sm-7 col-6 text-sm">{{ $ssParcel['tracking_number'] }}</small>
                        @endif

                        @if ($ssShipmentDate($ssParcel['dispatched_at'] ?? null))
                            <small class="col-sm-5 col-6 text-sm"><b>{{ __('Dispatched on') }}</b></small>
                            <small class="col-sm-7 col-6 text-sm">{{ $ssShipmentDate($ssParcel['dispatched_at']) }}</small>
                        @endif

                        @if ($ssShipmentDate($ssParcel['delivered_at'] ?? null))
                            <small class="col-sm-5 col-6 text-sm"><b>{{ __('Delivered on') }}</b></small>
                            <small class="col-sm-7 col-6 text-sm">{{ $ssShipmentDate($ssParcel['delivered_at']) }}</small>
                        @endif
                    </dl>

                    {{-- A parcel cancelled AFTER it had left gets its own sentence. The shopper has
                         already seen this tracking number, so removing the row silently would be the
                         worse answer; the honest one is that it is not coming and its items are back
                         on the order -- which is also why its units are not counted as shipped. --}}
                    @if (!empty($ssParcel['cancelled_in_flight']))
                        <p class="text-sm mb-0 mt-2" data-shopper-shipment-cancelled="1">
                            {{ __('This shipment was cancelled after it left. Its items are back on your order.') }}
                        </p>
                    @endif
                </div>
            @endforeach

            {{-- PER LINE, which is the half an order-level figure cannot express: a shopper with
                 three different products needs to know WHICH one is still coming. --}}
            @if ($ssShipmentLines !== [])
                <div class="table-responsive">
                    <table class="table" data-shopper-shipment-lines="1">
                        <thead>
                            <tr>
                                <th>{{ __('Item') }}</th>
                                <th>{{ __('Shipped') }}</th>
                                <th>{{ __('Still to come') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($ssShipmentLines as $ssLine)
                                <tr data-shopper-shipment-line="{{ $ssLine['line_key'] }}">
                                    <td class="text-start">{{ $ssLine['name'] !== '' ? $ssLine['name'] : __('Item') }}</td>
                                    <td data-shopper-line-shipped="{{ $ssLine['shipped'] }}">{{ $ssLine['shipped'] }}</td>
                                    <td data-shopper-line-remaining="{{ $ssLine['remaining'] }}">{{ $ssLine['remaining'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
@endif
{{-- An order with no departed parcel prints NOTHING, deliberately: that is every order placed
     before this feature and every order a merchant has not packed yet, and its own status line
     already covers it. An empty "Shipments" heading on every order in the platform's history would
     be the alternative. --}}
