{{--
    GAP-192 / SAAS-007 — THE PLATFORM'S OWN REVENUE, KEPT APART FROM MERCHANT SALES.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references, so a view written in the component
    shape renders perfect chrome, HTTP 200 and an EMPTY content area — measured, in all four
    language/theme combinations. tests/Unit/Ui/SlotLayoutViewsRenderTest fails on that shape.

    THE SEPARATION IS THE REQUIREMENT, so this screen says what it is NOT twice: once in the margin
    rail, where it names the other screen that holds merchant sales, and once beside the receipts
    table, where an operator might otherwise read a plan payment as a shopper's payment. The two
    must never be added, and neither must the per-currency rows be added to each other.

    NOTHING HERE COMPUTES, FORMATS OR ROUNDS. Every figure, period, hint and bucket count comes
    from `SaasRevenueFigures`. In particular the per-currency receipt rows must never be totalled:
    converting between them needs the exchange rate on each payment's own date, which this schema
    does not record anywhere.

    NOT TAILWIND. The merchant admin is Blade plus the vendored Bootstrap 5 WorkDo theme plus
    `public/css/store-syria-ds.css`; `@vite` appears in zero views and there is no build.

    BILINGUAL BY CONSTRUCTION: every string is `__()` and direction comes from the layout's own
    `dir`. There is no hard-coded direction and no directional margin in this file.

    -----------------------------------------------------------------------------------------------
     P06-06 — RECOMPOSED AS A REGISTER, 2026-12-18, AND NO FIGURE IS TOUCHED
    -----------------------------------------------------------------------------------------------

    THIS SCREEN WAS A VERTICAL STACK of equal-weight full-width rows. It now follows the same
    register composition as the other operator surfaces (`tests/Unit/Ui/OperatorRegisterComposition`
    `Test`): the design-system layer first and the premium operator layer second (order decides at
    equal specificity), a page subtitle, the three recurring-revenue figures as a ruled stats band,
    the four record sections (where the figures come from, every subscription by kind, plan payments
    received, and what is left out) in a work column beside a "What this screen is for" margin rail
    that holds the separation statement and the cross-link to merchant sales — demoted from the top
    of the page, not deleted.

    THE RECOMPOSE IS PRESENTATIONAL. Not one `$figures[...]` reference, period, hint, source line,
    bucket row, receipts table, caption or caveat is changed — the three `<x-ss.stat>` tiles keep
    their hints (so `StatHintIsVisibleTest` counts the same three), and the subscription-kind
    section still precedes "Plan payments received" so `PlatformRevenueScreenTest`'s region slice
    still finds the kinds in it. This screen hand-writes no `.ss-card`; its surfaces are the design
    system's tables and definition lists, which carry their own padding.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Platform revenue') }}
@endsection

