{{--
    `INV-006` / `INV-004` — WHAT THIS BASKET LINE IS, SAID WHERE THE SHOPPER PAYS.
    =========================================================================================

    One copy, included by the cart table, the checkout summary and the basket sidebar, because the
    same shopper reaches all three and a line that says "available to order" in one place and
    nothing in the next is worse than silence: it reads as a contradiction.

    WHY IT EXISTS. `INV-006` is «الطلب المسبق الاختياري والصريح» — optional AND EXPLICIT. The
    merchant's half of "explicit" was already built (`BackorderPolicy`, the owner's `J58`) and the
    product page's half was built beside this; this is the half that survives a saved basket. A
    shopper who put the last unit in their basket last week, or who arrived from a wishlist or a
    price-drop email, has never seen the product page in its current state — and the one screen
    where they commit money was the one screen that said nothing.

    ---------------------------------------------------------------------------------------------
    THE TWO KEYS ARE SERVER-DECIDED AND THE VIEW ADDS NO CONDITION OF ITS OWN.

    `availability` is `SaleAvailability`'s state and `availability_note` is its sentence, both
    written by `Cart::cart_list_cookie()` and `Api\ApiController::cart_list()`. The view asks only
    whether the note is non-empty. Re-deciding the state here from `qty` or a price would be a
    second stock vocabulary, which is how `product-detail.blade.php` came to print "In Stock" at
    minus three — its own condition had drifted from the engine's.

    `?? null` ON BOTH, because these views are also rendered from payloads built before this change
    existed (a cached fragment, a module that composes its own line array) and a missing key must
    render as an absence rather than as a PHP notice inside a `<td>`.

    ---------------------------------------------------------------------------------------------
    DESIGN-SYSTEM CLASSES AND NOT TAILWIND COLOUR UTILITIES. The measured trap, not a preference —
    the same one `cart-unavailable-notice.blade.php` records at length.

    The storefront loads the Tailwind RUNTIME JIT CDN, so a utility is injected after the theme
    stylesheet and wins on source order. Dark mode is delivered by
    `public/css/storefront-appearance.css`, which re-points a FIXED set of utilities at tokens. An
    amber line built from `text-amber-700` would therefore stay light on a dark page while looking
    perfectly correct in every light-mode check. `.ss-badge--warning` and `.ss-badge--danger` carry
    `--ss-warning-fg` / `--ss-danger-fg`, which have explicit values in every theme block.

    `text-gray-600` ON THE SENTENCE IS DELIBERATE AND IS NOT AN EXCEPTION TO THAT. Read from
    `storefront-appearance.css`: `text-gray-400..900` ARE in the fixed set that layer re-points, and
    it is the same utility the variant line directly above this one already uses in two of the three
    views. The alternative — a new `.ss-cart-availability__note` rule — would have to live in that
    file, and EVERY rule in it is inside a dark-mode scope by design (its own §SCOPE says so), so an
    unscoped rule there would break the one invariant that file states about itself. A mapped
    utility is the supported spelling; `text-amber-700` is the unmapped one that would have stayed
    light.

    RTL NEEDS NOTHING, because there is no physical-direction utility here at all: `.ss-badge` is
    built on logical properties. `mt-1` is a BLOCK-axis spacing utility — not a colour, so the dark
    layer has nothing to map, and not direction-sensitive, so Arabic needs no second rule.

    `role="status"` with `aria-live="polite"`: `get_cartlist()` in `front-theme.js` re-renders these
    views into the page by AJAX, so without a live region a shopper using a screen reader is never
    told that a line's availability changed. `polite`, because it is information rather than an
    interruption.
--}}
@php
    $ssLineState = (string) ($product->availability ?? '');
    $ssLineNote = (string) ($product->availability_note ?? '');
    /*
        `INV-006` — THE PROMISED DATE, WHERE THE SHOPPER PAYS.

        A THIRD ADDITIVE KEY, written by the same two cart readers beside `availability` and
        `availability_note` and `?? ''` for the same reason: a payload built before this change, or
        by a module composing its own line array, has no such key and must render as an absence.

        `promisedArrivalNote()` is the one gate — it prints nothing unless the line's state is
        BACKORDER — so the view adds no condition of its own and cannot show a date on an
        out-of-stock line. The builders only store the raw date on a BACKORDER line, so the two
        agree; the double gate is belt and braces, not a second decision.
    */
    $ssLinePromisedDate = (string) ($product->availability_promised_date ?? '');
    $ssLinePromisedArrival = \App\Support\Commerce\SaleAvailability::promisedArrivalNote(
        $ssLineState,
        $ssLinePromisedDate
    );
@endphp

@if ($ssLineNote !== '')
    <p class="mt-1" role="status" aria-live="polite" data-ss-cart-availability="{{ $ssLineState }}">
        <span class="ss-badge {{ $ssLineState === \App\Support\Commerce\SaleAvailability::OUT_OF_STOCK ? 'ss-badge--danger' : 'ss-badge--warning' }}">
            {{ \App\Support\Commerce\SaleAvailability::label($ssLineState) }}
        </span>
        <span class="text-sm text-gray-600">{{ $ssLineNote }}</span>
        @if ($ssLinePromisedArrival !== '')
            {{-- `block` forces the date onto its own line (display utility, nothing for the dark
                 layer to map); `mt-1` is block-axis spacing, RTL-safe; `text-gray-600` is the same
                 mapped utility the note span uses. --}}
            <span class="block text-sm text-gray-600 mt-1" data-ss-cart-promised-date="{{ $ssLinePromisedDate }}">{{ $ssLinePromisedArrival }}</span>
        @endif
    </p>
@endif
