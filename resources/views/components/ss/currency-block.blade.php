{{--
    A CROSS-TENANT MONEY FIGURE — ONE ROW PER CURRENCY, AND NEVER A TOTAL.

    `PlatformAnalyticsFigures`' first decision, in its own words: *"a cross-tenant money figure is a
    SET of per-currency amounts"*. `MetricResult::total()` throws on a multi-currency platform by
    design, and the answer it would give does not exist for want of a historical exchange rate. So
    this is a table where the merchant twin is a tile, and the caption says the rows are not added.

    IT EXISTS BECAUSE THE MARKUP WAS WRITTEN OUT THREE TIMES AND `D-N35` WOULD HAVE MADE IT SIX.
    Payments collected, Estimated gross profit and Coupon discounts given each carried their own copy
    of this table; the three money figures `D-N35` released would have added three more. CLAUDE.md's
    standing argument applies without modification — a second copy of a rule is only safe if
    something checks it, and here nothing did. One copy, and it is the audited one.

    THE EMPTY CASE PRINTS THE WORDS, NEVER AN EMPTY TABLE AND NEVER A ZERO. Across tenants the
    withheld state is often the CORRECT answer rather than a failure: one store still carrying
    pre-fix history makes a summed figure carry its errors, so "we cannot say" with the reason in the
    hint is the honest output. `FigureCsv::currencyRows()` makes the same choice for the file.

    `<th scope="row">` ON THE CURRENCY, for the reason every figure table on these two screens has
    it: with two plain cells a screen reader announces the amount with no indication of which
    denomination it belongs to.

    `P05-17` -- RESPONSIVE PREMIUM DASHBOARDS, carried here verbatim from the payments block this
    component replaces, because it is the reason the markup is shaped the way it is. Every figure
    table on these screens is on the design system's own table vehicle: `.ss-table` for the
    typography and `.ss-table--stack` so `observeStackedTables()` + `labelTableCells()` turn each row
    into a labelled card below the breakpoint, instead of a 1,200px grid scrolling sideways inside a
    316px wrapper. The wrapper also carries `.ss-table-wrap`, whose `position: relative` is the
    containing block that `.ss-visually-hidden`'s docblock requires of any new scrolling component
    holding one (GAP-378; Bootstrap's own `.table-responsive` is deliberately left alone because the
    70 vendored modules' action dropdowns rely on escaping it -- there are none on these screens,
    which is why it is safe here).

    A LABEL/VALUE TABLE DOES NOT GET `--stack`: `labelTableCells()` reads a cell's label from
    `thead tr`, and a table whose rows are `<th scope="row">` label + value has no column headings,
    so stacking it would produce cards of unlabelled values. This table DOES have column headings,
    which is why it is stacked. Pinned in both directions by
    `tests/Unit/Ui/EveryTableIsOnATableVehicleTest`.

    NOTHING HERE COMPUTES. No amount, order, label or sentence is produced in this file.
--}}
@props([
    'heading',
    'caption',
    'measure',
    'block',
    'column' => null,
])

@php
    $rows = is_array($block) ? ($block['rows'] ?? []) : [];
    $period = is_array($block) ? (string) ($block['period'] ?? '') : '';
    $hint = is_array($block) ? (string) ($block['hint'] ?? '') : '';
    $currencyHeading = $column ?? __('Currency');
@endphp

<h2 class="h5 mb-1">{{ $heading }}</h2>

<p class="ss-muted mb-3">
    {{ __('Period') }}: {{ $period }}
</p>

@if ($rows === [])
    <p>{{ __('Not available') }}</p>
@else
    <div class="table-responsive ss-table-wrap">
        <table class="table ss-table ss-table--stack">
            <caption class="ss-visually-hidden">
                {{ $caption }}
            </caption>
            <thead>
                <tr>
                    <th scope="col">{{ $currencyHeading }}</th>
                    <th scope="col">{{ $measure }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <th scope="row">{{ $row['currency'] ?? '' }}</th>
                        <td>{{ $row['amount'] ?? '' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif

<p class="ss-stat__hint">{{ $hint }}</p>
