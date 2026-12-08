{{--
    One incident table. Shared by the live list and the closed one so the two cannot drift apart in
    their columns, which is how two lists of the same thing come to disagree about what it has.

    `<th scope="row">` ON THE REFERENCE, because the reference is what identifies the row and a
    screen reader moving across a cell needs it announced. A plain `<td>` leaves every figure in the
    row unattributed.
--}}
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
            {{ __('Platform incidents. Each row links to its own full history.') }}
        </caption>
        <thead>
            <tr>
                <th scope="col">{{ __('Reference') }}</th>
                <th scope="col">{{ __('What happened') }}</th>
                <th scope="col">{{ __('Severity') }}</th>
                <th scope="col">{{ __('State') }}</th>
                <th scope="col">{{ __('Began') }}</th>
                <th scope="col">{{ __('Recorded by') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($incidents as $incident)
                <tr>
                    <th scope="row">
                        <a class="ss-link" href="{{ route('platform.incidents.show', $incident->id) }}">
                            <code class="ss-code">{{ $incident->reference }}</code>
                        </a>
                    </th>
                    <td>{{ $incident->title }}</td>
                    <td>
                        <x-ss.status-badge :tone="$toneOf[$incident->severity] ?? 'neutral'"
                                           :label="$incident->severityLabel()" />
                    </td>
                    <td>{{ $incident->statusLabel() }}</td>
                    <td>
                        {{ $incident->detected_at ? $incident->detected_at->toDateTimeString() : __('Not recorded') }}
                    </td>
                    <td>{{ $incident->openedByName() ?? __('Not recorded') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
