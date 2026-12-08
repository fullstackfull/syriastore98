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

    TWO SOURCES, ONE RENDERER, AND THE SECOND SOURCE IS NOT A CONVENIENCE -- IT IS THE ONLY
    CORRECT ONE ON A PAYLOAD. A caller holding the ORDER MODEL passes `$order` and this partial
    asks the policy itself. A caller holding `Order::order_detail()`'s ARRAY must pass
    `$returnWindow`, for TWO MEASURED REASONS, and the second was found by the premise case
    failing rather than by reading:

      1. that array's `delivery_date` is the ACCESSOR's value, and
         `Order::getDeliveryDateAttribute()` suppresses the column for any status but delivered;
      2. **the payload does not carry `delivered_status` AT ALL** -- it speaks `order_status` and
         `order_status_text` -- so the policy reads a null STATUS before it ever reaches the
         suppressed date.

    Measured on a delivered, window-closed, then RETURNED order: the model answers `closed` and
    the payload answers `not_delivered`, i.e. re-deriving would tell a shopper *"the return window
    starts when this order is delivered"* about an order delivered sixty days ago.
    `Order::order_detail()` already computes the five keys FROM THE MODEL for reason 1 (its own
    docblock says so), so the payload's answer is the server's answer and this partial renders it
    rather than guessing again. `ReturnWindowOnTheRefundFormTest`'s premise case asserts both
    causes and the disagreement, so this parameter cannot be mistaken for indirection.

    AND THE MUTATION SAYS HOW WIDE THE MISTAKE WOULD BE, which reading alone did not. Reason 2
    holds for EVERY order, not only a returned one, because the payload never carries that column:
    swapping the include to `['order' => $order]` reddens SEVEN of the eight cases, i.e. the form
    would have told every shopper -- including one whose window is open and one whose window
    closed yesterday -- that *"the return window starts when this order is delivered"*. Measured,
    then restored.

    THE FIVE SENTENCES AND THE FIVE-WAY SWITCH STAY IN ONE FILE whichever source is used, which
    is the whole point: a second renderer for the payload shape would be a second copy of the
    wording and of the carve-out, and the carve-out is a legal statement.

    @param  \App\Models\Order|object|null  $order  the model, when the caller holds one
    @param  array|null  $returnWindow  `ReturnWindowPolicy::forOrder()`'s own array, when the
                                       caller holds a payload instead of a model
--}}
@php
    /* `?? null` on an @include variable, because a partial cannot see what it was not handed. */
    $ssReturnWindow = ($returnWindow ?? null) !== null
        ? (array) $returnWindow
        : \App\Services\ReturnWindowPolicy::forOrder($order ?? null);
    $ssReturnCloses = ($ssReturnWindow['closes_on'] ?? null)
        ? \Carbon\Carbon::parse($ssReturnWindow['closes_on'])->translatedFormat('F j, Y')
        : null;
@endphp

@if (($ssReturnWindow['state'] ?? null) === \App\Services\ReturnWindowPolicy::STATE_OPEN)
    <p class="text-sm text-gray-500 mt-1" data-return-window="open">
        {{ __('Returns are open until :date', ['date' => $ssReturnCloses]) }}
        @if (($ssReturnWindow['days_left'] ?? null) !== null)
            <span class="font-medium text-gray-700">
                ({{ __(':count days left', ['count' => $ssReturnWindow['days_left']]) }})
            </span>
        @endif
    </p>
@elseif (($ssReturnWindow['state'] ?? null) === \App\Services\ReturnWindowPolicy::STATE_CLOSED)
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
@elseif (($ssReturnWindow['state'] ?? null) === \App\Services\ReturnWindowPolicy::STATE_NOT_DELIVERED)
    <p class="text-sm text-gray-500 mt-1" data-return-window="not_delivered">
        {{ __('The return window starts when this order is delivered.') }}
    </p>
@elseif (($ssReturnWindow['state'] ?? null) === \App\Services\ReturnWindowPolicy::STATE_DELIVERY_DATE_NOT_RECORDED)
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
