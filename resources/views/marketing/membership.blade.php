{{--
    THE SHOPPER'S MEMBERSHIP PAGE. MKT-005 / GAP-191.

    Self-contained for the same reasons as the unsubscribe and preference-centre pages beside it: there
    are FOUR copies of front_end/layouts/app.blade.php (one per theme plus the fallback) and a
    layout-level change must be made four times, the `<x-*-layout>` slot shape renders NOTHING under
    this project's @yield layouts (pinned by SlotLayoutViewsRenderTest), and a shopper reading what
    their membership gives them should not depend on which theme their shop happens to resolve. Only
    the stylesheet is shared, through the same partial.

    DIRECTION FOLLOWS THE LANGUAGE, not the admin's SITE_RTL toggle: every string here comes from __(),
    so the text really is in the active locale and the direction has to match it. `themelanguage` sets
    that locale on storefront routes.

    IT PRINTS TWO STRINGS THE MERCHANT WROTE FOR SHOPPERS AND NOTHING THE MERCHANT WROTE FOR
    THEMSELVES. The controller is handed `['name' => ..., 'benefit' => ...]` by
    ProgrammeTier::publicPayload() -- never the segment model -- so the internal segment name, its
    kind, its rule and its thresholds are not in scope on this page at all. That is the owner's ruling
    that a shopper-facing surface must not disclose customer-segment definitions, enforced by what the
    view can reach rather than by what it remembers not to print. Both values go through {{ }}: they
    are merchant-entered text and this page is read by a shopper.

    THREE STATES, AND THEY SAY DIFFERENT THINGS, because "this shop has no programme", "you are not in
    a tier" and "you are in this tier" are three facts and collapsing any two of them misleads.
--}}
@php
    $locale = app()->getLocale();
    $isRtl = in_array($locale, ['ar', 'he', 'fa', 'ur'], true);
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $isRtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- A page about one named person's standing with one shop is not for a search index. --}}
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('Your membership') }}</title>
    @include('marketing.partials.page-styles')
</head>
<body>
    <main class="ss-card">
        <h1>{{ __('Your membership') }}</h1>

        @if (! $programmeExists)
            <p class="ss-muted">{{ __('This shop does not run a membership programme.') }}</p>
        @elseif ($tier === null)
            {{-- IN A PROGRAMME THAT EXISTS, AND IN NONE OF ITS TIERS. The page says that and stops:
                 saying WHY would mean printing the rule, which is exactly what may not be shown. --}}
            <p>{{ __('You are not in a membership tier at the moment.') }}</p>
            <p class="ss-muted">{{ __('Tiers are reviewed as you shop, so this can change.') }}</p>
        @else
            <p class="ss-muted">{{ __('Your tier') }}</p>
            <p><span class="ss-contact">{{ $tier['name'] }}</span></p>

            @if ($tier['benefit'] !== '')
                <p>{{ $tier['benefit'] }}</p>
            @endif
        @endif

        @if ($points !== null)
            {{-- The shopper's OWN points, on their own page. `null` means no programme is paying
                 anybody here, and is deliberately not rendered as 0 -- a zero reads as a balance that
                 has been spent (GAP-965 is the same distinction one screen along). --}}
            <p class="ss-note">{{ __('Loyalty points') }}: <span class="ss-contact">{{ (int) $points }}</span></p>
        @endif

        {{-- THE PAGE LINKS TO ITSELF so that a shopper who arrives from an e-mail can bookmark it, and
             so that a reachability check has something to find. The slug is echoed back out of the
             CURRENT route, which is safe here for the one reason that matters: it decides nothing.
             The handler never reads it -- the store is `$customer->store_id` -- so this href points
             at the page the shopper is already on and cannot aim the next request at another tenant.
             A slug from the request may be printed; it may not be believed. --}}
        <p class="ss-muted ss-note">
            <a href="{{ route('marketing.membership.show', request()->route('storeSlug')) }}">{{ __('Refresh this page') }}</a>
        </p>
    </main>
</body>
</html>
