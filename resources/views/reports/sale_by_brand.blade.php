@extends('layouts.app')

@section('page-title')
    {{ __('Sales Brand Report') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Sales Brand Report') }}</li>
@endsection

@section('action-button')
    <div class="text-end">
        {{-- `MKT-001` (b) -- THE REVERSE DIRECTION. The traceability row: *"No analytics,
             report or finance screen links to any marketing screen."* This is the include; the
             gate is the DESTINATION's own predicate and lives in the partial, never here. --}}
        @include('marketing._marketing_link')
        {{-- A <button>, and it says what it does. This was an <a href="javascript:;"> whose only
             behaviour is the jQuery .click() below, so Space did not activate it and the dead href
             was announced as the name. Its name then came from `title`, which is not a name here:
             bundled Bootstrap is 5.1.3, whose _fixTitle guards the title->aria-label copy on an
             UNTRIMMED textContent -- the whitespace between the tags is truthy, so the copy was
             skipped while setAttribute("title", "") in the same expression ran anyway. The glyph
             was all that was left, and Chromium reads it as a private-use character.
             The tooltip is kept on purpose: it does NOT break, because _fixTitle moves the title
             into data-bs-original-title first, so a sighted mouse user still gets it.
             __('Export to CSV') in BOTH places, not __('Export'): a differing pair is a 2.5.3
             label-in-name mismatch, and ar.json maps 'Export' to الصادرات -- "exports", the
             commerce noun, not the verb. --}}
        <button type="button" class="btn btn-sm btn-primary btn-icon exportChartButton"
                title="{{ __('Export to CSV') }}" data-bs-toggle="tooltip" data-bs-placement="top">
            <i class="ti ti-file-export" aria-hidden="true"></i>
            <span class="ss-visually-hidden">{{ __('Export to CSV') }}</span>
        </button>
    </div>
@endsection

@section('content')
    <div class="row">
        <div class="col-xxl-12">
            <div class="card card-body">
                {{-- The period bar is `<x-ss.report-filter>`: this screen had its own copy, as
                     did the other two sale-by screens and the reports hub, and all four carried
                     the same defects — a `role="tablist"` whose buttons were not tabs, a
                     selection kept only in a CSS class, `<div>`s as direct children of a `<ul>`,
                     and an unlabelled date field. --}}
                <x-ss.report-filter id="brand" :label="__('Report period')"
                                    generate-value="date-wise" :generate-disabled="true">
                    {{-- The multi-select had NO LABEL, and its Apply and Reset controls were
                         `<a href="#">` and `<a href="">` — the second navigates away on click,
                         which is not what "Reset" means to a keyboard user who lands on it. --}}
                    <div class="ss-field">
                        <label class="ss-label" for="brand_id">{{ __('Brands') }}</label>
                        {!! Form::select('brand_id[]', $MainCategoryList, null, [
                            'class' => 'form-control multi-select',
                            'multiple' => 'multiple',
                            'data-role' => 'tagsinput',
                            'id' => 'brand_id',
                        ]) !!}
                    </div>

                    <button type="button" class="ss-btn ss-btn--secondary ss-btn--sm filter-apply-btn"
                            title="{{ __('Apply') }}">
                        <i class="ti ti-search" aria-hidden="true"></i>
                        <span class="ss-visually-hidden">{{ __('Apply') }}</span>
                    </button>
                    <a href="{{ url()->current() }}" class="ss-btn ss-btn--secondary ss-btn--sm"
                       title="{{ __('Reset') }}">
                        <i class="ti ti-refresh" aria-hidden="true"></i>
                        <span class="ss-visually-hidden">{{ __('Reset') }}</span>
                    </a>
                </x-ss.report-filter>
            </div>
        </div>
        <div class="chart_data pc-dt-export">
            <!-- Chart will be rendered here -->
        </div>
    </div>
@endsection

@push('custom-script')
    <script>
        if ($(".multi-select").length > 0) {
            $($(".multi-select")).each(function(index, element) {
                var id = $(element).attr('id');
                var multipleCancelButton = new Choices(
                    '#' + id, {
                        removeItemButton: true,
                    }
                );
            });
        }
        $(document).ready(function() {

            function fetchData(value, date) {
                var csrfToken = $('meta[name="csrf-token"]').attr('content');
                var selectedBrand = $('#brand_id').val();
                $.ajax({
                    type: "GET",
                    url: '{{ route('reports.brand.order.chart') }}',
                    async: true,
                    data: {
                        _token: csrfToken,
                        chart_data: value,
                        Date: date,
                        selectedBrand: selectedBrand,
                    },
                    success: function(data) {
                        $('#loader').fadeOut();
                        $('.chart_data').html(data.html);
                        var seriesData = [];

                        data.NetSaleTotal.forEach(function(brand) {
                            var series = {
                                // P1-SEC-80 round 3 (C-2): ApexCharts writes a series name into the legend and the tooltip with innerHTML, and a brand's name is text somebody typed
                                name: $('<div>').text(brand.name == null ? '' : String(brand.name)).html(),
                                type: 'column',
                                data: brand.data,
                            };
                            seriesData.push(series);
                        });

                        (function() {
                            var options = {
                                series: seriesData,
                                chart: {
                                    height: 350,
                                    type: 'line',
                                    toolbar: {
                                        show: false
                                    },
                                },
                                stroke: {
                                    width: [0, 4]
                                },
                                colors: ['#F4B41ABF', 'var(--theme-color)','#D80027','#002333'],

                                xaxis: {
                                    categories: data.monthList,
                                },
                                yaxis: {
                                    labels: {
                                        formatter: function (value) {
                                            return value.toFixed(2); // Format y-axis labels to two decimal places
                                        }
                                    }
                                },
                                tooltip: {
                                    y: {
                                        formatter: function (value) {
                                            return value.toFixed(2); // Format tooltip values to two decimal places
                                        }
                                    }
                                }
                            };

                            var chart = new ApexCharts(document.querySelector(".traffic-chart"),
                                options);
                            chart.render();
                        })();
                    },
                    error: function(error) {
                        $('#loader').fadeOut();
                    }
                });
            }

            /* `aria-pressed` is the only record of the selection — the CSS selects on it too,
               so the announced state and the visible state cannot drift apart. The old parallel
               `active` class is what let this page look selected to a sighted user and selected
               to nobody else. */
            $(".chart-data").on("click", function() {
                $(".chart-data").attr('aria-pressed', 'false');
                $(this).attr('aria-pressed', 'true');
                var value = $(this).val();
                var date = $('#brand-date').val();

                fetchData(value, date);
            });

            fetchData($('.chart-data[aria-pressed="true"]').val(), $('#brand-date').val());

            /* Generate is no longer one of the period buttons, so it needs its own handler:
               it runs the `date-wise` branch against whatever is in the date field, which is
               what its `value` said when it was wearing the `chart-data` class. */
            $('.generate_button').on('click', function() {
                fetchData($(this).val(), $('#brand-date').val());
            });

            $('.filter-apply-btn').on('click', function() {
                var selectedBrand = $('#brand_id').val();

                var selectedValue = $('.chart-data[aria-pressed="true"]').val();
                var date = $('#brand-date').val();

                fetchData(selectedValue, date, selectedBrand);
            });

            $('#brand_id').on('change', function() {
                var selectedBrand = $(this).val();
            });

        });
    </script>
    <script>
        $(document).ready(function() {
            $('.exportChartButton').click(function() {
                $.ajax({
                    url: '{{ route('brand.order.export') }}',
                    method: 'GET',
                    success: function(data) {
                        $('#loader').fadeOut();

                        {{-- A failed export used to be entirely silent: no file, no message, and not even a
                             spinner -- #loader is display:none and nothing on this path ever shows it. The only
                             handling of a bad payload was console.error, which no merchant reads. Five of the six
                             handlers answered HTTP 500 on a session that had never fetched a chart; the sixth
                             returned an empty-string sentinel that passed every hasOwnProperty guard and
                             downloaded a file with nothing but a header row.

                             FOUR FAILURES, FOUR INSTRUMENTS, and none of them is redundant:
                               * error: catches the transport failure -- a dropped network, a session that expired
                                 mid-visit. It earns its place however well the handler is guarded.
                               * Array.isArray separates a real series from that '' sentinel BY TYPE.
                                 hasOwnProperty was true for the string, so it admitted what the loop cannot read.
                               * the length branch is what stops a header-only download, and it is NOT optional.
                                 The handler now defaults every key to [], so Array.isArray([]) is TRUE and the
                                 type guard passes on its own -- without this branch all six screens would hand
                                 over a header-only file in silence, turning one defect into six. It is also the
                                 right answer for a genuinely empty period: a header row is not an export.
                               * try/catch, because error: CANNOT see a throw inside success -- and
                                 data.NetSaleTotal[0].name is reachable with NetSaleTotal empty.
                             --}}
                        if (!Array.isArray(data.monthList) || !Array.isArray(data.NetSaleTotal)) {
                            show_toastr(@json(__('Error')), @json(__('Something went wrong. Please try again.')), 'error');
                            return;
                        }

                        if (data.monthList.length === 0) {
                            show_toastr(@json(__('Error')), @json(__('No records found')), 'error');
                            return;
                        }

                        {{-- THIRD, AND AFTER THE EMPTY-PERIOD BRANCH ON PURPOSE. The loop below reads
                             data.NetSaleTotal[0].name, so an empty series is a TypeError at i=0 -- which
                             error: cannot see, because it is thrown inside success. It is NOT an empty
                             period though: a period with no orders still yields one series of zeroes, so
                             [] here means no brand/category resolved at all. Folding it into the type
                             guard above (as first drafted) made an unprimed session -- the ordinary state
                             of a bookmarked report, where monthList is [] too -- report "Something went
                             wrong" instead of "No records found". Measured by driving the rendered
                             handler against the real payload shapes. --}}
                        if (data.NetSaleTotal.length < 1) {
                            show_toastr(@json(__('Error')), @json(__('Something went wrong. Please try again.')), 'error');
                            return;
                        }

                        try {
                            {{-- Translated header, CSV-quoted. A merchant reading the admin in Arabic was
                                 handed a CSV with English column names, and the file carried no
                                 byte-order mark even though column 1 is already an Arabic month
                                 name from ReportController::yearMonth(). The U+FEFF prefix is
                                 that mark -- encodeURI turns it into %EF%BB%BF.
                                 The quoting is load-bearing and only in English: encodeURI does
                                 NOT escape a comma, and the settled label "Order value, before
                                 discounts" carries one in en.json and in the 14 locales that
                                 fall back to it, so an unquoted join adds a column and
                                 misaligns every field after it. ar.json translates it
                                 comma-free, so an Arabic-only check of this would pass. --}}
                            var header = [
                                @json(__('Duration')),
                                @json(__('Brand')),
                                @json(__('Order value')),
                                @json(__('What this leaves out')),
                            ].map(function(h) {
                                return '"' + String(h).replace(/"/g, '""') + '"';
                            }).join(',');

                            var csvContent = "data:text/csv;charset=utf-8,﻿" + header + "\n";

                            // P5-3: data.NetSaleTotal is an array of {name, data[]} series -- one per brand -- and the
                            // chart above walks every one (forEach at :108). The export read NetSaleTotal[0] on every row,
                            // so the file carried ONLY the first brand, repeated and stamped with its name. Walk every
                            // series, one row per (brand, period). The brand name is merchant-typed, so CSV-quote it;
                            // the period is a month name and the value is numeric, so neither carries a comma. The row stays a
                            // three-field template literal beginning `${data.monthList[i]}` -- ReportCsvHeaderLocalisationTest
                            // counts those fields against the header's column count, so the shape is load-bearing.
                            var csvField = function (v) {
                                return '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"';
                            };

                            {{-- P05-15. THE DISCLOSURE IS A COLUMN, repeated on every row, which is
                                 the same choice App\Support\Metrics\FigureCsv made for /analytics and
                                 for the same measured reason: a caveat in a header row or a trailing
                                 comment line does not survive sorting, filtering, or copying a range
                                 out of a spreadsheet -- and that is precisely what a merchant does to
                                 a downloaded file. A column cannot be separated from its number.

                                 The sentence comes from the server (`ReportFigureNote`, the same
                                 method this screen's own `:hint` calls), so it is already in this
                                 request's locale and cannot drift from the screen.

                                 QUOTING IS LOAD-BEARING, for exactly the reason the header's is:
                                 `encodeURI` does NOT escape a comma, and sentences in the
                                 MetricCaveat vocabulary carry them. Empty when the key is absent, so
                                 a session stored before this change still downloads a well-formed
                                 file instead of the word "undefined". --}}
                            var note = (typeof data.figureNote === 'string') ? data.figureNote : '';
                            {{-- ANA-TOP part 4. THE ROW'S OWN CAVEAT, NOT JUST THE SHARED ONE, and the
                                 review of that slice is why: the handler had started putting
                                 `figureCaveats` in the payload and this builder still read only
                                 `figureNote`, so the sentence about the second currency reached the
                                 JSON and stopped there. The merchant's file said nothing about it.

                                 The resolution is the SCREEN'S resolution, character for character:
                                 the chart blade's `:hint` is
                                 `($figureCaveats[$name] ?? '') !== '' ? $figureCaveats[$name] : orderValueHint()`,
                                 and this is the same choice in JavaScript. One column, because the
                                 per-row caveat already OPENS with `orderValueHint()` -- a second
                                 column would print that sentence twice. A branch not yet converted,
                                 or a session stored before this change, has no entry and falls back
                                 to the shared note exactly as before. --}}
                            var rowNote = function(name) {
                                var perRow = (data.figureCaveats && typeof data.figureCaveats[name] === 'string')
                                    ? data.figureCaveats[name]
                                    : '';

                                return perRow !== '' ? perRow : note;
                            };
                            data.NetSaleTotal.forEach(function(brand) {
                                for (var i = 0; i < data.monthList.length; i++) {
                                    var netSale = (brand.data && brand.data[i] != null) ? brand.data[i] : 0;
                                    csvContent += `${data.monthList[i]},${csvField(brand.name)},${netSale},${csvField(rowNote(brand.name))}\n`;
                                }
                            });

                            var encodedUri = encodeURI(csvContent);
                            var link = document.createElement("a");
                            link.setAttribute("href", encodedUri);
                            link.setAttribute("download", "exported_data.csv");
                            document.body.appendChild(link);
                            link.click();
                        } catch (e) {
                            show_toastr(@json(__('Error')), @json(__('Something went wrong. Please try again.')), 'error');
                        }
                    },
                    error: function(xhr) {
                        $('#loader').fadeOut();
                        show_toastr(@json(__('Error')),
                            (xhr && xhr.responseJSON && xhr.responseJSON.message)
                                ? xhr.responseJSON.message
                                : @json(__('Something went wrong. Please try again.')), 'error');
                    }
                });
            });


            $('.generate_button').prop('disabled', true);
            $('#brand-date').on('change', function() {
                // Check if a date is selected
                if ($(this).val() !== '') {
                    // Enable the "Generate" button
                    $('.generate_button').prop('disabled', false);
                } else {
                    // Disable the "Generate" button if no date is selected
                    $('.generate_button').prop('disabled', true);
                }
            });
        });
    </script>
@endpush
