{{--
    `PRD-003` / `PRD-004` — WHAT THE SHOPPER ASKED FOR, SAID BACK ON THE BASKET LINE.
    =========================================================================================

    One copy, included by the cart table, the checkout summary and the basket sidebar, for the
    reason `front_end/partials/cart-line-bundle.blade.php` beside this states: the same shopper
    reaches all three, and a line that names an engraving in one place and nothing in the next
    reads as a contradiction. `GAP-241`'s own first fix is the measured shape of getting that
    wrong.

    WHY IT MATTERS MORE HERE THAN A BADGE DOES. `PRD-003` now lets two differently-engraved copies
    of one product sit in a basket as two lines — `ProductCustomisations::lineCarries()` is what
    stops them merging. Without this partial those two lines are IDENTICAL on screen: same name,
    same price, same variant. A shopper cannot tell which is which, cannot check what they typed,
    and a mistake survives to the order. This is also the last surface before payment on which a
    personalisation can be read at all.

    ---------------------------------------------------------------------------------------------
    THE KEY IS SERVER-DECIDED AND THIS VIEW ADDS NO CONDITION OF ITS OWN.

    `customisation` is written by `Api\ApiController::cart_list()` and `Cart::cart_list_cookie()`
    from `App\Support\Catalogue\CartCustomisationLine::forLine()`, which asks the LIVE schema first
    — so it is `[]` for an ordinary line AND `[]` where the tables have not been created, and this
    partial then renders nothing. `CustomisationOrderLine::sentence()` decides the wording; the
    view asks only whether there is any.

    `?? []` BECAUSE THESE VIEWS ARE ALSO RENDERED FROM PAYLOADS BUILT BEFORE THIS CHANGE EXISTED
    (a cached fragment, a module composing its own line array), and a missing key must render as an
    absence rather than as a PHP notice inside a `<td>`.

    A FILE ANSWER IS NAMED, NOT PATHED. `sentence()` prints "a file you uploaded" and never the
    stored path — an internal storage key teaches a shopper nothing and nothing shopper-facing in
    this codebase has ever printed one.

    ---------------------------------------------------------------------------------------------
    DESIGN-SYSTEM CLASSES AND NOT TAILWIND COLOUR UTILITIES, for the measured reason the bundle
    partial records at length: the storefront loads the Tailwind RUNTIME JIT CDN, so a utility is
    injected after the theme stylesheet and wins on source order, and dark mode is delivered by
    `public/css/storefront-appearance.css` re-pointing a FIXED set of utilities at tokens. A badge
    built from `text-indigo-700` would stay light on a dark page while reading perfectly in every
    light-mode check. `text-gray-600` IS in the mapped set and is the utility the variant line
    above already uses.

    RTL NEEDS NOTHING: `mt-1` is block-axis spacing and the only other classes are type colour and
    size. The merchant's own label is printed as the merchant typed it and is never translated —
    `__()` would hand an Arabic store's field name to an English lookup and print the key.

    `role="status"` with `aria-live="polite"`, because `get_cartlist()` in `front-theme.js`
    re-renders these views into the page by AJAX: without a live region a shopper using a screen
    reader is never told that a line's personalisation changed. `polite` — information, not an
    interruption.
--}}
@php
    $ssLineCustomisation = \App\Support\Catalogue\CustomisationOrderLine::sentence($product ?? null);
@endphp

@if ($ssLineCustomisation !== '')
    <p class="mt-1 text-sm text-gray-600" role="status" aria-live="polite" data-ss-cart-customisation="1">
        <span class="ss-text-strong">{{ __('Your personalisation') }}:</span>
        {{ $ssLineCustomisation }}
    </p>
@endif
