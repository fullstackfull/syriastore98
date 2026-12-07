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
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Platform analytics') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Platform analytics') }}
    </li>
@endsection

@section('content')
<div class="row mb-4">
    <div class="col-12">
        <p class="ss-muted">
            {{ __('Every store on the platform, together. Each figure states the period it covers and what it leaves out.') }}
        </p>

        {{--
            SAAS-007, THE OTHER HALF OF THE SEPARATION. «فصل إيرادات المنصة MRR/ARR عن GMV
            ومبيعات التجار» is a separation, so it has two sides, and until this paragraph existed
            only one side said so: `superadmin/platform_revenue.blade.php` names this screen as
            where merchant sales live, and this screen said nothing at all about the platform's own
            revenue. An operator landing here read a cross-tenant money figure with nothing telling
            them it is not what the platform earns -- which is how the two eventually get added.

            NOTHING ELSE ON THIS SCREEN CHANGES, and in particular no figure from
            `SaasRevenueFigures` is printed here. The separation is kept by saying where the other
            kind of money is reported, not by bringing it onto this page.
        --}}
        <p class="ss-muted">
            {{ __('These are MERCHANT sales: what shoppers pay the stores on this platform, in each store\'s own currency. They are NOT Store Syria\'s own revenue — what merchants pay for their subscriptions is a different kind of money, from a different payer, and is reported separately as MRR and ARR on the platform revenue screen.') }}
        </p>

        <p class="ss-muted">
            <a class="ss-breadcrumb__link" href="{{ route('platform.revenue') }}">
                {{ __('Store Syria\'s own revenue (MRR and ARR)') }}
            </a>
        </p>
    </div>
</div>

{{-- COUNTS. These need neither a currency nor the financial record, so they are always available. --}}
<div class="row mb-4">
    <div class="col-12">
        <x-ss.stats :label="__('Across all stores')">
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
    </div>
</div>

