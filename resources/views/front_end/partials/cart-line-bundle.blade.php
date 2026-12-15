{{--
    `J62` / `PRD-005` CLAUSE (ii) — WHICH BUNDLE A BASKET LINE BELONGS TO, SAID ON THE LINE.
    =========================================================================================

    One copy, included by the cart table, the checkout summary and the basket sidebar — because the
    same shopper reaches all three and a line that says "part of a bundle" in one place and nothing
    in the next reads as a contradiction. That is the rule
    `front_end/partials/cart-line-availability.blade.php` was written under, and it is the measured
    shape of `GAP-241`'s own first fix: a key added on one arm only is shown to half the shoppers.

    WHY IT EXISTS. A bundle is bought as its MEMBER LINES — `ProductBundle`'s own finding 3: *"`carts`
    has no bundle grouping column, and the engine prices LINES. A bundle is therefore a set of
    separately-discounted lines."* So without this the shopper's basket holds three ordinary lines
    and says nothing about the bundle they chose, which makes the bundle un-checkable and
    un-removable. `carts.bundle_selection` carries the grouping and this prints it.

    ---------------------------------------------------------------------------------------------
    THE KEY IS SERVER-DECIDED AND THIS VIEW ADDS NO CONDITION OF ITS OWN.

    `bundle` is written by `Api\ApiController::cart_list()` and `Cart::cart_list_cookie()` from
    `App\Support\Commerce\CartBundleSelection::on()`, which asks the LIVE schema first — so it is
    `[]` for an ordinary line AND `[]` where the column has not been created, and this partial then
    renders nothing at all. The view asks only whether the key is non-empty. Re-deciding here from
    a product id or a quantity would be a second grouping vocabulary.

    `?? []` BECAUSE THESE VIEWS ARE ALSO RENDERED FROM PAYLOADS BUILT BEFORE THIS CHANGE EXISTED
    (a cached fragment, a module that composes its own line array) and a missing key must render as
    an absence rather than as a PHP notice inside a `<td>`.

    ---------------------------------------------------------------------------------------------
    DESIGN-SYSTEM CLASSES AND NOT TAILWIND COLOUR UTILITIES. The measured trap, not a preference —
    the same one the availability partial beside this records at length.

    The storefront loads the Tailwind RUNTIME JIT CDN, so a utility is injected after the theme
    stylesheet and wins on source order. Dark mode is delivered by
    `public/css/storefront-appearance.css`, which re-points a FIXED set of utilities at tokens. An
    indigo or amber badge built from `text-indigo-700` would therefore stay light on a dark page
    while looking perfectly correct in every light-mode check. `.ss-badge--info` carries
    `--ss-info-fg`, which has an explicit value in every theme block. `text-gray-600` IS in the
    mapped set — read from that layer — and is the same utility the variant line directly above
    this one already uses.

    RTL NEEDS NOTHING: `.ss-badge` is built on logical properties and `mt-1` is a block-axis
    spacing utility, so it is neither a colour the dark layer must map nor direction-sensitive.

    `role="status"` with `aria-live="polite"`, because `get_cartlist()` in `front-theme.js`
    re-renders these views into the page by AJAX — without a live region a shopper using a screen
    reader is never told a line's grouping changed. `polite`: information, not an interruption.
--}}
@php
    $ssLineBundle = (array) ($product->bundle ?? []);
    $ssLineBundleKind = (string) ($ssLineBundle['kind'] ?? '');
@endphp

@if ($ssLineBundleKind !== '')
    <p class="mt-1" role="status" aria-live="polite" data-ss-cart-bundle="{{ $ssLineBundle['group'] ?? '' }}">
        <span class="ss-badge ss-badge--info">{{ \App\Support\Commerce\BundleOrderLine::label($ssLineBundleKind) }}</span>
        <span class="text-sm text-gray-600">{{ __('Bought together with the other items of this bundle.') }}</span>
    </p>
@endif
