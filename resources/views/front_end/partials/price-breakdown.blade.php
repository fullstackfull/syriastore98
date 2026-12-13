{{--
    `PRICE-006` — HOW THIS PRICE IS MADE UP, shown to the SHOPPER.
    =========================================================================================

    Owner ruling 2026-12-13: *"The owner explicitly authorizes shopper-facing price
    explanations. Display a clear, bilingual explanation of: Original selling price. Applicable
    discounts. Actual coupon savings. Taxes. Shipping charges. Final payable amount."*

    ONE PARTIAL FOR THREE SURFACES — the product page, the cart summary and the checkout
    summary — because three copies of a money panel is three places for them to drift apart,
    and the checkout one is the last thing a shopper reads before paying.

    -----------------------------------------------------------------------------------------
    THIS FILE DECIDES NOTHING AND REDACTS NOTHING. THAT IS THE DESIGN.
    -----------------------------------------------------------------------------------------
    `App\Services\Commerce\ShopperPriceExplanation` is handed the server's own figures, projects
    them into a CLOSED vocabulary of six row codes, and withdraws the whole breakdown when the
    rows do not add up to the amount being charged. The ruling's prohibitions — merchant costs,
    margins, confidential pricing rules, customer-segment definitions, internal commercial
    configuration — are enforced THERE, not here, so a fourth surface that renders
    `$ssPriceBreakdown['rows']` cannot leak one by forgetting to strip it. There is deliberately
    no `@if` here that hides a field: nothing arrives that would need hiding.

    NO ARITHMETIC EITHER. Not one `+` on a money value below. `PRICE-001` exists to stop a second
    pricing engine appearing, and a template that adds two of the server's numbers together to
    get a third is one. Every figure printed is a figure the service returned.

    -----------------------------------------------------------------------------------------
    WHY AN UNRECONCILED BREAKDOWN RENDERS AS NOTHING AT ALL
    -----------------------------------------------------------------------------------------
    The merchant panel (`product/partials/price_explanation.blade.php`) shows its rows beside a
    warning when they do not reconcile, because a merchant can act on the discrepancy. A shopper
    cannot. A breakdown that disagrees with the figure on the pay button is the screen they will
    quote back when the card is charged something else, so the service returns no rows and this
    renders nothing — the price itself is still shown by the surface, unchanged.

    -----------------------------------------------------------------------------------------
    BIDI: `<bdi>` ON EVERY NUMERIC RUN, never `dir="ltr"` on a block
    -----------------------------------------------------------------------------------------
    `customer/loyalty-history.blade.php` records why, and a SIGNED figure is its worst case: in
    an RTL paragraph an unisolated `−8.00` can render with the minus at the wrong end, which
    inverts a discount into a surcharge. Every amount below is in a `<bdi>` and carries its own
    sign, written with U+2212 MINUS SIGN rather than a hyphen — a hyphen in a currency run is
    narrower than the plus and is read as punctuation by a screen reader.

    -----------------------------------------------------------------------------------------
    THE CURRENCY IS THE STORE'S, PASSED AS THE SECOND ARGUMENT
    -----------------------------------------------------------------------------------------
    `currency_format_with_sym()` takes the store as its SECOND argument and resolves the
    CALLER's settings when it is omitted. The merchant panel shipped without it and printed the
    operator's symbol over a merchant's figures (measured: `OPERATOR-SYM100.00`). The store id
    comes from the service's own payload rather than from a view variable, so it is the store
    the figures were computed for and not whichever `$store` happens to be in scope.

    -----------------------------------------------------------------------------------------
    COLOUR IS DESIGN-SYSTEM CLASSES, NOT TAILWIND UTILITIES
    -----------------------------------------------------------------------------------------
    The storefront loads the Tailwind RUNTIME JIT CDN, so a utility is injected after the theme
    stylesheet and wins on source order; `storefront-appearance.css` re-points only a FIXED set
    of utilities at tokens. A panel built from an unmapped utility stays light on a dark page
    while looking perfect in every light-mode check. `.ss-pricebreak` is the design system's own
    and re-themes with `[data-ss-theme="dark"]`. The only Tailwind class used is a block-axis
    margin, which is neither a colour nor direction-sensitive.

    @param array $ssPriceBreakdown  ShopperPriceExplanation::forProductLine()/forBasket()
    @param string|null $ssPriceBreakdownTitle  optional override for the disclosure label
--}}
@php
    $ssBreak = is_array($ssPriceBreakdown ?? null) ? $ssPriceBreakdown : [];
    $ssBreakRows = is_array($ssBreak['rows'] ?? null) ? $ssBreak['rows'] : [];
    $ssBreakStoreId = $ssBreak['store_id'] ?? null;
    $ssBreakNoteText = \App\Services\Commerce\ShopperPriceExplanation::noteText();
    /* The disclosure needs an id for `aria-describedby` and there can be more than one panel on
       a page (a product line and a basket), so it carries the scope and the store. */
    $ssBreakId = 'ss-pricebreak-' . ($ssBreak['scope'] ?? 'x') . '-' . (int) $ssBreakStoreId;