{{-- MONEY, PER CURRENCY. A table and not a tile because the number of currencies is however many
     the platform's stores use, and because there is deliberately no total: see the file header. --}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-1">{{ __('Payments collected') }}</h2>

        <p class="ss-muted mb-3">
            {{ __('Period') }}: {{ $figures['payments']['period'] }}
        </p>

        @if ($figures['payments']['rows'] === [])
            <p>{{ __('Not available') }}</p>
        @else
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
                        {{ __('Payments collected across all stores, one row per currency. The rows are not added together.') }}
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Currency') }}</th>
                            <th scope="col">{{ __('Collected') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($figures['payments']['rows'] as $row)
                            <tr>
                                <th scope="row">{{ $row['currency'] }}</th>
                                <td>{{ $row['amount'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <p class="ss-stat__hint">{{ $figures['payments']['hint'] }}</p>
    </div>
</div>

{{--
    ESTIMATED GROSS PROFIT, ACROSS TENANTS -- GAP-162 / P05-14.

    ONE ROW PER CURRENCY AND NO TOTAL, exactly as the payments block above. The definition is the
    merchant screen's own (StoreRevenueMargin, settled only); only the scope is wider. A profit can
    be NEGATIVE, so each amount keeps the bidi isolate its producer wrapped it in -- an unisolated
    negative renders as "USD 20.00-" in an Arabic page, which FinanceLedgerFigures records as a
    measured defect rather than a theory.
--}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-1">{{ __('Estimated gross profit') }}</h2>

        <p class="ss-muted mb-3">
            {{ __('Period') }}: {{ $figures['profit']['period'] }}
        </p>

        @if ($figures['profit']['rows'] === [])
            <p>{{ __('Not available') }}</p>
        @else
            <div class="table-responsive ss-table-wrap">
                <table class="table ss-table ss-table--stack">
                    <caption class="ss-visually-hidden">
                        {{ __('Estimated gross profit across all stores, one row per currency. The rows are not added together.') }}
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Currency') }}</th>
                            <th scope="col">{{ __('Estimated gross profit') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($figures['profit']['rows'] as $row)
                            <tr>
                                <th scope="row">{{ $row['currency'] }}</th>
                                <td>{{ $row['amount'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <p class="ss-stat__hint">{{ $figures['profit']['hint'] }}</p>
    </div>
</div>

{{--
    COUPON DISCOUNTS GIVEN, ACROSS TENANTS -- P05-14, 2026-12-06.

    THE BLOCKER THIS FIGURE WAS DECLARED UNDER WAS THE WRONG FACT. The row recorded it as blocked
    because `order_coupon_details` carries no `store_id`; the column really is absent, and it is not
    the gate -- `CouponRedemption::for()` joins from `orders` and takes its tenant predicate from
    the order, which its own docblock states, and its coverage test already had a cross-tenant
    branch. See the producer for the whole correction.

    A TABLE AND NOT A TILE, unlike its merchant twin, for the reason the payments block above gives:
    a cross-tenant money figure is a set of per-currency amounts and never a total.

    THE WITHHELD STATE IS THE COMMON ONE AND IS NOT AN ERROR. One store still carrying pre-fix
    redemption history makes a summed figure carry its errors, so the honest answer across many
    tenants is usually "we cannot say" -- printed as the words rather than as an empty table, with
    the reason and the number of stores behind it in the hint.
--}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-1">{{ __('Coupon discounts given') }}</h2>

        <p class="ss-muted mb-3">
            {{ __('Period') }}: {{ $figures['redemptions']['period'] }}
        </p>

        @if ($figures['redemptions']['rows'] === [])
            <p>{{ __('Not available') }}</p>
        @else
            <div class="table-responsive ss-table-wrap">
                <table class="table ss-table ss-table--stack">
                    <caption class="ss-visually-hidden">
                        {{ __('Coupon discounts given across all stores, one row per currency. The rows are not added together.') }}
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Currency') }}</th>
                            <th scope="col">{{ __('Discounted') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($figures['redemptions']['rows'] as $row)
                            <tr>
                                <th scope="row">{{ $row['currency'] }}</th>
                                <td>{{ $row['amount'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <p class="ss-stat__hint">{{ $figures['redemptions']['hint'] }}</p>
    </div>
</div>

{{--
    ORDERS BY CHANNEL, ACROSS TENANTS -- GAP-162 / P05-14.

    IT SITS AFTER THE VISIT BREAKDOWN DELIBERATELY, and its disclosure says why: there is no link
    in this product between a page view and an order, so a reader must not divide this table by the
    page-view figures above it. Same markup as the devices table below, so the page has one
    rows-shaped pattern to keep accessible rather than two.
--}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-1">{{ __('Orders by channel') }}</h2>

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
    </div>
</div>

{{--
    DEVICES, ACROSS TENANTS -- GAP-162 / P05-14.

    A BREAKDOWN, so it is a table rather than an <x-ss.stat> tile, and it is modelled on the
    payments block above rather than on the merchant screen's markup: this page already had one
    rows-shaped figure and a second shape would be a second thing to keep accessible.

    The empty case prints "Not available" rather than an empty table, as payments does, because an
    empty <tbody> reads as a broken page and a table with no rows has nothing for a screen reader
    to announce.
--}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-1">{{ __('Devices') }}</h2>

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
    </div>
</div>

{{--
    REFERRING PAGES AND THE DEVICE-BY-REFERRING-PAGE CROSS-TAB, ACROSS TENANTS -- P05-14, released
    by the D-N41 decision recorded above the cap constants in PlatformAnalyticsFigures.

    ONE RANKING FOR THE WHOLE PLATFORM, with everything below the cap carried in a remainder row so
    the column still adds up to the Page views tile. The sentence saying the list is a platform
    ranking and not a per-store one is in the hint, because that is the part a reader would
    otherwise assume either way.

    SAME MARKUP AS THE DEVICES BLOCK, deliberately: this page has one rows-shaped pattern and a
    second shape would be a second thing to keep accessible in four locale and theme combinations.
--}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-1">{{ __('Referring pages') }}</h2>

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
    </div>
</div>

<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-1">{{ __('Devices by referring page') }}</h2>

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
    </div>
</div>

{{--
    CAMPAIGN TRAFFIC, ACROSS TENANTS -- P05-14, released by the D-N42 decision recorded on the
    producer.

    THE THIRD COLUMN IS THE DECISION. A campaign tag is visitor-authored and tenant-scoped, so the
    same label can occur in many stores and mean different things; the figure is aggregated by label
    to stay the same figure as the merchant tile, and the number of stores behind each label is
    printed beside it so the merge is visible rather than hidden. A line whose Stores figure is
    above one is not one campaign, and the hint says so in those words.

    NO STORE IS NAMED, which is deliberate: pairing a merchant's campaign vocabulary with their
    identity on a shared screen would publish it for no reporting gain.
--}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-1">{{ __('Campaign traffic') }}</h2>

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
    </div>
</div>

{{--
    LOYALTY POINTS, ACROSS TENANTS -- P05-14 / P05-11, §17.

    THE OPERATOR'S COUNTERPART TO THE MERCHANT PANEL that shipped on 2026-11-29. Same markup as the
    two breakdowns above rather than the merchant screen's, for the reason the devices block states:
    this page has one rows-shaped pattern and a second shape would be a second thing to keep
    accessible.

    THE SECOND COLUMN IS NOT HEADED "Page views" HERE. The two breakdowns above count page views; a
    loyalty row is a point total or a count of movements, and four of the six rows are counts of
    things that are not points at all. So the header is the neutral `Value` -- naming it after any
    one of the six would mislabel the others, and §17's own refusal to offer a money figure is
    exactly the kind of claim a borrowed column heading makes by accident.

    AND `Measure` / `Value` ARE THE MERCHANT PANEL'S OWN TWO HEADERS, verbatim: the loop in
    `analytics/index.blade.php` declares this breakdown as
    `['column' => __('Measure'), 'count' => __('Value')]` for the same stated reason. A draft of
    this block said `Figure` instead, which is the same quantity under two names on two screens --
    the drift this slice exists to prevent, arriving in the slice preventing it.

    THE EMPTY CASE prints the words rather than an empty table, as payments and devices do, and the
    two empty cases have DIFFERENT sentences behind them -- no store at all, and a log that has
    never seen a movement. The hint below carries whichever applies, so the reader is never shown a
    blank where a reason belongs.
--}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-1">{{ __('Loyalty points') }}</h2>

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
    </div>
</div>

<div class="row">
    <div class="col-12">
        <p class="ss-muted">
            {{ __('These figures cross store boundaries and are visible to the platform operator only.') }}
        </p>
    </div>
</div>
{{-- P5-8. The export is reachable from the screen it exports, and carries the same gate. The
     description below is not decoration: it is the one place a merchant learns that the file keeps
     the disclosures, which is why the file is worth downloading instead of copying the tiles. --}}
<div class="row mb-4">
    <div class="col-12">
        <a class="btn btn-sm btn-outline-primary" href="{{ route('platform.analytics.export') }}">
            {{ __('Download as CSV') }}
        </a>
        <p class="ss-stat__hint mt-2">
            {{ __('Download these figures as a spreadsheet. Every row carries its own period and what it leaves out, so a number cannot be read apart from its limits.') }}
        </p>
    </div>
</div>
@endsection
