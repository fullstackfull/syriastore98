{{--
    A BREAKDOWN CARD — one dimension, one measure, and the disclosure that qualifies them.

    `D-N35` added two money panels to `/analytics` and the table markup for exactly this shape was
    already written out once, inside `analytics/index.blade.php`'s five-entry loop. A second copy
    would be the hazard CLAUDE.md names in terms — "a second copy of a brace walk is the same hazard
    as a second copy of a figure, and the second copy was wrong AND passing" — so the markup moved
    here and that loop calls it. There is one copy, not two, and it is the audited one.

    WHAT THE MARKUP IS FOR, each detail from a measured accessibility defect:
      * `<caption>` is visually hidden and names the panel AND its period, so a screen-reader user
        reaching the table out of order still learns which table and which window.
      * the row's label is a `<th scope="row">`, not a second `<td>`: with two plain cells a screen
        reader announces "5" with no indication of which device, referrer or charge it belongs to.
        `tests/Support/bin/mutate.py` exists because reverting exactly this mutation read as CAUGHT
        when the test never saw it.
      * `.ss-table--stack` is the design system's responsive table: below the stacking breakpoint
        each row becomes its own block rather than a horizontally scrolling grid.
      * an EMPTY breakdown prints `Not available`, never an empty table and never a zero. A panel
        that vanished would read as a panel this product does not compute.

    AN OPTIONAL THIRD COLUMN. `$detail` names it; a row supplies `detail`. `FigureCsv::breakdownRows()`
    already carries the same optional key into the download, so the screen and the file agree about a
    row with three parts. Omit `$detail` and the table is two columns exactly as before.

    NOTHING HERE COMPUTES. No figure, amount, order, cap or sentence is produced in this file: the
    figures class did all of it, including deciding that an absence is an absence.
--}}
@props([
    'heading',
    'column',
    'measure',
    'block',
    'detail' => null,
])

@php
    $rows = is_array($block) ? ($block['rows'] ?? []) : [];
    $period = is_array($block) ? (string) ($block['period'] ?? '') : '';
    $hint = is_array($block) ? (string) ($block['hint'] ?? '') : '';
@endphp

<div class="ss-card mt-3">
    <div class="ss-card__body">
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
                        {{ $heading }} — {{ $period }}
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ $column }}</th>
                            @if ($detail !== null)
                                <th scope="col">{{ $detail }}</th>
                            @endif
                            <th scope="col">{{ $measure }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <th scope="row">{{ $row['label'] ?? '' }}</th>
                                @if ($detail !== null)
                                    <td>{{ $row['detail'] ?? '' }}</td>
                                @endif
                                <td>{{ $row['count'] ?? '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <p class="ss-stat__hint">{{ $hint }}</p>
    </div>
</div>