@section('page-subtitle')
    {{ __('What merchants pay Store Syria to run their stores — kept apart from what shoppers pay merchants, which is a different kind of money and is reported on its own screen.') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Platform revenue') }}
    </li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')
    @include('layouts.includes.store-syria-premium-operator')

<div class="ss-scope ss-op">

    {{-- THE RULED HEAD: recurring revenue, the two figures the recovered requirement names by
         abbreviation, plus the paying-merchant count. Every tile keeps its period and its hint. --}}
    <x-ss.stats class="ss-op-band" :label="__('Recurring revenue')">
        <x-ss.stat :label="__('MRR (monthly recurring revenue)')"
                   :value="$figures['recurring']['mrr']['value']"
                   :period="$figures['recurring']['mrr']['period']"
                   :hint="$figures['recurring']['mrr']['hint']" />

        <x-ss.stat :label="__('ARR (annual recurring revenue)')"
                   :value="$figures['recurring']['arr']['value']"
                   :period="$figures['recurring']['arr']['period']"
                   :hint="$figures['recurring']['arr']['hint']" />

        <x-ss.stat :label="__('Paying merchants')"
                   :value="$figures['recurring']['subscribers']['value']"
                   :period="$figures['recurring']['subscribers']['period']"
                   :hint="$figures['recurring']['subscribers']['hint']" />
    </x-ss.stats>

    <p class="ss-stat__hint">
        {{ __('Plan prices carry no currency of their own in this product: `plans.price` is a bare number, so these figures are denominated in the platform currency setting, shown as :currency.', ['currency' => $figures['currency']]) }}
    </p>

    @if ($figures['disclosures']['inactive_contributors'] > 0)
        <p class="ss-stat__hint">
            {{ __('Of the subscriptions counted above, :count belong to merchant accounts that are currently switched off. They are counted because the subscription record is what this product bills on; whether a disabled account should still be charged is not a question this screen answers.', ['count' => $figures['disclosures']['inactive_contributors']]) }}
        </p>
    @endif

    <div class="ss-op__split">
        <div class="ss-op__main">

            {{--
                WHERE EVERY FIGURE ON THIS SCREEN WAS READ FROM -- ANA-008, clause (d).

                The requirement is "document metric definitions AND THEIR SOURCES", and the matrix
                records (d) as the clause still entirely unmet across the product: not one rendered
                string said which table, column or record a figure comes from. The figures here
                already said what they MEAN; this block says where they came from.

                IT IS THIS SCREEN'S OWN BUSINESS AND NOT A BORROWED REQUIREMENT. What makes platform
                revenue and merchant sales two kinds of money is that they are read from different
                records. A disclaimer asks to be believed; a source can be checked, so this is how
                an operator verifies the separation rather than trusting the rail.

                EVERY SENTENCE COMES FROM THE PRODUCER. Nothing here names a table on its own
                authority -- a source statement written in the view would be a second claim about
                the query, free to drift from it, which is the one way a source line is worse than
                none.

                A DEFINITION LIST, because that is what this is: each figure, then where it came
                from. The figure names are the same strings as the tiles above, so the two read as
                one statement.

                IT MUST PRECEDE "Every subscription, by kind", which must precede "Plan payments
                received": `PlatformRevenueScreenTest` slices the body between those two headings to
                prove the subscription kinds render inside the kind table, and this list carries the
                literal "Plan payments received" in its own `<dt>`s. Kept first, so the first
                "Plan payments received" after the kind heading is the receipts section, not this.
            --}}
            <section class="ss-op-section" aria-labelledby="ss-op-revenue-sources">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-revenue-sources">{{ __('Where these figures come from') }}</h2>
                </div>

                <p class="ss-muted mb-3">
                    {{ __('Each figure on this screen, and the records it was read from. Platform revenue and merchant sales are separated because they are read from different records, so this is where that separation can be checked rather than taken on trust.') }}
                </p>

                <dl class="ss-stat__hint">
                    <dt>{{ __('MRR (monthly recurring revenue)') }}</dt>
                    <dd class="mb-2">{{ $figures['recurring']['mrr']['source'] }}</dd>

                    <dt>{{ __('ARR (annual recurring revenue)') }}</dt>
                    <dd class="mb-2">{{ $figures['recurring']['arr']['source'] }}</dd>

                    <dt>{{ __('Paying merchants') }}</dt>
                    <dd class="mb-2">{{ $figures['recurring']['subscribers']['source'] }}</dd>

                    {{-- The SAME heading strings as the two receipts sections below, so the source
                         and the figure it describes read as one statement rather than two labels
                         for one thing. --}}
                    <dt>{{ __('Plan payments received, all time') }}</dt>
                    <dd class="mb-2">{{ $figures['receipts']['all_time']['source'] }}</dd>

                    <dt>{{ __('Plan payments received, recently') }}</dt>
                    <dd class="mb-0">{{ $figures['receipts']['recent']['source'] }}</dd>
                </dl>
            </section>

            {{--
                THE POPULATION THE FIGURE WAS TAKEN FROM. Every subscription that is not a live
                recurring one, counted by name — so an owner can see what a different rule would
                move instead of having to trust a SUM. This table is the whole of this slice's
                refusal to invent a commercial policy.
            --}}
            <section class="ss-op-section" aria-labelledby="ss-op-revenue-kinds">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-revenue-kinds">{{ __('Every subscription, by kind') }}</h2>
                </div>

                <p class="ss-muted mb-3">
                    {{ __('The first two rows are the ones in the figures above. The rest are not, and each row says why.') }}
                </p>

                {{-- `P05-17` -- RESPONSIVE PREMIUM DASHBOARDS. Every figure table on this screen is on the
                     design system's own table vehicle: `.ss-table` for the typography and `.ss-table--stack` so
                     `observeStackedTables()` + `labelTableCells()` turn each row into a labelled card below the
                     breakpoint, instead of a 1,200px grid scrolling sideways inside a 316px wrapper. The wrapper
                     also carries `.ss-table-wrap`, whose `position: relative` is the containing block that
                     `.ss-visually-hidden`'s docblock requires of any new scrolling component holding one (GAP-378;
                     Bootstrap's own `.table-responsive` is deliberately left alone because the 70 vendored
                     modules' action dropdowns rely on escaping it -- there are none on this screen, which is why
                     it is safe here).

                     A LABEL/VALUE TABLE DOES NOT GET `--stack`: `labelTableCells()` reads a cell's label from
                     `thead tr`, and a table whose rows are `<th scope="row">` label + value has no column
                     headings, so stacking it would produce cards of unlabelled values. Pinned in both directions
                     by `tests/Unit/Ui/EveryTableIsOnATableVehicleTest`. --}}
                <div class="table-responsive ss-table-wrap">
                    <table class="table ss-table ss-table--stack">
                        <caption class="ss-visually-hidden">
                            {{ __('Merchant subscriptions grouped by kind, with the reason each kind is or is not part of recurring revenue.') }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Kind') }}</th>
                                <th scope="col">{{ __('Merchants') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($figures['buckets'] as $bucket)
                                <tr>
                                    <th scope="row">{{ $bucket['label'] }}</th>
                                    <td>{{ $bucket['count'] }}</td>
                                </tr>
                                <tr>
                                    <td colspan="2" class="ss-stat__hint">{{ $bucket['hint'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            {{--
                WHAT WAS ACTUALLY COLLECTED, per currency, in two windows. A TABLE and not a tile
                because the number of currencies is however many the platform has charged in, and
                because there is deliberately no total. ONE section in source, two at runtime; the
                `aria-labelledby`/id carry `$window` so the two iterations do not share an id.
            --}}
            <section class="ss-op-section" aria-labelledby="ss-op-revenue-receipts">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-revenue-receipts">{{ __('Plan payments received') }}</h2>
                </div>

                @foreach (['all_time' => __('Plan payments received, all time'), 'recent' => __('Plan payments received, recently')] as $window => $heading)
                    <div class="mb-4">
                        <h3 class="h6 mb-1" id="ss-op-revenue-receipts-{{ $window }}">{{ $heading }}</h3>

                        <p class="ss-muted mb-3">
                            {{ __('Period') }}: {{ $figures['receipts'][$window]['period'] }}
                        </p>

                        @if ($figures['receipts'][$window]['rows'] === [])
                            <p>{{ __('Not available') }}</p>
                        @else
                            <div class="table-responsive ss-table-wrap">
                                <table class="table ss-table ss-table--stack" aria-labelledby="ss-op-revenue-receipts-{{ $window }}">
                                    <caption class="ss-visually-hidden">
                                        {{ __('Plan payments received, one row per currency. The rows are not added together.') }}
                                    </caption>
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('Currency') }}</th>
                                            <th scope="col">{{ __('Received') }}</th>
                                            <th scope="col">{{ __('Payments') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($figures['receipts'][$window]['rows'] as $row)
                                            <tr>
                                                <th scope="row">{{ $row['currency'] }}</th>
                                                <td>{{ $row['amount'] }}</td>
                                                <td>{{ $row['orders'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        <p class="ss-stat__hint">{{ $figures['receipts'][$window]['hint'] }}</p>
                    </div>
                @endforeach
            </section>

            {{-- WHAT THE RECEIPTS FIGURE LEAVES OUT, counted rather than implied. --}}
            <section class="ss-op-section" aria-labelledby="ss-op-revenue-excluded">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-revenue-excluded">{{ __('Payments the figures above leave out') }}</h2>
                </div>

                <div class="table-responsive ss-table-wrap">
                    <table class="table ss-table ss-table--stack">
                        <caption class="ss-visually-hidden">
                            {{ __('Plan payments excluded from the received figures, with the reason for each.') }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Excluded') }}</th>
                                <th scope="col">{{ __('Payments') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <th scope="row">{{ __('Refunded') }}</th>
                                <td>{{ $figures['receipts']['excluded']['refunded'] }}</td>
                            </tr>
                            <tr>
                                <td colspan="2" class="ss-stat__hint">
                                    {{ __('Marked refunded, so the platform gave the money back. Counting these would overstate what it kept.') }}
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">{{ __('Not settled') }}</th>
                                <td>{{ $figures['receipts']['excluded']['unsettled'] }}</td>
                            </tr>
                            <tr>
                                <td colspan="2" class="ss-stat__hint">
                                    {{ __('Pending, rejected or failed. The payment status column is free text written by about fifty gateway handlers in several spellings, so the settled set is re-derived from those files by a test rather than assumed.') }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

        </div>

        {{-- THE MARGIN RAIL: what this screen is, and the separation it exists to keep. Both lines
             were the first and widest block on the page before this recompose; they are demoted,
             not deleted, so every "the separation is stated" assertion still finds its sentence and
             its cross-link. --}}
        <aside class="ss-op__rail" aria-label="{{ __('About this screen') }}">
            <div>
                <h2 class="ss-op-note__title">{{ __('What this screen is for') }}</h2>

                <p class="ss-op-note__body">
                    {{ __('What merchants pay Store Syria. This is NOT what shoppers pay merchants: merchant sales and gross merchandise value are a different kind of money, in different currencies, and are reported separately on the platform analytics screen.') }}
                </p>

                <p class="ss-op-note__body">
                    <a class="ss-breadcrumb__link" href="{{ route('platform.analytics') }}">
                        {{ __('Merchant sales across all stores') }}
                    </a>
                </p>
            </div>
        </aside>
    </div>
</div>
@endsection
