{{--
    PRICE-002 — THE SHOPPER'S REGION CONTROL.

    A market is a region the shopper chooses, and this is where they choose it. It is the visible
    half of the requirement's fourth axis; the pricing half is `ShopperMarket::current()`, which this
    form writes to and every priced surface reads from.

    IT RENDERS ONLY WHEN THERE IS A CHOICE TO MAKE — two or more active markets. One market, or
    none, is not a choice, and a control that can only be left where it is would be chrome that
    teaches a shopper nothing. Most stores will never see it, which is correct: markets are opt-in.

    THE STORE COMES FROM THE ROUTE (`getRouteStoreId()`) and not from a guard, for the reason
    `CLAUDE.md` §1 gives — `getCurrentStore()` answers for a MERCHANT when a shopper happens to hold
    a panel login too, so a layout partial that asked the guard would show one store's regions on
    another store's page.

    A REAL FORM WITH A REAL SUBMIT, so it works with no JavaScript. The script below only saves the
    shopper a click by submitting on change; without it the button is still there and still works.
    `aria-describedby` carries the consequence — that prices change — because a <select> labelled
    only "Region" does not tell a screen-reader user that choosing re-prices the page.

    NO MERCHANT DATA BEYOND THE MARKET NAMES, which are the merchant's own words for their own
    regions and are escaped like any other merchant string.

    INCLUDED FROM THREE HEADERS, NOT FOUR LAYOUTS, and that is not an oversight. CLAUDE.md's rule is
    that a LAYOUT-level storefront change must be made in all four copies of
    `front_end/layouts/app.blade.php`; this is a HEADER-level change, and there are exactly three
    headers -- `resources/views/front_end/partison/header.blade.php` DOES NOT EXIST (measured), so
    the fallback layout's own `@include('front_end.partison.header')` only ever resolves to a theme's.
    It sits beside `appearance-toggle`, which is included from the same three places for the same
    reason.
--}}

@php
    $ssMarketStoreId = (int) (getRouteStoreId() ?? 0);
    $ssMarkets = $ssMarketStoreId > 0
        ? \App\Support\Commerce\MarketDirectory::activeForStore($ssMarketStoreId)
        : collect();
    $ssCurrentMarket = $ssMarketStoreId > 0 ? \App\Support\Commerce\ShopperMarket::current($ssMarketStoreId) : null;
    $ssMarketSlug = $store->slug ?? request()->route('storeSlug');
@endphp

@if (count($ssMarkets) > 1 && $ssMarketSlug)
    <form method="POST"
          action="{{ route('storefront.market.choose', $ssMarketSlug) }}"
          class="ss-market-switcher"
          data-ss-market-switcher>
        @csrf

        <label class="ss-market-switcher__label" for="ss-market-select">{{ __('Region') }}</label>

        <select class="ss-market-switcher__select"
                id="ss-market-select"
                name="market_id"
                aria-describedby="ss-market-hint">
            @foreach ($ssMarkets as $ssMarket)
                <option value="{{ $ssMarket->id }}" {{ (int) $ssCurrentMarket === (int) $ssMarket->id ? 'selected' : '' }}>{{ $ssMarket->name }}</option>
            @endforeach
        </select>

        <button type="submit" class="ss-market-switcher__submit">{{ __('Apply') }}</button>

        <span class="ss-market-switcher__hint" id="ss-market-hint">{{ __('Prices and availability are shown for the region you choose.') }}</span>
    </form>

    <script>
        /* Submit on change, so a shopper who changes the region does not have to find the button.
           The button stays in the markup and keeps working with scripting off; this only removes a
           step. Guarded on the elements existing, because a theme may not include this partial. */
        (function () {
            var form = document.querySelector('[data-ss-market-switcher]');
            if (!form) { return; }
            var select = form.querySelector('select[name="market_id"]');
            if (!select) { return; }
            select.addEventListener('change', function () { form.submit(); });
        })();
    </script>

    <style>
        /* Logical properties only: this control sits in a header that mirrors in RTL. Every colour
           comes from a design-system token with a fallback, so it re-themes with the page rather
           than painting one fixed pair -- the dark-mode defect this project measured was exactly a
           control that did not. */
        .ss-market-switcher {
            display: inline-flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 0.4rem;
            margin-inline-start: 0.25rem;
        }
        .ss-market-switcher__label {
            margin: 0;
            font-size: 0.875rem;
            color: var(--ss-fg-muted, #5a6373);
            white-space: nowrap;
        }
        .ss-market-switcher__select {
            /* 2.75rem = 44px: the minimum target this project's accessibility harness checks. */
            min-block-size: 2.75rem;
            max-inline-size: 12rem;
            padding-block: 0.35rem;
            padding-inline: 0.6rem;
            border: 1px solid var(--ss-border, #d8dce2);
            border-radius: var(--ss-radius-md, 0.5rem);
            background: var(--ss-surface, #fff);
            color: var(--ss-fg, #1a1d23);
            font-size: 0.9375rem;
        }
        .ss-market-switcher__select:hover { background: var(--ss-surface-hover, #f2f4f7); }
        .ss-market-switcher__select:focus-visible,
        .ss-market-switcher__submit:focus-visible {
            outline: var(--ss-focus-width, 2px) solid var(--ss-focus-ring, #4f77c0);
            outline-offset: var(--ss-focus-offset, 2px);
        }
        .ss-market-switcher__submit {
            min-block-size: 2.75rem;
            padding-block: 0.35rem;
            padding-inline: 0.75rem;
            border: 1px solid var(--ss-border, #d8dce2);
            border-radius: var(--ss-radius-md, 0.5rem);
            background: var(--ss-surface, #fff);
            color: var(--ss-fg, #1a1d23);
            font-size: 0.9375rem;
            cursor: pointer;
        }
        .ss-market-switcher__submit:hover { background: var(--ss-surface-hover, #f2f4f7); }
        /* The hint is read by assistive technology through `aria-describedby`; it must not occupy
           layout in a header. It is NOT `display:none`, which would take it out of the
           accessibility tree and make the description it carries unreachable. */
        .ss-market-switcher__hint {
            position: absolute;
            inline-size: 1px; block-size: 1px;
            margin: -1px; padding: 0; border: 0;
            overflow: hidden; white-space: nowrap;
            clip-path: inset(50%);
        }
    </style>

@endif
