{{--
    THE SHOPPER'S RETURN WINDOW.  OWNER DECISION 10, 2026-12-05.  `P04-RET-02`.

    *"Expose the policy consistently through the storefront, merchant interface and Flutter where
    applicable."*  This is the storefront half: the shopper must be able to see whether a return is
    still open, and until when.

    `@include`d, NOT a layout component. `layouts/app.blade.php` and `layouts/guest.blade.php` are
    the WorkDo layouts and they `@yield`, so a layout that yields never prints a `$slot` it was
    handed -- perfect chrome, HTTP 200, nothing rendered (CLAUDE.md; `SlotLayoutViewsRenderTest`).
    An include has no slot and no layout, so the shape cannot occur here.

    MEANING IS IN THE WORDS, NOT IN THE COLOUR. Every state prints a full sentence, so the line is
    readable with no stylesheet at all, in either text direction, and at any contrast -- Claude B's
    verification found option names rendering at 1.00:1 white-on-white in a dark mode, and a status
    carried only by a colour is exactly that failure waiting to happen. The classes are copied from
    the sibling date line in `order_list_filter.blade.php` so the line sits in the same type scale.

    DATES ARE FORMATTED THROUGH `Carbon`'s localised day/month, like every neighbouring date in this
    view, so an Arabic (RTL) storefront reads an Arabic date and the numerals are the locale's.

    @param  \App\Models\Order|object  $order
--}}
@php
    $ssReturnWindow = \App\Services\ReturnWindowPolicy::forOrder($order);
    $ssReturnCloses = $ssReturnWindow['closes_on']
        ? \Carbon\Carbon::parse($ssReturnWindow['closes_on'])->translatedFormat('F j, Y')
        : null;
@endphp

@if ($ssReturnWindow['state'] === \App\Services\ReturnWindowPolicy::STATE_OPEN)
    <p class="text-sm text-gray-500 mt-1" data-return-window="open">
        {{ __('Returns are open until :date', ['date' => $ssReturnCloses]) }}
        @if ($ssReturnWindow['days_left'] !== null)
            <span class="font-medium text-gray-700">
                ({{ __(':count days left', ['count' => $ssReturnWindow['days_left']]) }})
            </span>
        @endif
    </p>
@elseif ($ssReturnWindow['state'] === \App\Services\ReturnWindowPolicy::STATE_CLOSED)
    <p class="text-sm text-gray-500 mt-1" data-return-window="closed">
        {{ __('Returns closed on :date', ['date' => $ssReturnCloses]) }}
    </p>
    {{-- The carve-out is stated WHEREVER the window is said to have closed, because a shopper
         reading "closed" is otherwise told they have no rights at all, which is untrue: defective,
         incorrect and misdescribed goods keep theirs. Decision 10 forbids the setting removing
         them, and a window the shopper believes is total removes them in practice. --}}
    <p class="text-sm text-gray-500" data-return-window-statutory="1">
        {{ __('Defective, incorrect or misdescribed goods keep their statutory return rights regardless of this window.') }}
    </p>
@elseif ($ssReturnWindow['state'] === \App\Services\ReturnWindowPolicy::STATE_NOT_DELIVERED)
    <p class="text-sm text-gray-500 mt-1" data-return-window="not_delivered">
        {{ __('The return window starts when this order is delivered.') }}
    </p>
@elseif ($ssReturnWindow['state'] === \App\Services\ReturnWindowPolicy::STATE_DELIVERY_DATE_NOT_RECORDED)
    {{-- *"Do not invent a delivery date for historical orders where evidence is missing."* The
         shopper is told the truth -- there is no recorded delivery date -- and NOT a fabricated
         deadline. The removed accessor at 14f514dcf fell back to the order date for exactly this
         case, which is how every "Returned on" surface came to print the day the order was placed. --}}
    <p class="text-sm text-gray-500 mt-1" data-return-window="delivery_date_not_recorded">
        {{ __('This order has no recorded delivery date, so no return window can be shown.') }}
    </p>
@endif
{{-- `policy_not_recorded` prints NOTHING, deliberately: every order placed before this change has
     no recorded policy and is not bound by any window, so a line about a return window would be
     either a false statement or a confusing one. The order's refund button is unchanged. --}}
