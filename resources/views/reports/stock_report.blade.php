@extends('layouts.app')

@section('page-title')
    {{ __('Stock Reports') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Stock Reports') }}</li>
@endsection

@section('action-button')
    <div class="text-end">
        {{-- `MKT-001` (b) -- THE REVERSE DIRECTION. The traceability row: *"No analytics,
             report or finance screen links to any marketing screen."* This is the include; the
             gate is the DESTINATION's own predicate and lives in the partial, never here. --}}
        @include('marketing._marketing_link')

    </div>
@endsection
@push('css')
   @include('layouts.includes.datatable-css')
   @include('layouts.includes.store-syria-premium')
   @if (app()->getLocale() == 'ar' || app()->getLocale() == 'he')
    <style>
        div.dataTables_wrapper div.dataTables_paginate ul.pagination {
            gap: 0;
            flex-wrap: wrap;

        }

        div.dataTables_wrapper div.dataTables_paginate ul.pagination li {
            width: auto;
            height: auto;
        }
        div.table-responsive>div.dataTables_wrapper>div.row>div[class^="col-"]:first-child{
            padding-right: 0;
        }
        div.table-responsive>div.dataTables_wrapper>div.row>div[class^="col-"]:last-child{
            padding-left: 0;
        }

        @media only screen and (max-width: 767px) {
            div.dataTables_wrapper div.dataTables_paginate ul.pagination {
                margin: 10px 0 0 0;
                justify-content: center;
            }

            .ecom-data-table div.dataTables_wrapper div.dataTables_length {
                text-align: right;
                margin-bottom: 15px;
            }

            .ecom-data-table div.dt-buttons{
                width: 100%;
            }
            div.dataTables_wrapper div.dataTables_filter input{
                margin-right:0;
            }

            .ecom-data-table .data-tab-btn {
                justify-content: flex-start !important;
                padding-right: 0 !important;
                margin-bottom: 10px;

            }
        }

        @media only screen and (max-width: 575px) {
            .card .card-header .state-set {
                margin-bottom: 10px;
            }
        }
    </style>
    @else
    <style>
        div.dataTables_wrapper div.dataTables_paginate ul.pagination {
            gap: 0;
            flex-wrap: wrap;

        }

        div.dataTables_wrapper div.dataTables_paginate ul.pagination li {
            width: auto;
            height: auto;
        }

        @media only screen and (max-width: 767px) {
            div.dataTables_wrapper div.dataTables_paginate ul.pagination {
                margin: 10px 0 0 0;
                justify-content: center;
            }

            .ecom-data-table div.dataTables_wrapper div.dataTables_length {
                text-align: left;
                margin-bottom: 15px;
            }

            .ecom-data-table div.dt-buttons {
                width: 100%;
            }
            div.dataTables_wrapper div.dataTables_filter input{
                margin-left:0;
            }

            .ecom-data-table .data-tab-btn {
                justify-content: flex-start !important;
                padding-left: 0 !important;
                margin-bottom: 10px;

            }
        }

        @media only screen and (max-width: 575px) {
            .card .card-header .state-set {
                margin-bottom: 10px;
            }
        }
    </style>
    @endif
@endpush
@section('content')
    {{--
        P2.5-F-02. THE STOCK REPORT IS ONE SCREEN THAT ANSWERS THREE QUESTIONS, AND IT SPENT A
        QUARTER OF THE PAGE SAYING SO.

        Measured before this change, at the 1440px viewport the sweep uses: a sticky
        `col-xl-3` rail held three stacked pills and the three tables shared the remaining
        `col-xl-9`. Three mutually-exclusive views of one table do not need 25 percent of a
        page as permanent furniture -- and the cost was not cosmetic. The tables carry five
        columns, the last of them the pinned action column, and at 905px the action column
        was clipped at the inline-end edge.

        The rail is now a horizontal segmented control above the panes, so every pane gets
        the full content width. Same three tabs, same ids, same panes, same keyboard and
        screen-reader contract -- the exactly-one-selected invariant that
        StockReportTabsTest pins is untouched, and it is still produced by one loop over one
        table of tabs rather than by three hand-written anchors.

        THE THREE PANES ARE NOW ONE LOOP, for the reason the tab loop above it already
        records: it makes the invariant structural. They had drifted. Pane one carried an
        extra full-width column wrapper AND a stray grid row around its table body that the
        other two panes did not have, so the first tab's table was inset differently from
        the other two -- a difference nobody chose, surviving because three copies of a
        structure are three things to edit. One loop cannot drift.

        EACH PANE NOW STATES THE RULE IT APPLIES, and that is the most useful thing on this
        screen. The three predicates are genuinely subtle: the handler comments in
        ReportController record a measured defect in which one product was LOW on the
        catalogue, absent from this report and OUT in the next tab -- three answers for one
        row. The rule sentences are read from the row builders themselves (lowStockRows,
        outOfStockRows, mostStockedRows), so a merchant can see why a product is in a list
        without opening the source.

        WHAT IS DELIBERATELY NOT HERE: a count on each tab. It was the obvious addition and
        it is the expensive one. The only way to make a tab's figure AGREE with its table is
        to call the same row builder, and each of the three loads the store's whole
        catalogue into PHP, issues a variant query per variant product and resolves a
        category per row. Three counts on page load would double that -- the screen already
        pays for it three times over the data endpoints. Restating the predicate cheaply in
        SQL instead is how the three-answers defect above was born. So the choice was
        expensive-and-true or cheap-and-wrong, and a report screen does not get the second.
        Recorded as a named deferral on the requirement row with that blocker, not dropped.

        `Stock Quntity` is corrected to `Stock Quantity` in all three headers. Every one of
        the sixteen locale files already carries BOTH keys, measured, so no locale falls
        back to an English literal -- which is why the correction is free and was made.

        Everything above is pinned by StockReportCompositionTest, and each of its assertions
        is proved to bite by tests/Support/bin/mutate-p25-f02-premium-merchant.py -- the
        roster exists because reverting this whole view reddens every case on one premise
        line, which proves the premise guard works and nothing else. The before and after
        captures are under
        docs/development/phase-2.5/evidence/f02-premium-merchant-2026-12-16/, four
        combinations each, taken with APP_DEBUG off. Nobody has looked at this screen with
        human eyes; the three rule sentences have had no native Arabic reader.
    --}}
    @php
        /* ONE RESOLVED VALUE, READ BY BOTH LOOPS. Before this change the rail defaulted to the
           low-stock tab when the session key was absent and the PANES defaulted to nothing, so
           in that state the first tab announced itself selected and no table showed at all. The
           handler always writes the key, so the state was unreachable through the product and
           the pairing test could not see it -- which is precisely why it survived. Resolving it
           once above both loops makes the two halves read the same value by construction. */
        $ssActiveTab = $stock_active_tab ?? 'pills-low-stock-tab';
    @endphp
    <div class="ss-scope">
        {{--
            THE SEGMENTED CONTROL. The selected arm of `.ssp-segmented__link` is keyed on
            `aria-selected`, not on a class, so the painted state and the announced state
            cannot be edited apart -- the same reasoning the tab loop below applies to the
            `active` class, taken one step further into the stylesheet.
        --}}
        <ul class="ssp-segmented" id="pills-tab" role="tablist">
            @foreach ([
                'pills-low-stock-tab' => ['pills-low-stock', 'LowStock_Setting', __('Low In Stock')],
                'pills-out-of-stock-tab' => ['pills-out-of-stock', 'OutOfStock_Setting', __('Out Of Stock')],
                'pills-most-stocked-tab' => ['pills-most-stocked', 'MostStock_Setting', __('Most Stocked')],
            ] as $ssTabId => [$ssPane, $ssAnchor, $ssLabel])
                @php $ssActive = $ssActiveTab === $ssTabId; @endphp
                <li class="ssp-segmented__item" role="presentation">
                    <a href="#{{ $ssAnchor }}"
                       class="ssp-segmented__link @if ($ssActive) active @endif"
                       id="{{ $ssTabId }}" data-bs-toggle="pill" data-bs-target="#{{ $ssPane }}"
                       role="tab" aria-controls="{{ $ssPane }}"
                       aria-selected="{{ $ssActive ? 'true' : 'false' }}">
                        {{ $ssLabel }}
                    </a>
                </li>
            @endforeach
        </ul>

        <div class="tab-content" id="pills-tabContent">
            @foreach ([
                'pills-low-stock-tab' => [
                    'pane' => 'pills-low-stock',
                    'anchor' => 'LowStock_Setting',
                    'table' => 'low-stock-table',
                    'export' => 'low-stock',
                    'heading' => __('Low in Stock Products'),
                    'rule' => __('Tracked products at or below their low-stock threshold, falling back to the store threshold when a product sets none.'),
                ],
                'pills-out-of-stock-tab' => [
                    'pane' => 'pills-out-of-stock',
                    'anchor' => 'OutOfStock_Setting',
                    'table' => 'out-of-stock-table',
                    'export' => 'out-of-stock',
                    'heading' => __('Out of Stock Products'),
                    'rule' => __('Tracked products whose quantity has reached zero. The low-stock threshold does not move this boundary.'),
                ],
                'pills-most-stocked-tab' => [
                    'pane' => 'pills-most-stocked',
                    'anchor' => 'MostStock_Setting',
                    'table' => 'most-stocked-table',
                    'export' => 'most-stocked',
                    'heading' => __('Most Stocked Products'),
                    'rule' => __('The ten tracked products holding the most units. Ranked by quantity, not by any threshold.'),
                ],
            ] as $ssTabId => $ssTab)
                @php $ssActive = $ssActiveTab === $ssTabId; @endphp
                <div class="tab-pane fade @if ($ssActive) show active @endif"
                     id="{{ $ssTab['pane'] }}" role="tabpanel" aria-labelledby="{{ $ssTabId }}">
                    <div id="{{ $ssTab['anchor'] }}">
                        <article class="ss-card">
                            <div class="ss-card__header">
                                <div class="d-flex align-items-start justify-content-between gap-3">
                                    <div class="ss-grow ss-min-w-0">
                                        <h2 class="ss-card__title h6 mb-1">{{ $ssTab['heading'] }}</h2>
                                        <p class="ss-card__meta mb-0">{{ $ssTab['rule'] }}</p>
                                    </div>
                                    {{-- `ANA-003`(c). THE TAB'S OWN DOWNLOAD, AND ITS OWN ACCESSIBLE NAME.
                                         Three controls on one page reading "Export to CSV"
                                         would be three identical names for three different
                                         files -- the defect orderStatusReport's docblock
                                         records for its three identically-titled cards. The
                                         visible control is the icon; the name says which
                                         report it downloads.

                                         AN ANCHOR AND NOT A BUTTON, because the export is a
                                         GET of a URL: a middle-click or a bookmark is a
                                         legitimate way to take one of these, and the gate is
                                         the route's, not this markup's. --}}
                                    <a href="{{ route('reports.stock_report.export', ['tab' => $ssTab['export']]) }}"
                                       class="btn btn-sm btn-primary btn-icon flex-shrink-0"
                                       title="{{ __('Export to CSV') }}" data-bs-toggle="tooltip" data-bs-placement="top">
                                        <i class="ti ti-file-export" aria-hidden="true"></i>
                                        <span class="ss-visually-hidden">{{ __('Export :report to CSV', ['report' => $ssTab['heading']]) }}</span>
                                    </a>
                                </div>
                            </div>
                            <div class="ss-card__body table-border-style ss-dt-card-body">
                                <div class="table-responsive ecom-data-table">
                                    <table class="table" id="{{ $ssTab['table'] }}" style="width:100%">
                                        <thead>
                                            <tr>
                                                <th>{{ __('Product Name') }}</th>
                                                <th>{{ __('Category') }}</th>
                                                <th>{{ __('Stock Status') }}</th>
                                                <th>{{ __('Stock Quantity') }}</th>
                                                <th>{{ __('Action') }}</th>
                                            </tr>
                                        </thead>
                                    </table>
                                </div>
                            </div>
                        </article>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
@endsection

@push('custom-script')
    @include('layouts.includes.datatable-js')
    <script type="text/javascript">
        $(function () {
            $('#low-stock-table').DataTable({
                processing: true,
                serverSide: true,
                responsive: true,  // Enable responsive DataTable
                ajax: "{{ route('stockReport.lowStock') }}",  // Make sure this route points to your controller
                columns: [
                    { data: 'product_name', name: 'product_name' },
                    { data: 'category', name: 'category' },
                    { data: 'stock_status', name: 'stock_status',render: function(data, type, row) {
                            return data;  // Render stock_status as HTML
                        }
                    },
                    { data: 'stock', name: 'stock' },
                    {data: 'action', name: 'action', orderable: false, searchable: false, className: 'text-center ss-col-locked ss-col-pinned'}
                ],
                initComplete: function(settings, json) {
                    removeSortingOrderFromHeader();
                    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
                    var tooltipList = tooltipTriggerList.map(function(tooltipTriggerEl) {
                        return new bootstrap.Tooltip(tooltipTriggerEl);
                    });
                },
                buttons: [
                    {
                        text: '<i class="ti ti-arrow-back-up" data-bs-toggle="tooltip" title="@lang("Reset")" data-bs-original-title="@lang("Reset")"></i>', // Customize icon/text
                        className: 'btn btn-default buttons-reset btn-light-info',
                        action: function(e, dt, node, config) {
                            dt.search('').columns().search('').draw();  // Clears search and filters, then redraws the table
                        }
                    },
                    {
                        text: '<i class="ti ti-refresh" data-bs-toggle="tooltip" title="@lang("Reload")" data-bs-original-title="@lang("Reload")"></i>', // Customize icon/text
                        className: 'btn btn-default buttons-reload btn-light-warning',
                        action: function(e, dt, node, config) {
                            dt.ajax.reload();  // Reloads the data
                        }
                    }
                ],
                dom: "<'row'<'col-sm-12 col-md-3'l><'col-sm-12 col-md-9 data-tab-btn flex-wrap d-flex justify-content-end gap-1'Bf>>" +
                    "<'row'<'col-sm-12'tr>>" +
                    "<'row'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",
                language: {
                    search: "", // Removes the "Search:" label
                    searchPlaceholder: "@lang('Search...')", // Optional: Add a placeholder to the search input
                    lengthMenu: " _MENU_ @lang('Entries Per Page')", // Localize the "Per page" dropdown
                    paginate: {
                        next: '<i class="ti ti-chevron-right" aria-hidden="true"></i><span class="ss-visually-hidden">@lang('Next')</span>',
                        previous: '<i class="ti ti-chevron-left" aria-hidden="true"></i><span class="ss-visually-hidden">@lang('Previous')</span>'
                    },
                    info: "@lang('Showing') _START_ @lang('to') _END_ @lang('of') _TOTAL_ @lang('entries')", // Localize pagination info
                    emptyTable: "@lang('No data available in table')",
                },
                drawCallback: function(settings) {
                    removeSortingOrderFromHeader();
                    // Apply classes to the button container after DataTable initialization
                    $('.dt-buttons').addClass('d-flex gap-1');
                }
            });

            $('#out-of-stock-table').DataTable({
                processing: true,
                serverSide: true,
                responsive: true,  // Enable responsive DataTable
                ajax: {
                    url: "{{ route('stockReport.outOfStock') }}",
                    data: function(d) {
                        //
                    }
                },
                columns: [
                    { data: 'product_name', name: 'product_name' },
                    { data: 'category', name: 'category' },
                    { data: 'stock_status', name: 'stock_status',render: function(data, type, row) {
                        return data;  // Render stock_status as HTML
                    } },
                    { data: 'stock', name: 'stock' },
                    {data: 'action', name: 'action', orderable: false, searchable: false, className: 'text-center ss-col-locked ss-col-pinned'}
                ],
                initComplete: function(settings, json) {
                    removeSortingOrderFromHeader();
                    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
                    var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
                        return new bootstrap.Tooltip(tooltipTriggerEl);
                    });
                },
                buttons: [
                    {
                        text: '<i class="ti ti-arrow-back-up" data-bs-toggle="tooltip" title="@lang("Reset")" data-bs-original-title="@lang("Reset")"></i>', // You can change the icon or text
                        className: 'btn btn-default buttons-reset btn-light-info',
                        action: function (e, dt, node, config) {
                            dt.search('').columns().search('').draw();  // Clears search and filter, then redraws the table
                        }
                    },
                    {
                        text: '<i class="ti ti-refresh" data-bs-toggle="tooltip" title="@lang("Reload")" data-bs-original-title="@lang("Reload")"></i>', // You can change the icon or text
                        className: 'btn btn-default buttons-reload btn-light-warning',
                        action: function (e, dt, node, config) {
                            dt.ajax.reload();  // Reloads the data
                        }
                    }
                ],
                dom:  "<'row'<'col-sm-12 col-md-3'l><'col-sm-12 col-md-9 data-tab-btn flex-wrap d-flex justify-content-end gap-1'Bf>>" +
                    "<'row'<'col-sm-12'tr>>" +
                    "<'row'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",  // Custom dom positioning for buttons
                language: {
                    search: "", // Removes the "Search:" label
                    searchPlaceholder: "@lang('Search...')", // Optional: Add a placeholder to the search input
                    lengthMenu: " _MENU_ @lang('Entries Per Page')", // Localize the "Per page" dropdown
                    paginate: {
                        next: '<i class="ti ti-chevron-right" aria-hidden="true"></i><span class="ss-visually-hidden">@lang('Next')</span>',
                        previous: '<i class="ti ti-chevron-left" aria-hidden="true"></i><span class="ss-visually-hidden">@lang('Previous')</span>'
                    },
                    info: "@lang('Showing') _START_ @lang('to') _END_ @lang('of') _TOTAL_ @lang('entries')", // Localize pagination info
                    emptyTable: "@lang('No data available in table')",
                },
                drawCallback: function() {
                    removeSortingOrderFromHeader();
                    // Apply classes to the button container after DataTable initialization
                    $('.dt-buttons').addClass('d-flex gap-1');
                }
            });

            $('#most-stocked-table').DataTable({
                processing: true,
                serverSide: true,
                responsive: true,  // Enable responsive DataTable
                ajax: {
                    url: "{{ route('stockReport.mostStocked') }}",
                    data: function(d) {

                    }
                },
                columns: [
                    { data: 'product_name', name: 'product_name' },
                    { data: 'category', name: 'category' },
                    { data: 'stock_status', name: 'stock_status',render: function(data, type, row) {
                        return data;  // Render stock_status as HTML
                    } },
                    { data: 'stock', name: 'stock' },
                    { data: 'action', name: 'action', orderable: false, searchable: false, className: 'text-center ss-col-locked ss-col-pinned'}
                ],
                initComplete: function(settings, json) {
                    removeSortingOrderFromHeader();
                    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
                    var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
                        return new bootstrap.Tooltip(tooltipTriggerEl);
                    });
                },
                buttons: [
                    {
                        text: '<i class="ti ti-arrow-back-up" data-bs-toggle="tooltip" title="@lang("Reset")" data-bs-original-title="@lang("Reset")"></i>', // You can change the icon or text
                        className: 'btn btn-default buttons-reset btn-light-info',
                        action: function (e, dt, node, config) {
                            dt.search('').columns().search('').draw();  // Clears search and filter, then redraws the table
                        }
                    },
                    {
                        text: '<i class="ti ti-refresh" data-bs-toggle="tooltip" title="@lang("Reload")" data-bs-original-title="@lang("Reload")"></i>', // You can change the icon or text
                        className: 'btn btn-default buttons-reload btn-light-warning',
                        action: function (e, dt, node, config) {
                            dt.ajax.reload();  // Reloads the data
                        }
                    }
                ],
                dom:  "<'row'<'col-sm-12 col-md-3'l><'col-sm-12 col-md-9 data-tab-btn flex-wrap d-flex justify-content-end gap-1'Bf>>" +
                    "<'row'<'col-sm-12'tr>>" +
                    "<'row'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",  // Custom dom positioning for buttons
                language: {
                    search: "", // Removes the "Search:" label
                    searchPlaceholder: "@lang('Search...')", // Optional: Add a placeholder to the search input
                    lengthMenu: " _MENU_ @lang('Entries Per Page')", // Localize the "Per page" dropdown
                    paginate: {
                        next: '<i class="ti ti-chevron-right" aria-hidden="true"></i><span class="ss-visually-hidden">@lang('Next')</span>',
                        previous: '<i class="ti ti-chevron-left" aria-hidden="true"></i><span class="ss-visually-hidden">@lang('Previous')</span>'
                    },
                    info: "@lang('Showing') _START_ @lang('to') _END_ @lang('of') _TOTAL_ @lang('entries')", // Localize pagination info
                    emptyTable: "@lang('No data available in table')",
                },
                drawCallback: function() {
                    removeSortingOrderFromHeader();
                    // Apply classes to the button container after DataTable initialization
                    $('.dt-buttons').addClass('d-flex gap-1');
                }
            });

        });
    </script>
@endpush
