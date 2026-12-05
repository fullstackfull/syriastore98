{{--
    `PRICE-006` — HOW THIS PRICE WAS REACHED, rendered into the product quick-preview panel.

      `PRICE-006`  معاينة السعر النهائي وشرح طريقة حسابه.
                   — *Preview the final price and explain how it was calculated*

    THE FIGURES ARE NOT COMPUTED HERE. `App\Services\Commerce\PriceExplanation` asks the shipped
    pricing engine what one unit costs today and then checks that its own components sum to that
    answer; this file only presents what it returned. A second arithmetic here would be a second
    pricing engine, which `PRICE-001` exists to prevent.

    WHY THE UNRECONCILED CASE LEADS RATHER THAN HIDES. When the components do not account for the
    engine's price the service appends an `unexplained` component and says in its own words that
    the breakdown *"must not be presented as the reason for the price"*. Hiding the rows would
    leave a merchant with a figure and no indication that anything is missing, so the warning comes
    FIRST and the rows stay visible beneath it. The one thing this file never does is present an
    unreconciled breakdown as the explanation.

    BIDI: `<bdi>` ON EVERY NUMERIC RUN, never `dir="ltr"` on a block — `customer/
    loyalty-history.blade.php` records why, and a SIGNED figure is exactly its worst case: in an
    RTL paragraph an unisolated `−8.00` can render with the minus at the wrong end, which inverts
    a discount into a surcharge. Every amount below is in a `<bdi>` and carries its own sign.

    EVERY STRING GOES THROUGH `__()` AND HAS AN ARABIC ENTRY. A missing entry returns the English
    string, so the Arabic panel renders perfectly, in the right direction, with English words in
    it — HTTP 200 and no log line.

    THE CURRENCY IS THE PRODUCT'S STORE'S. `currency_format_with_sym()` takes the store as its
    SECOND argument and both money slots here omitted it until 2026-12-05, so for the platform
    operator — the one principal the gate admits whose own store differs from the product's — the
    symbol resolved from the CALLER's settings and was printed over another store's figures
    (measured: `OPERATOR-SYM100.00` on a merchant's product). The sibling value the handler passes
    into this panel, `outOfStockThreshold`, already reads `getAdminAllSetting(null,
    $product->store_id)` for the same reason. It does not make the operator see the merchant's
    symbol: `getAdminAllSetting()`'s signed-in branch filters by `created_by` too, so the operator
    gets the platform default. What it stops is the caller's currency being asserted over somebody
    else's prices.
--}}
@php
    $ssExplained = is_array($priceExplanation ?? null) && isset($priceExplanation['components'])
        && is_array($priceExplanation['components']);
    $ssReconciled = $ssExplained && ! empty($priceExplanation['reconciled']);
    $ssNoteText = \App\Services\Commerce\PriceExplanation::noteText();
@endphp

<section class="ss-order-preview__totals ss-price-explanation"
         aria-labelledby="ss-product-preview-explanation">
    <h3 id="ss-product-preview-explanation" class="ss-order-preview__h">
        {{ __('How this price was reached') }}
    </h3>

    @if (! $ssExplained)
        {{-- The honest line. `panelPriceExplanation()` returns null when the store or the engine
             cannot be resolved, and a merchant is better served by being told so than by an
             empty heading. --}}
        <x-ss.help>{{ __('The final price could not be calculated for this product, so no breakdown is shown.') }}</x-ss.help>
    @else
        <dl class="ss-order-preview__totalgrid">
            <div>
                <dt>{{ __('A shopper pays now, per unit') }}</dt>
                <dd><strong><bdi>{{ currency_format_with_sym($priceExplanation['unit_charged'], $product->store_id) }}</bdi></strong></dd>
            </div>
        </dl>

        @unless ($ssReconciled)
            <x-ss.help :title="__('This breakdown is incomplete')">
                {{ __('The amounts below do not add up to the price the pricing engine returned, so they must not be relied on as the reason for the price.') }}
            </x-ss.help>
        @endunless

        <dl class="ss-order-preview__totalgrid ss-price-explanation__components">
            @foreach ($priceExplanation['components'] as $ssComponent)
                @php
                    $ssAmount = (float) ($ssComponent['amount'] ?? 0);
                    /* U+2212 MINUS SIGN, not a hyphen: a hyphen in a currency run is read as
                       punctuation by a screen reader and is narrower than the plus. */
                    $ssSign = $ssAmount < 0 ? '−' : ($ssAmount > 0 ? '+' : '');
                @endphp
                <div>
                    <dt>{{ $ssComponent['label'] ?? '' }}</dt>
                    <dd>
                        <bdi>{{ $ssSign }}{{ currency_format_with_sym(abs($ssAmount), $product->store_id) }}</bdi>
                        @if (! empty($ssComponent['detail']))
                            <x-ss.help>{{ $ssComponent['detail'] }}</x-ss.help>
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>

        @if (! empty($priceExplanation['notes']))
            <x-ss.help :title="__('What this figure does and does not include')">
                @foreach ($priceExplanation['notes'] as $ssNote)
                    <p class="ss-price-explanation__note">{{ $ssNoteText[$ssNote] ?? $ssNote }}</p>
                @endforeach
            </x-ss.help>
        @endif
    @endif
</section>
