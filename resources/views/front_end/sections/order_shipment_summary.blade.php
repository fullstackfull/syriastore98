{{--
    INV-008 -- ONE LINE ON THE ORDER LIST SAYING WHETHER PART OF THIS ORDER IS ALREADY ON ITS WAY.

    The detail card is front_end.sections.order_shipments, whose header records why neither file sits
    under front_end/pages (a view composer there fires per include and aborts 404 in a test); this is
    the list's half, included beside
    the return-window line and styled from the same two classes as the date line above it so that it
    sits in the same type scale. SEPARATE FILES AND NOT ONE WITH A BRANCH: the list is laid out in
    Tailwind utilities and the order detail in Bootstrap 5 cards, and a single partial would be
    wrong in one of its two homes.

    THE FIGURES COME FROM THE SERVICE, not from this view: App\Support\Orders\ShopperShipments is
    the one place "how many of this shopper's items have actually left" is decided, and its header
    states why that differs from the merchant's own count. Here $order is the MODEL -- the list is
    built from Order::where(...), not from Order::order_detail -- so the service is called directly,
    which is the sibling return-window partial's own shape.

    MEANING IS IN THE WORDS AND NOT IN A COLOUR, and no physical direction utility appears in this
    file. Both rules, and what they cost when broken, are in the detail partial's header.

    @param  \App\Models\Order|object  $order
--}}
@php
    $ssShipping = \App\Support\Orders\ShopperShipments::forOrder($order);
@endphp

@if ($ssShipping['visible'])
    <p class="text-sm text-gray-500 mt-1" data-shopper-shipment-summary="list">
        @if ($ssShipping['remaining'] > 0)
            {{ __('Partially shipped') }}:
            <span class="font-medium text-gray-700">{{ __('Shipped so far: :shipped. Still to come: :remaining.', ['shipped' => $ssShipping['shipped'], 'remaining' => $ssShipping['remaining']]) }}</span>
        @else
            <span class="font-medium text-gray-700">{{ __('Every item on this order has been shipped.') }}</span>
        @endif
    </p>
@endif
{{-- Nothing is printed when no parcel has departed: see the detail partial's closing note. --}}