@endphp

@if (! empty($ssBreak['reconciled']) && $ssBreakRows !== [])
    <details class="ss-pricebreak mt-4" id="{{ $ssBreakId }}">
        <summary class="ss-pricebreak__toggle">
            <span>{{ $ssPriceBreakdownTitle ?? __('How this price is made up') }}</span>
            <svg class="ss-pricebreak__chevron" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                 stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="m6 9 6 6 6-6" />
            </svg>
        </summary>

        <div class="ss-pricebreak__body">
            <dl class="ss-pricebreak__rows">
                @foreach ($ssBreakRows as $ssRow)
                    @php
                        $ssAmount = (float) ($ssRow['amount'] ?? 0);
                        $ssKind = (string) ($ssRow['kind'] ?? '');
                        /* U+2212 MINUS SIGN. A saving is printed as a negative amount so the
                           column really adds up to the total beneath it; the label says what it
                           is, so the sign is not the only carrier of the meaning. */
                        $ssSign = $ssAmount < 0 ? "\u{2212}" : '';
                        $ssIsTotal = $ssKind === \App\Services\Commerce\ShopperPriceExplanation::KIND_TOTAL;
                        $ssIsAside = $ssKind === \App\Services\Commerce\ShopperPriceExplanation::KIND_DISCLOSURE;
                        $ssModifier = $ssIsTotal ? '--total' : ($ssIsAside ? '--aside' : '');
                    @endphp
                    <dt class="ss-pricebreak__key{{ $ssModifier ? ' ss-pricebreak__key' . $ssModifier : '' }}">
                        {{-- A disclosure row is a qualification of the total, not another addend,
                             so it says so in words as well as in its smaller type. --}}
                        {{ $ssIsAside ? __('of which tax') : ($ssRow['label'] ?? '') }}
                    </dt>
                    <dd class="ss-pricebreak__val{{ $ssModifier ? ' ss-pricebreak__val' . $ssModifier : '' }}">
                        <bdi>{{ $ssSign }}{{ currency_format_with_sym(abs($ssAmount), $ssBreakStoreId) }}</bdi>
                    </dd>
                @endforeach
            </dl>

            @if (! empty($ssBreak['notes']))
                <ul class="ss-pricebreak__notes">
                    @foreach ($ssBreak['notes'] as $ssNote)
                        {{-- Prose only. A note code with no sentence is DROPPED rather than
                             printed raw: `breakdown_unavailable` on a shopper's screen is worse
                             than silence, and the service's own test asserts every code it can
                             emit has prose, so a dropped note means that test has regressed. --}}
                        @if (! empty($ssBreakNoteText[$ssNote]))
                            <li>{{ $ssBreakNoteText[$ssNote] }}</li>
                        @endif
                    @endforeach
                </ul>
            @endif
        </div>
    </details>
@endif
