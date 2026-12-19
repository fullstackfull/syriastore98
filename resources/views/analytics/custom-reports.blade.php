{{--
    `ANA-003`(b) — CUSTOM REPORTS. Define one, keep it, run it over any period, download it.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references, so a view written in the component
    shape renders perfect chrome, HTTP 200 and an EMPTY content area — measured in all four
    language/theme combinations. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on that shape
    because the failure is otherwise invisible.

    NOTHING HERE COMPUTES, FORMATS A FIGURE OR DECIDES WHAT ONE MEANS. Every number comes from
    `CustomReportRun`, every sentence about a number from `CustomReportDefinition` or
    `MetricCaveat`. A Blade that does arithmetic is a figure no test covers.

    BILINGUAL BY CONSTRUCTION: every string is `__()` and direction comes from the layout's own
    `dir`. There is no hard-coded ltr/rtl and no directional margin in this file, so the grid
    mirrors with the page. `AnalyticsMessagesAreDeclaredTest` holds every key in both languages.

    THE DEFINITION IS PRINTED BESIDE THE FIGURES AND NOT BEHIND A TOOLTIP. `P05-04`: "a number that
    hides its own limits is worse than no number". A merchant-defined report needs this more than a
    fixed one, because nobody else has reviewed the combination of columns they chose — so the
    population, the row filter, the per-column rule and the meaning of each total are all on the
    page, and all in the downloaded file.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Custom Reports') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        {{-- `ss-breadcrumb__link` IS NOT DECORATION: `BreadcrumbContractTest` requires it on every
             breadcrumb anchor because without it the link keeps the host WorkDo theme's brand
             colour instead of the design-system token that is redefined per theme and per mode.
             This screen shipped without it and that ratchet is what found it. --}}
        <a class="ss-breadcrumb__link" href="{{ route('analytics.index') }}">{{ __('Analytics') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Custom Reports') }}
    </li>
@endsection

@section('content')
<div class="row mb-4">
    <div class="col-12">
        <p class="ss-muted">
            {{ __('Build a report from your own orders: choose what each row is, choose the columns, and run it over any period. Every column says what it counts.') }}
        </p>
    </div>
</div>

{{-- THE PERIOD, A GET FORM, SO IT IS IN THE URL — the same design and the same resolver as
     `/analytics`: a merchant can bookmark a period, send it to a colleague, or press back and get
     the period they were looking at. The selected report travels with it as a hidden field, so
     changing the period re-runs the SAME report rather than returning to the list. --}}
<div class="row mb-4">
    <div class="col-12">
        <div class="ss-card">
            <div class="ss-card__body">
                <form method="GET" action="{{ route('analytics.reports') }}" class="row g-2 align-items-end">
                    @if ($selected !== null)
                        <input type="hidden" name="report" value="{{ $selected->name() }}">
                    @endif

                    <div class="col-sm-4">
                        <label class="ss-field__label" for="ss_period">{{ __('Period') }}</label>
                        <select class="form-control" id="ss_period" name="ss_period">
                            @foreach ($periodOptions as $value => $words)
                                <option value="{{ $value }}" @selected($periodKey === $value)>{{ $words }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="col-sm-3">
                        <label class="ss-field__label" for="ss_from">{{ __('From') }}</label>
                        <input class="form-control" type="date" id="ss_from" name="ss_from" max="{{ $periodToday }}" value="{{ $periodFrom }}">
                    </div>

                    <div class="col-sm-3">
                        <label class="ss-field__label" for="ss_to">{{ __('To') }}</label>
                        <input class="form-control" type="date" id="ss_to" name="ss_to" max="{{ $periodToday }}" value="{{ $periodTo }}">
                    </div>

                    <div class="col-sm-2">
                        <button type="submit" class="ss-btn ss-btn--primary w-100">{{ __('Apply') }}</button>
                    </div>

                    <div class="col-12">
                        <p class="ss-field__hint mb-0">
                            {{ __('The two dates apply when the period is "a period I choose". A period longer than :count days is shortened, and the end is moved to today if it is later.', ['count' => \App\Support\Analytics\AnalyticsPeriod::MAX_SPAN_DAYS]) }}
                        </p>
                    </div>
                </form>

                {{-- `ANA-002`(e) — REUSE A WINDOW YOU ALREADY NAMED, AND NAME A NEW ONE.

                     These are the SAME rows `/analytics` lists, under the same screen key: a saved
                     period is a window, not a window belonging to one screen, and both screens share
                     `AnalyticsPeriod` and the `Manage Reports` door. The controller's note records why
                     a second key was rejected.

                     THE LINK CARRIES THE REPORT. Applying a saved period must not drop the report the
                     merchant is reading -- that would read as the screen having thrown their work
                     away, which is the same defect the schedule form's return target had. --}}
                @if (! empty($savedPeriods) && count($savedPeriods) > 0)
                    <div class="mt-3">
                        <h2 class="h6 mb-2">{{ __('Saved periods') }}</h2>
                        <ul class="list-unstyled d-flex flex-wrap gap-2 mb-0">
                            @foreach ($savedPeriods as $saved)
                                <li>
                                    <a class="ss-btn ss-btn--secondary ss-btn--sm"
                                       href="{{ route('analytics.reports', ['ss_view' => $saved->id] + ($selected === null ? [] : ['report' => $selected->name()])) }}">{{ $saved->name }}</a>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                {{-- SAVING IS A WRITE, so it is a POST with a token, and it posts the period that is
                     CURRENTLY ON SCREEN rather than whatever is in the select -- the two differ after
                     a clamp, and saving the un-clamped request would store a period the merchant has
                     never actually seen.

                     `filters[...]`, NOT flat keys: `SavedViewController::store()` reads
                     `$request->input('filters')` and runs it through the screen's vocabulary, so flat
                     `ss_period` would sanitise to `[]` and the controller would refuse with "select at
                     least one filter" on a screen where one is always selected. --}}
                <form method="POST" action="{{ route('saved-views.store') }}" class="row g-2 align-items-end mt-2">
                    @csrf
                    <input type="hidden" name="screen" value="{{ \App\Http\Controllers\MerchantAnalyticsController::SCREEN }}">
                    <input type="hidden" name="filters[ss_period]" value="{{ $periodKey }}">
                    <input type="hidden" name="filters[ss_from]" value="{{ $periodFrom }}">
                    <input type="hidden" name="filters[ss_to]" value="{{ $periodTo }}">

                    <div class="col-sm-6">
                        <label class="ss-field__label" for="saved_period_name">{{ __('Save this period as') }}</label>
                        <input class="form-control" type="text" id="saved_period_name" name="name" maxlength="60"
                               placeholder="{{ __('e.g. Ramadan campaign') }}">
                    </div>

                    <div class="col-sm-3">
                        <button type="submit" class="ss-btn ss-btn--secondary w-100">{{ __('Save') }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="row">
    {{-- THE SAVED REPORTS. A STORE-LEVEL LIST, and the screen says so beside the delete control:
         `CustomReportDefinitions`'s docblock records the decision and its consequence, and a
         merchant who can delete a colleague's definition should be told that is what they are
         doing. --}}
    <div class="col-xl-4">
        <div class="ss-card">
            <div class="ss-card__body">
                <h2 class="h5 mb-1">{{ __('Saved reports') }}</h2>

                <p class="ss-muted">
                    {{ __('Everyone in this store who can read reports sees and may change these.') }}
                </p>

                @if ($definitions === [])
                    <x-ss.empty
                        :title="__('No saved reports yet')"
                        :body="__('Define one with the form beside this list. It will be kept until you delete it.')" />
                @else
                    <ul class="list-unstyled mb-0">
                        @foreach ($definitions as $definition)
                            <li class="d-flex flex-wrap align-items-center justify-content-between gap-2 py-2 border-bottom">
                                <div>
                                    <a href="{{ route('analytics.reports', array_merge($exportQuery, ['report' => $definition->name()])) }}"
                                       @class(['ss-link', 'fw-bold' => $selected !== null && $selected->name() === $definition->name()])>
                                        {{ $definition->name() }}
                                    </a>

                                    <p class="ss-field__hint mb-0">
                                        {{ $dimensions[$definition->dimension()] ?? $definition->dimension() }}
                                    </p>
                                </div>

                                {{-- A DELETE IS A WRITE AND A DESTRUCTION, so it is a POST with a token
                                     and a method override, and the name travels in the BODY — it is
                                     merchant-typed text that may contain a slash or Arabic letters, and
                                     a path segment is where each of those is a separate encoding
                                     problem. --}}
                                {{-- `.show_confirm`, NOT A RAW `confirm()`. This form shipped with
                                     `onsubmit="return confirm(...)"`, which `ConfirmationDialogContractTest`
                                     counts and refuses: the browser's own dialog is not translated by
                                     anything here -- its Cancel/OK buttons are the BROWSER's locale,
                                     not the merchant's -- while `custom.js`'s shared handler reads
                                     `data-confirm`, `data-text`, `data-text-yes` and `data-text-no`, so
                                     every word of the question is a `__()` key. All four are passed,
                                     because that handler substitutes HARDCODED ENGLISH for any one it
                                     does not find. It calls `e.preventDefault()` first and submits the
                                     closest form itself on Yes, so the destruction still happens only
                                     after an answer. --}}
                                <form method="POST" action="{{ route('analytics.reports.destroy') }}">
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="name" value="{{ $definition->name() }}">
                                    <button type="submit" class="ss-btn ss-btn--ghost ss-btn--sm show_confirm"
                                            data-confirm="{{ __('Delete this report for everyone in the store?') }}"
                                            data-text="{{ __('The saved definition is removed for every employee of this store. Any scheduled send of it will stop.') }}"
                                            data-text-yes="{{ __('Delete') }}"
                                            data-text-no="{{ __('Cancel') }}">
                                        {{ __('Delete') }}
                                    </button>
                                </form>
                            </li>
                        @endforeach
                    </ul>

                    <p class="ss-field__hint mt-2 mb-0">
                        {{ __('A store can keep :count reports.', ['count' => $maxReports]) }}
                    </p>
                @endif

                {{-- A STANDING REQUEST FOR A REPORT THAT NO LONGER EXISTS.

                     This block is the ONLY place in the product such a schedule can be seen. The list
                     beside a report is drawn inside the result card, and a deleted report cannot be
                     selected, so without this the schedule would send nothing, for ever, invisibly --
                     the "fails silently" shape the scheduling surface exists to prevent. The merchant
                     is told which report is missing and offered the two honest answers: save a report
                     under that name again, or stop the schedule. --}}
                @if ($orphanSchedules !== [])
                    <x-ss.attention :title="__('Scheduled sends with no report')" severity="warning" class="mt-3">
                        <p class="mb-2">
                            {{ __('These scheduled sends name a report that is no longer saved, so nothing is being sent. Save a report under the same name again, or stop the send.') }}
                        </p>

                        <ul class="list-unstyled mb-0">
                            @foreach ($orphanSchedules as $schedule)
                                <li class="d-flex flex-wrap align-items-center justify-content-between gap-2 py-2">
                                    <div>
                                        <span class="fw-bold">{{ $schedule->name }}</span>

                                        <p class="ss-field__hint mb-0">
                                            {{ __('Report: :name', ['name' => $schedule->custom_report_name]) }}
                                        </p>
                                    </div>

                                    <form method="POST"
                                          action="{{ route('analytics.schedules.destroy', $schedule->id) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="ss-btn ss-btn--ghost ss-btn--sm">{{ __('Stop') }}</button>
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    </x-ss.attention>
                @endif
            </div>
        </div>
    </div>

    {{-- THE BUILDER. Three decisions and a name, in the order a merchant makes them. --}}
    <div class="col-xl-8">
        <div class="ss-card">
            <div class="ss-card__body">
                <h2 class="h5 mb-1">{{ __('Define a report') }}</h2>

                <p class="ss-muted">
                    {{ __('Saving a report under a name you already use replaces it.') }}
                </p>

                {{-- THE THREE REQUIRED CONTROLS ON THIS SCREEN CARRY `ss-label__required` AND
                     `aria-required`, and they shipped without either: `RequiredFieldMarkerTest` is what
                     found it, which that file records as the fifth time it has. The marker is
                     `aria-hidden`, so it DRAWS the constraint and does not announce it -- hence both.
                     All three are genuinely refused by the handler when absent
                     (`MerchantAnalyticsController::storeCustomReport()` and `::storeSchedule()`), so
                     none is a marker added to satisfy a census. `How often` is deliberately NOT marked:
                     its first option is the cadence the handler applies anyway. --}}
                <form method="POST" action="{{ route('analytics.reports.store') }}" class="row g-3">
                    @csrf

                    <div class="col-md-6">
                        <label class="ss-field__label" for="report_name">{{ __('Name') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input class="form-control" type="text" id="report_name" name="name"
                               maxlength="{{ \App\Support\Reports\CustomReportDefinition::MAX_NAME }}"
                               value="{{ $selected !== null ? $selected->name() : '' }}"
                               aria-describedby="report_name_hint" required aria-required="true">
                        <p class="ss-field__hint" id="report_name_hint">
                            {{ __('What you will look for in the list, for example "Sales by week".') }}
                        </p>
                    </div>

                    <div class="col-md-6">
                        <label class="ss-field__label" for="report_dimension">{{ __('Each row is') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <select class="form-control" id="report_dimension" name="dimension"
                                aria-describedby="report_dimension_hint" required aria-required="true">
                            @foreach ($dimensions as $value => $words)
                                <option value="{{ $value }}"
                                    @selected($selected !== null && $selected->dimension() === $value)>{{ $words }}</option>
                            @endforeach
                        </select>
                        <p class="ss-field__hint" id="report_dimension_hint">
                            {{ __('A date grouping lists every period, so a quiet week shows as zero instead of going missing.') }}
                        </p>
                    </div>

                    {{-- THE COLUMNS. Checkboxes and not a multi-select: a merchant has to see every
                         column's own definition to choose between them, and a `<select multiple>` has
                         nowhere to put five sentences. Each checkbox carries its measure's rule through
                         `aria-describedby`, so the rule is announced with the choice rather than being
                         a paragraph a screen reader meets afterwards. --}}
                    <div class="col-12">
                        <fieldset>
                            <legend class="ss-field__label">{{ __('Columns') }}</legend>

                            <p class="ss-field__hint">
                                {{ __('Choose up to :count. Each one says exactly what it counts and what it leaves out.', ['count' => $maxMeasures]) }}
                            </p>

                            @foreach ($measures as $value => $words)
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" name="measures[]"
                                           id="measure_{{ $value }}" value="{{ $value }}"
                                           aria-describedby="measure_{{ $value }}_hint"
                                           @checked($selected !== null && $selected->hasMeasure($value))>
                                    <label class="form-check-label" for="measure_{{ $value }}">
                                        {{ $words }}
                                    </label>
                                    <p class="ss-field__hint mb-0" id="measure_{{ $value }}_hint">
                                        {{ \App\Support\Reports\CustomReportDefinition::measureDefinition($value) }}
                                    </p>
                                </div>
                            @endforeach
                        </fieldset>
                    </div>

                    <div class="col-md-6">
                        <label class="ss-field__label" for="report_state">{{ __('Only orders in this state') }}</label>
                        <select class="form-control" id="report_state" name="order_state"
                                aria-describedby="report_state_hint">
                            <option value="">{{ __('Every state') }}</option>
                            @foreach ($orderStates as $value => $words)
                                <option value="{{ $value }}"
                                    @selected($selected !== null && $selected->orderState() === $value)>{{ $words }}</option>
                            @endforeach
                        </select>
                        <p class="ss-field__hint" id="report_state_hint">
                            {{ __('The state an order is in NOW, not the state it was in during the period.') }}
                        </p>
                    </div>

                    <div class="col-12">
                        <button type="submit" class="ss-btn ss-btn--primary">{{ __('Save and run') }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

@if ($run !== null && $selected !== null)
    {{-- THE RESULT. Everything that qualifies the figures sits ABOVE them, because it describes
         what they are — not as a dismissable toast, which would leave a merchant reading numbers
         with nothing on screen saying what they cover. --}}
    <div class="row">
        <div class="col-12">
            <div class="ss-card mt-4">
                <div class="ss-card__body">
                    <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
                        <div>
                            <h2 class="h5 mb-1">{{ $selected->name() }}</h2>

                            <p class="ss-muted mb-1">
                                {{ __('Period') }}: {{ $periodLabel }} ({{ $periodFrom }} – {{ $periodTo }})
                            </p>
                        </div>

                        <a class="ss-btn ss-btn--secondary ss-btn--sm"
                           href="{{ route('analytics.reports.export', $exportQuery) }}">
                            {{ __('Download this report') }}
                        </a>
                    </div>

                    <ul class="ss-muted">
                        <li>{{ \App\Support\Reports\CustomReportDefinition::dimensionDefinition($selected->dimension()) }}</li>
                        <li>{{ $selected->filterNote() }}</li>
                        <li>{{ \App\Support\Reports\CustomReportDefinition::populationNote() }}</li>
                    </ul>

                    {{-- THE CAVEATS AND THE COUNTS. A caveat says a KIND of thing is missing; a note
                         says how much. `P05-04` asks for both, and `MetricCaveat::message()` is the
                         shared wording so this screen cannot describe a limitation differently from
                         the analytics tiles or the finance export. --}}
                    @if ($run->caveats() !== [] || $run->notes() !== [])
                        <x-ss.attention :title="__('What this leaves out')" severity="warning" class="mb-3">
                            @foreach ($run->caveats() as $caveat)
                                <li>{{ \App\Support\Metrics\MetricCaveat::message($caveat) }}</li>
                            @endforeach
                            @foreach ($run->notes() as $note)
                                <li>{{ $note }}</li>
                            @endforeach
                        </x-ss.attention>
                    @endif

                    @if ($run->rows() === [])
                        <x-ss.empty
                            :title="__('Nothing to show for this period')"
                            :body="__('No orders in this store fall inside the period you chose.')" />
                    @else
                        {{-- WRAPPED, so a rows-shaped figure cannot make the PAGE scroll sideways at
                             phone width. `P05-17`, and the property the analytics screens are held to
                             by `DashboardTablesCannotOverflowThePageTest`. --}}
                        <div class="table-responsive">
                            <table class="table ss-table ss-table--stack">
                                <caption class="ss-visually-hidden">
                                    {{ $selected->name() }} — {{ $periodLabel }}
                                </caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ $dimensions[$selected->dimension()] ?? $selected->dimension() }}</th>
                                        @foreach ($selected->measureKeys() as $measure)
                                            <th scope="col">
                                                {{ $measures[$measure] ?? $measure }}
                                                @if (\App\Support\Reports\CustomReportRun::isMoney($measure))
                                                    <span class="ss-muted">({{ $run->currency() }})</span>
                                                @endif
                                            </th>
                                        @endforeach
                                        <th scope="col">{{ __('Covers the whole row') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($run->rows() as $row)
                                        <tr>
                                            {{-- The bucket is this row's HEADER and not another cell:
                                                 with plain `<td>`s a screen reader announces a number
                                                 with no indication of WHICH day or state it belongs
                                                 to. --}}
                                            <th scope="row">{{ $row['label'] }}</th>

                                            @foreach ($selected->measureKeys() as $measure)
                                                <td>
                                                    @if ($row['values'][$measure] === null)
                                                        {{-- NEVER A ZERO HERE. An average with no
                                                             orders behind it is not "nothing"; it is
                                                             not a figure at all, and printing 0.00
                                                             would be a different claim. --}}
                                                        {{ __('Not available') }}
                                                    @elseif (\App\Support\Reports\CustomReportRun::isMoney($measure))
                                                        {{ \App\Support\Metrics\MoneyText::amount((float) $row['values'][$measure], $run->currency()) }}
                                                    @else
                                                        {{ number_format((int) $row['values'][$measure]) }}
                                                    @endif
                                                </td>
                                            @endforeach

                                            <td>
                                                @if ($row['partial'])
                                                    <span class="ss-badge ss-badge--warning">{{ __('Part of the period only') }}</span>
                                                @else
                                                    {{ __('Yes') }}
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <th scope="row">{{ __('Total') }}</th>
                                        @foreach ($selected->measureKeys() as $measure)
                                            <td>
                                                @if (($run->totals()[$measure] ?? null) === null)
                                                    {{ __('Not available') }}
                                                @elseif (\App\Support\Reports\CustomReportRun::isMoney($measure))
                                                    {{ \App\Support\Metrics\MoneyText::amount((float) $run->totals()[$measure], $run->currency()) }}
                                                @else
                                                    {{ number_format((int) $run->totals()[$measure]) }}
                                                @endif
                                            </td>
                                        @endforeach
                                        <td></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>

                    {{-- `ANA-003`(b) — SCHEDULE THIS REPORT, AND SEE WHAT WAS SENT.

                         INSIDE THE RESULT CARD AND NOT IN A SECTION OF ITS OWN, because what gets
                         scheduled is THIS report with THIS period: a scheduling form that was not
                         beside the report it schedules is a form a merchant has to guess the subject
                         of. The period travels as hidden fields exactly as the analytics screen's own
                         schedule form sends it — clamps included, since storing the un-clamped request
                         would save a window the merchant has never seen.

                         THE RECIPIENT IS NOT A FIELD. It is the signed-in employee's own account
                         address, shown so they know where the file goes. An e-mail input here would
                         make this an authenticated mail relay: store figures to any address on the
                         internet, on a timer.

                         THE "LAST SENT" COLUMN IS THE POINT OF THE TABLE. Delivery depends on the
                         server running `php artisan schedule:run`, which the project's own readiness
                         notes record as unverified for production — so a schedule that has never fired
                         must look different from one that is working, or its absence looks like
                         success. --}}
                    <div class="mt-4 pt-3 border-top">
                        <h3 class="h6 mb-1">{{ __('Scheduled sends of this report') }}</h3>

                        <p class="ss-muted">
                            {{ __('Sent to your own account address, :email, and to nobody else.', ['email' => auth('web')->user()?->email]) }}
                        </p>

                        @if ($schedules !== [])
                            <div class="table-responsive">
                                <table class="table ss-table ss-table--stack">
                                    <caption class="ss-visually-hidden">
                                        {{ __('Scheduled sends of this report') }} — {{ $selected->name() }}
                                    </caption>
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('Name') }}</th>
                                            <th scope="col">{{ __('How often') }}</th>
                                            <th scope="col">{{ __('Last sent') }}</th>
                                            <th scope="col">{{ __('Action') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($schedules as $schedule)
                                            <tr>
                                                <th scope="row">{{ $schedule->name }}</th>
                                                <td>{{ $scheduleFrequencies[$schedule->frequency] ?? $schedule->frequency }}</td>
                                                <td>
                                                    {{-- A PAUSED SCHEDULE MUST NOT READ AS A LIVE ONE, and this
                                                         sentence sits FIRST because it governs what follows: a
                                                         date below it is the last send, never evidence that
                                                         sending continues. --}}
                                                    @if (! $schedule->is_active)
                                                        <span class="ss-stat__hint d-block">{{ __('Paused — not being sent') }}</span>
                                                    @endif

                                                    @if ($schedule->hasEverRun())
                                                        <span class="ss-num">{{ \App\Models\Utility::dateFormat($schedule->last_run_at) }}</span>
                                                        {{-- `dir="ltr"`: a clock is read left to right in both
                                                             languages, and the pattern is the merchant's own
                                                             `site_time_format` rather than a literal. --}}
                                                        <span class="ss-num" dir="ltr">{{ \App\Models\Utility::timeFormat($schedule->last_run_at) }}</span>
                                                        @if ($schedule->last_outcome !== \App\Models\AnalyticsReportSchedule::OUTCOME_SENT)
                                                            <span class="ss-stat__hint">{{ $scheduleOutcomes[$schedule->last_outcome] ?? $schedule->last_outcome }}</span>
                                                        @endif
                                                    @else
                                                        {{ __('Never sent yet') }}
                                                    @endif
                                                </td>
                                                <td>
                                                    {{-- THE DESIRED STATE IS POSTED, NOT TOGGLED: a toggle
                                                         applied twice — a double submit, a back button, two
                                                         tabs — lands on the opposite of what was pressed. --}}
                                                    <form method="POST"
                                                          action="{{ route('analytics.schedules.active', $schedule->id) }}"
                                                          class="d-inline">
                                                        @csrf
                                                        <input type="hidden" name="active" value="{{ $schedule->is_active ? 0 : 1 }}">
                                                        <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">
                                                            {{ $schedule->is_active ? __('Pause') : __('Resume') }}
                                                        </button>
                                                    </form>

                                                    <form method="POST"
                                                          action="{{ route('analytics.schedules.destroy', $schedule->id) }}"
                                                          class="d-inline">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">{{ __('Stop') }}</button>
                                                    </form>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>

                            <p class="ss-stat__hint">
                                {{ __('A scheduled export is sent by the server, not by your browser. If a report says it has never been sent, the server\'s scheduler may not be running — ask whoever administers it.') }}
                            </p>

                            <p class="ss-stat__hint">
                                {{ __('Pausing keeps the name, the period and the cadence; stopping deletes them.') }}
                            </p>
                        @endif

                        <form method="POST" action="{{ route('analytics.schedules.store') }}" class="row g-2 align-items-end mt-2">
                            @csrf
                            <input type="hidden" name="custom_report" value="{{ $selected->name() }}">
                            <input type="hidden" name="ss_period" value="{{ $periodKey }}">
                            <input type="hidden" name="ss_from" value="{{ $periodFrom }}">
                            <input type="hidden" name="ss_to" value="{{ $periodTo }}">

                            <div class="col-sm-5">
                                <label class="ss-field__label" for="schedule_name">{{ __('E-mail me this report') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                <input class="form-control" type="text" id="schedule_name" name="name" maxlength="60"
                                       value="{{ $selected->name() }}" required aria-required="true">
                            </div>

                            <div class="col-sm-4">
                                <label class="ss-field__label" for="schedule_frequency">{{ __('How often') }}</label>
                                <select class="form-control" id="schedule_frequency" name="frequency">
                                    @foreach ($scheduleFrequencies as $value => $words)
                                        <option value="{{ $value }}">{{ $words }}</option>
                                    @endforeach
                                </select>
                            </div>

                            <div class="col-sm-3">
                                <button type="submit" class="ss-btn ss-btn--secondary w-100">{{ __('Start sending') }}</button>
                            </div>
                        </form>
                    </div>

                        {{-- WHAT EACH TOTAL MEANS. Two of the five are NOT the column added up, and a
                             merchant who adds the column themselves and gets a different number will
                             believe the screen is broken. Saying it is cheaper than being disbelieved,
                             and it is the same sentence the downloaded file carries. --}}
                        <ul class="ss-field__hint mb-0">
                            @foreach ($selected->measureKeys() as $measure)
                                <li>
                                    <strong>{{ __('Total of :column', ['column' => $measures[$measure] ?? $measure]) }}</strong>
                                    — {{ \App\Support\Reports\CustomReportRun::totalMeaning($measure) }}
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endif

{{-- `MKT-001` (b) — the reverse marketing link, the same shared partial every Reports-menu screen
     carries so a merchant reading their numbers can step across to acting on them. The gate lives
     in the partial, never here. --}}
<div class="text-end d-flex all-button-box justify-content-md-end justify-content-center">
    @include('marketing._marketing_link')
</div>
@endsection
