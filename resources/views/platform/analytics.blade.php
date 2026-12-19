{{--
    THE PLATFORM OPERATOR'S CROSS-TENANT ANALYTICS SCREEN. P5-7 / ANA-001.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references, so a view written in the component
    shape renders perfect chrome, HTTP 200 and an EMPTY content area — measured, in all four
    language/theme combinations. tests/Unit/Ui/SlotLayoutViewsRenderTest fails on that shape because
    the failure is otherwise invisible.

    EVERY FIGURE AND EVERY CAVEAT COMES FROM PlatformAnalyticsFigures. Nothing here computes,
    formats, rounds or sums. In particular the per-currency rows below are NOT added together, and
    this file must never be "improved" by totalling them: the amounts are in different currencies
    and converting them would need the exchange rate on each order's own date, which this schema does
    not record. The figures class says so in its own hint, beside the number.

    BILINGUAL BY CONSTRUCTION: every string is `__()`, and direction comes from the layout's own
    `dir`. There is no hard-coded ltr/rtl and no directional margin in this file, so the layout
    mirrors with the page.

    -----------------------------------------------------------------------------------------------
     P06-06 — RECOMPOSED AS A REGISTER, 2026-12-18, AND NO FIGURE IS TOUCHED
    -----------------------------------------------------------------------------------------------

    THIS SCREEN WAS A VERTICAL STACK of equal-weight full-width rows, the longest teaching paragraph
    on the page first and the state of the platform below it. It now follows the same register
    composition as the other operator surfaces (`tests/Unit/Ui/OperatorRegisterCompositionTest`):
    the design-system layer first and the premium operator layer second (order decides at equal
    specificity), a page subtitle, the six always-available counts as a ruled stats band, and three
    captioned record sections — money across every store, traffic and channels, and loyalty — in a
    work column beside a "What this screen is for" margin rail that holds the intro, the SAAS-007
    separation statement and the cross-link to platform revenue, demoted from the top of the page,
    not deleted.

    THE RECOMPOSE IS PRESENTATIONAL. Not one `$figures[...]` reference, period, hint, caption,
    disclosure, table or caveat is changed. The six count tiles stay `<x-ss.figure>` carriers
    (GAP-152: a figure and its caveats cannot be separated on the way to the screen), so the band is
    a band of carriers rather than `<x-ss.stat>`s — `OperatorRegisterCompositionTest` accepts a
    `<x-ss.figure>` band tile for exactly this reason, the carrier being a stronger guarantee of the
    period than a hand-written `:period=`, not a weaker one. The money block keeps "Payments
    collected" and the rail keeps "NOT Store Syria", "MRR and ARR" and the `platform.revenue`
    link, so `PlatformRevenueSeparationIsTwoSidedTest` still finds every side of the separation; the
    "Orders by channel" table keeps its own heading so `PlatformAnalyticsScreenTest`'s section slice
    still bounds it. This screen hand-writes no `.ss-card`; its surfaces are the design system's
    tables, definition lists and figure carriers, which carry their own padding.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Platform analytics') }}
@endsection

@section('page-subtitle')
    {{ __('Every store on the platform in one place — each figure carries the period it covers and what it leaves out.') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Platform analytics') }}
    </li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')
    @include('layouts.includes.store-syria-premium-operator')

<div class="ss-scope ss-op">

    {{-- THE RULED HEAD: the counts. These need neither a currency nor the financial record, so they
         are always available. They stay `<x-ss.figure>` carriers, not `<x-ss.stat>`s — see the file
         header and components/ss/figure.blade.php. --}}
    <x-ss.stats class="ss-op-band" :label="__('Across all stores')">
        {{-- GAP-152: the carrier, not three strings -- see components/ss/figure.blade.php. --}}
        <x-ss.figure :label="__('Stores')" :figure="$figures['stores']" />

        <x-ss.figure :label="__('Orders')" :figure="$figures['orders']" />

        {{-- GAP-162 / P05-14, the third counterpart. It sits beside Orders because the two
             share this screen's 30-day window and are the pair conversion would divide --
             which it must not, because `D-N32` leaves conversion's basis unruled. The tile
             states its own coverage: page views were not attributed to stores at all until
             2026-11-20 and nothing backfills them, so the hint names the latest start among
             the stores that have logged one and counts the stores that never have. --}}
        <x-ss.figure :label="__('Page views')" :figure="$figures['visits']" />

        {{-- P05-14, 2026-12-06. IT SITS BETWEEN THE TWO TILES IT DIVIDES, and the comment
             above used to say this screen must not divide them because `D-N32` leaves the
             basis unruled. That reading is corrected rather than reversed: the basis is not
             decided here either, it is the basis the merchant screen has already shipped and
             §13 already defines, and if `D-N32` withdraws the tile it withdraws both. What the
             producer had to solve is the half `D-N32` says nothing about -- a store that has
             never logged a page view contributes no denominator, so its orders are left out of
             the numerator too and the tile counts the stores it left out. --}}
        <x-ss.figure :label="__('Conversion')" :figure="$figures['conversion']" />

        <x-ss.figure :label="__('Buyers')" :figure="$figures['buyers']" />

        {{-- P5-R13. The first of the nine figures the merchant screen had and this one did not.
             It sits beside Buyers because it is the same population seen twice -- how many can
             be recognised again, and how many of those came back -- and its period is the
             LEDGER's intersection rather than the recent window the two tiles above use, which
             is why the tile states its own. --}}
        <x-ss.figure :label="__('Repeat purchase')" :figure="$figures['retention']" />
    </x-ss.stats>

    <div class="ss-op__split">
        <div class="ss-op__main">

            {{--
                MONEY, ACROSS EVERY STORE. Every money figure on this screen, each a table and not a
                tile because the number of currencies is however many the platform's stores use, and
                because there is deliberately no total: see the file header. The order is unchanged.
            --}}
            <section class="ss-op-section" aria-labelledby="ss-op-analytics-money">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-analytics-money">{{ __('Money, across every store') }}</h2>
                </div>

                <p class="ss-muted mb-3">
                    {{ __('What was collected, earned and paid back across the platform — one row per currency and never a single total, because converting between them would need the exchange rate on the date of each order, which this schema does not record.') }}
                </p>

                <x-ss.currency-block :heading="__('Payments collected')"
                                     :caption="__('Payments collected across all stores, one row per currency. The rows are not added together.')"
                                     :measure="__('Collected')"
                                     :block="$figures['payments']" />

                {{--
                    ESTIMATED GROSS PROFIT, ACROSS TENANTS -- GAP-162 / P05-14.

                    ONE ROW PER CURRENCY AND NO TOTAL, exactly as the payments block above. The
                    definition is the merchant screen's own (StoreRevenueMargin, settled only); only
                    the scope is wider. A profit can be NEGATIVE, so each amount keeps the bidi
                    isolate its producer wrapped it in -- an unisolated negative renders as
                    "USD 20.00-" in an Arabic page, which FinanceLedgerFigures records as a measured
                    defect rather than a theory.
                --}}
                <x-ss.currency-block :heading="__('Estimated gross profit')"
                                     :caption="__('Estimated gross profit across all stores, one row per currency. The rows are not added together.')"
                                     :measure="__('Estimated gross profit')"
                                     :block="$figures['profit']" />

                {{--
                    COUPON DISCOUNTS GIVEN, ACROSS TENANTS -- P05-14, 2026-12-06.

                    THE BLOCKER THIS FIGURE WAS DECLARED UNDER WAS THE WRONG FACT. The row recorded
                    it as blocked because `order_coupon_details` carries no `store_id`; the column
                    really is absent, and it is not the gate -- `CouponRedemption::for()` joins from
                    `orders` and takes its tenant predicate from the order, which its own docblock
                    states, and its coverage test already had a cross-tenant branch. See the producer
                    for the whole correction.

                    A TABLE AND NOT A TILE, unlike its merchant twin, for the reason the payments
                    block above gives: a cross-tenant money figure is a set of per-currency amounts
                    and never a total.

                    THE WITHHELD STATE IS THE COMMON ONE AND IS NOT AN ERROR. One store still
                    carrying pre-fix redemption history makes a summed figure carry its errors, so
                    the honest answer across many tenants is usually "we cannot say" -- printed as the
                    words rather than as an empty table, with the reason and the number of stores
                    behind it in the hint.
                --}}
                <x-ss.currency-block :heading="__('Coupon discounts given')"
                                     :caption="__('Coupon discounts given across all stores, one row per currency. The rows are not added together.')"
                                     :measure="__('Discounted')"
                                     :block="$figures['redemptions']" />

                {{--
                    COUPON PERFORMANCE, ACROSS TENANTS -- `P05-10` / `P5-5`, 2026-12-13.

                    THE SAME ROWS AS THE MERCHANT'S PANEL WITH ONE ADDITION, and the addition is
                    `D-N42`'s rule rather than a new one: `coupons` is per store, so two tenants can
                    each own a coupon spelled `SPRING`, and a grouped row MERGES them. An operator
                    reading one amount beside one code would take it for one campaign, so a row
                    covering more than one store says how many -- exactly as the campaign-traffic
                    table below does, from the count the metric itself computes.

                    IT SITS UNDER `Coupon discounts given` BECAUSE ITS ROWS ADD UP TO IT. `byCoupon()`
                    is that figure's own query with a second grouping, which is the whole reason it is
                    a method on `CouponRedemption` and not a class of its own: two answers to one
                    money question is the defect `P4-F120` named.

                    THE WITHHELD STATE IS THE COMMON ONE ACROSS MANY TENANTS AND IS NOT AN ERROR, and
                    it is the SAME withheld block the total shows -- down to the count of stores whose
                    records cannot vouch for the period. A panel that said "we cannot say" for a
                    different reason than the figure it breaks down would be two verdicts on one
                    record.
                --}}
                <x-ss.breakdown :heading="__('Coupon performance')"
                                :column="__('Coupon')"
                                :detail="__('Orders')"
                                :measure="__('Discounted')"
                                :block="$figures['couponPerformance']" />

                {{--
                    THE FIVE FIGURES `D-N35` RELEASED, ACROSS TENANTS -- `P05-14`, 2026-12-13.

                    WHY THEY ARE HERE AT ALL. `P05-14` is *"the SAME metrics across tenants"*, and its
                    own Gap records the operator counterpart being omitted FOUR times: a figure built
                    for the merchant screen and not for this one leaves the operator reading a
                    different book from their merchants. `MerchantAndPlatformFigureParityTest` now
                    declares all five pairs, so neither half can be added again without the other.

                    THE MERCHANT SCREEN'S THREE TILES ARE THREE TABLES HERE, for the reason the
                    payments block at the top of this section gives in full: a cross-tenant money
                    figure is a SET of per-currency amounts and never a total -- `MetricResult::total()`
                    throws on a multi-currency platform by design, because the answer does not exist
                    for want of a historical exchange rate.

                    THE TWO BREAKDOWNS GAIN A THIRD COLUMN the merchant screen does not need. One
                    store sells in one currency, so the merchant's rows are three parts; across
                    tenants a row is a (part, currency) pair, and merging two denominations into one
                    line would be a wrong number rather than a crowded table. `FigureCsv::breakdownRows()`
                    carries the same optional `detail` key, so the file and the screen agree about a
                    row with three parts.

                    THE SCOPES DIFFER BETWEEN THESE FIVE AND THE DIFFERENCE IS DELIBERATE, each
                    producer stating its own reason: §3, §4 and §10 read `store_order_financials`, so
                    they take the ledger's INCLUDED set and the coverage window, exactly as `payments`
                    above; §5 and §6 read `store_wallet_transactions`, where `LedgerCoverage` has
                    nothing to say, so they take every store over the recent window, exactly as
                    `redemptions` above.

                    NOTHING HERE DECIDES ANYTHING. Every amount, row, period and sentence on this page
                    was produced by `PlatformAnalyticsFigures`; this file prints them.
                --}}
                <x-ss.currency-block :heading="__('Value of cancelled orders')"
                                     :caption="__('The value of cancelled orders across all stores, one row per currency. The rows are not added together.')"
                                     :measure="__('Value')"
                                     :block="$figures['cancellations']" />

                <x-ss.currency-block :heading="__('Refunds paid to customers')"
                                     :caption="__('Refunds paid to customers across all stores, one row per currency. The rows are not added together.')"
                                     :measure="__('Refunded')"
                                     :block="$figures['refundsPaid']" />

                <x-ss.currency-block :heading="__('Net money received')"
                                     :caption="__('Net money received across all stores, one row per currency. The rows are not added together.')"
                                     :measure="__('Net')"
                                     :block="$figures['netReceipts']" />

                <x-ss.breakdown :heading="__('Orders still awaiting payment')"
                                :column="__('Why it is outstanding')"
                                :detail="__('Currency')"
                                :measure="__('Amount')"
                                :block="$figures['unpaidOrders']" />

                <x-ss.breakdown :heading="__('Shipping and tax collected')"
                                :column="__('Charge')"
                                :detail="__('Currency')"
                                :measure="__('Collected')"
                                :block="$figures['shippingAndTax']" />
            </section>

            {{--
                TRAFFIC AND CHANNELS, ACROSS EVERY STORE. The rows-shaped figures: orders and visits
                by channel, device and referring page, and campaign landings. Every table below is on
                the design system's own `.ss-table ss-table--stack` vehicle so each row becomes a
                labelled card below the breakpoint. The block headings are `<h3>` under the section
                caption, so the run reads as one ruled document rather than a tray of equal-weight
                boxes; "Orders by channel" keeps its heading text, which `PlatformAnalyticsScreenTest`
                slices from.
            --}}
            <section class="ss-op-section" aria-labelledby="ss-op-analytics-traffic">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-analytics-traffic">{{ __('Traffic and channels') }}</h2>
                </div>

                <p class="ss-muted mb-3">
                    {{ __('Where orders and visits came from across every store. These counts are requests, not people, and no row is divided by another.') }}
                </p>

                {{--
                    ORDERS BY CHANNEL, ACROSS TENANTS -- GAP-162 / P05-14.

                    IT SITS AFTER THE VISIT BREAKDOWN DELIBERATELY, and its disclosure says why: there
                    is no link in this product between a page view and an order, so a reader must not
                    divide this table by the page-view figures above it. Same markup as the devices
                    table below, so the page has one rows-shaped pattern to keep accessible rather
                    than two.
                --}}
                <h3 class="h5 mb-1">{{ __('Orders by channel') }}</h3>

                <p class="ss-muted mb-3">
                    {{ __('Period') }}: {{ $figures['sources']['period'] }}
                </p>

                @if ($figures['sources']['rows'] === [])
                    <p>{{ __('Not available') }}</p>
                @else
                    <div class="table-responsive ss-table-wrap">
                        <table class="table ss-table ss-table--stack">
                            <caption class="ss-visually-hidden">
                                {{ __('Orders across all stores, one row per channel, busiest first.') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Channel') }}</th>
                                    <th scope="col">{{ __('Orders') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($figures['sources']['rows'] as $row)
                                    <tr>
                                        <th scope="row">{{ $row['label'] }}</th>
                                        <td>{{ $row['count'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <p class="ss-stat__hint">{{ $figures['sources']['hint'] }}</p>

                {{--
                    DEVICES, ACROSS TENANTS -- GAP-162 / P05-14.

                    A BREAKDOWN, so it is a table rather than an <x-ss.stat> tile, and it is modelled
                    on the payments block above rather than on the merchant screen's markup: this page
                    already had one rows-shaped figure and a second shape would be a second thing to
                    keep accessible.

                    The empty case prints "Not available" rather than an empty table, as payments
                    does, because an empty <tbody> reads as a broken page and a table with no rows has
                    nothing for a screen reader to announce.
                --}}
                <h3 class="h5 mb-1 mt-4">{{ __('Devices') }}</h3>

                <p class="ss-muted mb-3">
                    {{ __('Period') }}: {{ $figures['devices']['period'] }}
                </p>

                @if ($figures['devices']['rows'] === [])
                    <p>{{ __('Not available') }}</p>
                @else
                    <div class="table-responsive ss-table-wrap">
                        <table class="table ss-table ss-table--stack">
                            <caption class="ss-visually-hidden">
                                {{ __('Page views across all stores, one row per device. It counts requests rather than people.') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Device') }}</th>
                                    <th scope="col">{{ __('Page views') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($figures['devices']['rows'] as $row)
                                    <tr>
                                        <th scope="row">{{ $row['label'] }}</th>
                                        <td>{{ $row['count'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <p class="ss-stat__hint">{{ $figures['devices']['hint'] }}</p>

                {{--
                    REFERRING PAGES AND THE DEVICE-BY-REFERRING-PAGE CROSS-TAB, ACROSS TENANTS --
                    P05-14, released by the D-N41 decision recorded above the cap constants in
                    PlatformAnalyticsFigures.

                    ONE RANKING FOR THE WHOLE PLATFORM, with everything below the cap carried in a
                    remainder row so the column still adds up to the Page views tile. The sentence
                    saying the list is a platform ranking and not a per-store one is in the hint,
                    because that is the part a reader would otherwise assume either way.

                    SAME MARKUP AS THE DEVICES BLOCK, deliberately: this page has one rows-shaped
                    pattern and a second shape would be a second thing to keep accessible in four
                    locale and theme combinations.
                --}}
                <h3 class="h5 mb-1 mt-4">{{ __('Referring pages') }}</h3>

                <p class="ss-muted mb-3">
                    {{ __('Period') }}: {{ $figures['channels']['period'] }}
                </p>

                @if ($figures['channels']['rows'] === [])
                    <p>{{ __('Not available') }}</p>
                @else
                    <div class="table-responsive ss-table-wrap">
                        <table class="table ss-table ss-table--stack">
                            <caption class="ss-visually-hidden">
                                {{ __('Page views across all stores, one row per referring page host, ranked across every store.') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Referring page') }}</th>
                                    <th scope="col">{{ __('Page views') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($figures['channels']['rows'] as $row)
                                    <tr>
                                        <th scope="row">{{ $row['label'] }}</th>
                                        <td>{{ $row['count'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <p class="ss-stat__hint">{{ $figures['channels']['hint'] }}</p>

                <h3 class="h5 mb-1 mt-4">{{ __('Devices by referring page') }}</h3>

                <p class="ss-muted mb-3">
                    {{ __('Period') }}: {{ $figures['deviceChannels']['period'] }}
                </p>

                @if ($figures['deviceChannels']['rows'] === [])
                    <p>{{ __('Not available') }}</p>
                @else
                    <div class="table-responsive ss-table-wrap">
                        <table class="table ss-table ss-table--stack">
                            <caption class="ss-visually-hidden">
                                {{ __('Page views across all stores, one row per device and referring page pair.') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Device') }}</th>
                                    <th scope="col">{{ __('Referring page') }}</th>
                                    <th scope="col">{{ __('Page views') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($figures['deviceChannels']['rows'] as $row)
                                    <tr>
                                        <th scope="row">{{ $row['device'] }}</th>
                                        <td>{{ $row['channel'] }}</td>
                                        <td>{{ $row['count'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <p class="ss-stat__hint">{{ $figures['deviceChannels']['hint'] }}</p>

                {{--
                    CAMPAIGN TRAFFIC, ACROSS TENANTS -- P05-14, released by the D-N42 decision
                    recorded on the producer.

                    THE THIRD COLUMN IS THE DECISION. A campaign tag is visitor-authored and
                    tenant-scoped, so the same label can occur in many stores and mean different
                    things; the figure is aggregated by label to stay the same figure as the merchant
                    tile, and the number of stores behind each label is printed beside it so the merge
                    is visible rather than hidden. A line whose Stores figure is above one is not one
                    campaign, and the hint says so in those words.

                    NO STORE IS NAMED, which is deliberate: pairing a merchant's campaign vocabulary
                    with their identity on a shared screen would publish it for no reporting gain.
                --}}
                <h3 class="h5 mb-1 mt-4">{{ __('Campaign traffic') }}</h3>

                <p class="ss-muted mb-3">
                    {{ __('Period') }}: {{ $figures['campaigns']['period'] }}
                </p>

                @if ($figures['campaigns']['rows'] === [])
                    <p>{{ __('Not available') }}</p>
                @else
                    <div class="table-responsive ss-table-wrap">
                        <table class="table ss-table ss-table--stack">
                            <caption class="ss-visually-hidden">
                                {{ __('Landings across all stores on links carrying campaign tags, one row per tag, with the number of stores that used it.') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Campaign') }}</th>
                                    <th scope="col">{{ __('Stores') }}</th>
                                    <th scope="col">{{ __('Landings') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($figures['campaigns']['rows'] as $row)
                                    <tr>
                                        <th scope="row">{{ $row['label'] }}</th>
                                        <td>{{ $row['stores'] }}</td>
                                        <td>{{ $row['count'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <p class="ss-stat__hint">{{ $figures['campaigns']['hint'] }}</p>
            </section>

            {{--
                LOYALTY POINTS, ACROSS TENANTS -- P05-14 / P05-11, §17.

                THE OPERATOR'S COUNTERPART TO THE MERCHANT PANEL that shipped on 2026-11-29. Same
                markup as the two breakdowns above rather than the merchant screen's, for the reason
                the devices block states: this page has one rows-shaped pattern and a second shape
                would be a second thing to keep accessible.

                THE SECOND COLUMN IS NOT HEADED "Page views" HERE. The two breakdowns above count page
                views; a loyalty row is a point total or a count of movements, and four of the six
                rows are counts of things that are not points at all. So the header is the neutral
                `Value` -- naming it after any one of the six would mislabel the others, and §17's own
                refusal to offer a money figure is exactly the kind of claim a borrowed column heading
                makes by accident.

                AND `Measure` / `Value` ARE THE MERCHANT PANEL'S OWN TWO HEADERS, verbatim: the loop
                in `analytics/index.blade.php` declares this breakdown as
                `['column' => __('Measure'), 'count' => __('Value')]` for the same stated reason. A
                draft of this block said `Figure` instead, which is the same quantity under two names
                on two screens -- the drift this slice exists to prevent, arriving in the slice
                preventing it.

                THE EMPTY CASE prints the words rather than an empty table, as payments and devices
                do, and the two empty cases have DIFFERENT sentences behind them -- no store at all,
                and a log that has never seen a movement. The hint below carries whichever applies, so
                the reader is never shown a blank where a reason belongs.
            --}}
            <section class="ss-op-section" aria-labelledby="ss-op-analytics-loyalty">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-analytics-loyalty">{{ __('Loyalty') }}</h2>
                </div>

                <p class="ss-muted mb-3">
                    {{ __('Loyalty point movements across every store. Points are not money, so no money figure is shown here.') }}
                </p>

                <h3 class="h5 mb-1">{{ __('Loyalty points') }}</h3>

                <p class="ss-muted mb-3">
                    {{ __('Period') }}: {{ $figures['loyalty']['period'] }}
                </p>

                @if ($figures['loyalty']['rows'] === [])
                    <p>{{ __('Not available') }}</p>
                @else
                    <div class="table-responsive ss-table-wrap">
                        <table class="table ss-table ss-table--stack">
                            <caption class="ss-visually-hidden">
                                {{ __('Loyalty point movements across all stores, one row per quantity. Points are not money and no money figure is shown.') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Measure') }}</th>
                                    <th scope="col">{{ __('Value') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($figures['loyalty']['rows'] as $row)
                                    <tr>
                                        <th scope="row">{{ $row['label'] }}</th>
                                        <td>{{ $row['count'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <p class="ss-stat__hint">{{ $figures['loyalty']['hint'] }}</p>
            </section>

            {{-- P5-8. The export is reachable from the screen it exports, and carries the same gate.
                 The description below is not decoration: it is the one place a merchant learns that
                 the file keeps the disclosures, which is why the file is worth downloading instead of
                 copying the tiles. --}}
            <div class="mt-2">
                <a class="btn btn-sm btn-outline-primary" href="{{ route('platform.analytics.export') }}">
                    {{ __('Download as CSV') }}
                </a>
                <p class="ss-stat__hint mt-2">
                    {{ __('Download these figures as a spreadsheet. Every row carries its own period and what it leaves out, so a number cannot be read apart from its limits.') }}
                </p>
            </div>

        </div>

        {{-- THE MARGIN RAIL: what this screen is, and the SAAS-007 separation it exists to keep.
             These paragraphs were the first and widest block on the page before this recompose; they
             are demoted, not deleted, so every "the separation is stated" assertion still finds its
             sentence and its cross-link.

             SAAS-007, THE OTHER HALF OF THE SEPARATION. «فصل إيرادات المنصة MRR/ARR عن GMV ومبيعات
             التجار» is a separation, so it has two sides, and until this copy existed only one side
             said so: `superadmin/platform_revenue.blade.php` names this screen as where merchant
             sales live, and this screen said nothing at all about the platform's own revenue. An
             operator landing here read a cross-tenant money figure with nothing telling them it is
             not what the platform earns -- which is how the two eventually get added. NOTHING ELSE ON
             THIS SCREEN CHANGES, and in particular no figure from `SaasRevenueFigures` is printed
             here. The separation is kept by saying where the other kind of money is reported, not by
             bringing it onto this page. --}}
        <aside class="ss-op__rail" aria-label="{{ __('About this screen') }}">
            <div>
                <h2 class="ss-op-note__title">{{ __('What this screen is for') }}</h2>

                <p class="ss-op-note__body">
                    {{ __('Every store on the platform, together. Each figure states the period it covers and what it leaves out.') }}
                </p>

                <p class="ss-op-note__body">
                    {{ __('These are MERCHANT sales: what shoppers pay the stores on this platform, in each store\'s own currency. They are NOT Store Syria\'s own revenue — what merchants pay for their subscriptions is a different kind of money, from a different payer, and is reported separately as MRR and ARR on the platform revenue screen.') }}
                </p>

                <p class="ss-op-note__body">
                    <a class="ss-breadcrumb__link" href="{{ route('platform.revenue') }}">
                        {{ __('Store Syria\'s own revenue (MRR and ARR)') }}
                    </a>
                </p>

                <p class="ss-op-note__body">
                    {{ __('These figures cross store boundaries and are visible to the platform operator only.') }}
                </p>
            </div>
        </aside>
    </div>
</div>
@endsection
