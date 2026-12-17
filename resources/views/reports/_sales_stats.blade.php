{{--
    The six sales figures, shared by the two order-report bodies.
    =============================================================================================

    `order_chart_data` and `order_bar_chart_data` render the SAME six numbers from the SAME
    handler data — one as plain cards, one as cards with icon buttons — and each had its own copy
    of the markup, so each carried the same two defects independently: no period on any figure
    (two of them LABELLED "in this period" with no period named), and the order COUNT and item
    COUNT printed with the currency symbol glued on, so "$7" meant seven orders.

    One copy, so the next fix lands on both.

    `P05-05`. THE FOUR MONEY TILES CARRY THE CURRENCY DISCLOSURE AND THE TWO COUNTS DO NOT.

    `$currency` below is the store's single configured SYMBOL, and the figures behind it were
    accumulated over every order in the window whatever currency it was taken in -- so a store that
    had taken 100 USD and 5,000 EUR read `$5100`, which is not an amount of anything.
    `ReportCurrencyNarrowing` now narrows the four money figures to the store's own currency, and
    `$moneyNote` is that decision in words: which currency the figures are in, what was left out,
    and what was folded in. It is appended to each money tile's OWN hint so the sentence stands
    beside the figure it qualifies; a count has no denomination and gets nothing.

    `?? ''` BECAUSE THIS PARTIAL HAS FOUR INCLUDERS AND ONE OF THEM MAY NOT PASS IT. The two chart
    handlers do; a future includer that does not gets the tiles exactly as they read before this
    slice rather than a 500. `SalesStatsPassesItsCollectionFigureTest` is the guard that stops an
    includer silently dropping a figure, and it covers this the same way.
--}}
@php($moneyNote = trim((string) ($moneyNote ?? '')))
@php($withCurrencyNote = fn (string $hint) => trim($hint.' '.$moneyNote))
{{-- GAP-1438 residual (ii). THE ITEM-COUNT CAVEAT SITS BESIDE THE ITEM-COUNT TILE, the mirror of
     the currency disclosure above: a count that silently reads an unreadable order as zero items
     is the same shape of defect as a money figure that silently excludes a currency. `?? ''` for
     the same reason the money one has it -- an includer that does not pass it gets the tile exactly
     as it read before this slice, and the note is '' when every order was readable. --}}
@php($itemCountNote = trim((string) ($itemCountNote ?? '')))
@php($withItemCountNote = fn (string $hint) => trim($hint.' '.$itemCountNote))
    <x-ss.stats :label="__('Sales summary')">
        <x-ss.stat :label="__('Order value, including shipping and tax')"
               :value="$currency . (!empty($TotalgrossSale) ? $TotalgrossSale : '0.00')"
               :period="$periodLabel"
               :hint="$withCurrencyNote(\App\Support\Reports\ReportFigureNote::grossOrderValueHint())" />

        <x-ss.stat :label="__('Order value')"
               :value="$currency . (!empty($TotalNetSale) ? $TotalNetSale : '0.00')"
               :period="$periodLabel"
               :hint="$withCurrencyNote(\App\Support\Reports\ReportFigureNote::orderValueHint())" />

        {{-- COUNTS, so no currency symbol. --}}
        {{-- ANA-007(h). THE ONE TILE ON THIS CARD WITH NO DEFINITION, while the identically
             named `/analytics` tile had one -- which is the state that row calls out: the same
             word naming the same quantity, defined on one screen and not the other. The sentence
             is `MerchantAnalyticsFigures`' own, now read from `ReportFigureNote` by both, so
             there is one definition of `Orders` rather than two literals that can drift.
             GAP-217 deliberately did NOT slip this in, because it moves the
             `<x-ss.stat>` hint census; that count is updated in the same change. --}}
        <x-ss.stat :label="__('Orders')"
               :value="number_format((int) ($TotalOrder ?? 0))"
               :period="$periodLabel"
               :hint="\App\Support\Reports\ReportFigureNote::ordersPlaced()" />

        {{-- P05-15(4). The qualifier moves to `ReportFigureNote` so the EXPORT can carry the same
             sentence: the product file had no "units ordered, not delivered or paid for" at all,
             and a literal here cannot be read by a handler in another file. --}}
        <x-ss.stat :label="__('Items ordered')"
               :value="number_format((int) ($PurchasedProductItemTotal ?? 0))"
               :period="$periodLabel"
               {{-- GAP-1438 residual (ii). The item-count caveat is appended to this tile's own
                    definition, the way `$moneyNote` is appended to each money tile, so the sentence
                    stands beside the figure it qualifies. --}}
               :hint="$withItemCountNote(\App\Support\Reports\ReportFigureNote::itemsOrdered())" />

        {{-- GAP-217. The only money tile on this card with NO hint at all. Its figure is
             accumulated exactly like the two above it -- `+= (float) $order->delivery_price` off a
             FLOAT column -- so the precision caveat is as true of it, and it had no definition
             either. This is a NEW hint, which is why the <x-ss.stat> census moves. --}}
        <x-ss.stat :label="__('Shipping charged')"
               :value="$currency . (!empty($TotalShippingCharge) ? $TotalShippingCharge : '0.00')"
               :period="$periodLabel"
               :hint="$withCurrencyNote(\App\Support\Reports\ReportFigureNote::shippingChargedHint())" />

        {{-- ANA-005 / D2's fourth figure to reach a screen. It is the ONLY tile on this card that is
             not accumulated in the handler's own loop over `orders`: it reads the entitlement ledger
             through `FinanceLedgerFigures`, dated by the day the money ARRIVED rather than the day the
             order was placed, so it deliberately disagrees with the two order-value tiles above. Its
             own `:period` is passed separately because the assembler REPLACES the card's period when
             the ledger cannot vouch for the whole of it -- printing "This month" over a figure that
             starts mid-month is the defect this slice exists to avoid.

             RENDERED ONLY WHEN THE HANDLER RESOLVED IT. A null is "the question cannot be asked" (no
             current store, or a window the report cannot express), not "no money" -- the unavailable
             case is a tile with a stated reason, which the assembler builds. The guard also keeps a
             future includer of this partial from a 500; `SalesStatsPassesItsCollectionFigureTest`
             is what stops that includer silently dropping the tile instead. --}}
        @if (!empty($collection))
            <x-ss.stat :label="__('Payments received')"
                   :value="$collection['value']"
                   :period="$collection['period']"
                   :hint="$collection['hint']" />
        @endif

        <x-ss.stat :label="__('Coupon value applied')"
               :value="$currency . (!empty($TotalCouponAmount) ? $TotalCouponAmount : '0.00')"
               :period="$periodLabel"
               {{-- GAP-217. This tile already said WHAT it is -- the only money tile here that
                    did -- and still said nothing about its precision. The definition is unchanged;
                    the caveat is appended, from the same source as its neighbours. --}}
               :hint="$withCurrencyNote(\App\Support\Reports\ReportFigureNote::couponValueAppliedHint())" />
    </x-ss.stats>
