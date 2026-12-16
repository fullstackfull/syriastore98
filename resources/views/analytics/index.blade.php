{{--
    THE MERCHANT ANALYTICS SCREEN. P5-4 / ANA-001…ANA-004.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references, so a view written in the component
    shape renders perfect chrome, HTTP 200 and an EMPTY content area — measured, in all four
    language/theme combinations. tests/Unit/Ui/SlotLayoutViewsRenderTest fails on that shape because
    the failure is otherwise invisible.

    EVERY TILE'S TEXT COMES FROM THE FIGURES CLASS, not from this file. The label is the only string
    chosen here; the period and the caveat are computed beside the number they qualify, so a figure
    and its own limits cannot drift apart in a later edit of one file. `value` of null renders as
    "Not available" through the component — never as a zero, which would be a different claim.

    NOTHING HERE COMPUTES, FORMATS OR ROUNDS. If a number needs working out, it belongs in
    App\Support\Metrics\MerchantAnalyticsFigures where a test can see it; a Blade that does
    arithmetic is a figure no test covers.

    BILINGUAL BY CONSTRUCTION: every string is `__()`, and direction comes from the layout's own
    `dir` (the admin side follows the locale, not a SITE_RTL setting). There is no hard-coded ltr/rtl
    and no directional margin in this file, so the grid mirrors with the page.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Analytics') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Analytics') }}
    </li>
@endsection

@section('action-button')
    {{-- `MKT-001` (b) — THE REVERSE DIRECTION. The traceability row said of this clause: *"No
         analytics, report or finance screen links to any marketing screen. Buildable with no owner
         decision: it is the mirror of (a), one shared partial plus an include."* This is the
         include; the gate is the DESTINATION's predicate and lives in the partial, never here. --}}
    <div class="text-end d-flex all-button-box justify-content-md-end justify-content-center">
        @include('marketing._marketing_link')
    </div>
@endsection


@section('content')
<div class="row mb-4">
    <div class="col-12">
        <p class="ss-muted">
            {{ __('How the store has been doing. Every figure states the period it covers and what it leaves out.') }}
        </p>
    </div>
</div>

{{-- ANA-002 — THE PERIOD FILTER AND THE SAVED PERIODS.

     A GET FORM, SO THE PERIOD IS IN THE URL. That is the whole design: a merchant can bookmark a
     period, send it to a colleague, or press back and get the period they were looking at. A POST
     would hide the state in a session and break all three. It also means there is no CSRF token to
     reason about, because nothing is written — and the one thing that IS written (a saved period)
     has its own POST form below with its own token.

     `ss_period` is a SELECT over `AnalyticsPeriod::options()`, which is built from the same
     constant `fromRequest()` validates against, so an option cannot be offered without being
     accepted or accepted without being offered. The custom dates are `type="date"`, which gives the
     browser's own picker and an ISO value; the server re-parses them strictly anyway, because a
     `type="date"` input is a hint to a browser and not a guarantee about bytes.

     THE CLAMP NOTICE IS NOT A TOAST. When a requested period was shortened or moved, the sentence
     sits above the figures it applies to and stays there, because it describes what these numbers
     cover. A dismissable toast would leave a merchant reading a window that is not the one they
     asked for with nothing on screen saying so. --}}
<div class="row mb-4">
    <div class="col-12">
        <div class="ss-card">
            <div class="ss-card__body">
                <form method="GET" action="{{ route('analytics.index') }}" class="row g-2 align-items-end">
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
                        {{-- `max` IS DEFENCE IN DEPTH AND NOT THE CONTROL. A future start date was a
                             live 500 (see AnalyticsPeriod::custom()); the server fix is what closes it,
                             and this only stops the browser offering a day that has not happened. A
                             `type="date"` input is a hint to a browser, never a guarantee about bytes. --}}
                        <input class="form-control" type="date" id="ss_from" name="ss_from" max="{{ $periodToday }}" value="{{ $periodFrom }}">
                    </div>

                    <div class="col-sm-3">
                        <label class="ss-field__label" for="ss_to">{{ __('To') }}</label>
                        <input class="form-control" type="date" id="ss_to" name="ss_to" max="{{ $periodToday }}" value="{{ $periodTo }}">
                    </div>

                    <div class="col-sm-2">
                        <button type="submit" class="ss-btn ss-btn--primary w-100">{{ __('Apply') }}</button>
                    </div>

                    {{-- The two date inputs only matter for the custom option, and saying so in text
                         rather than hiding them with JavaScript keeps the form usable with scripting
                         off — and keeps the hint available to a screen reader, which a `display:none`
                         would not. --}}
                    <div class="col-12">
                        <p class="ss-field__hint mb-0">
                            {{ __('The two dates apply when the period is "a period I choose". A period longer than :count days is shortened, and the end is moved to today if it is later.', ['count' => \App\Support\Analytics\AnalyticsPeriod::MAX_SPAN_DAYS]) }}
                        </p>
                    </div>
                </form>

                @if (! empty($savedPeriods) && count($savedPeriods) > 0)
                    <div class="mt-3">
                        <h2 class="h6 mb-2">{{ __('Saved periods') }}</h2>
                        <ul class="list-unstyled d-flex flex-wrap gap-2 mb-0">
                            @foreach ($savedPeriods as $saved)
                                <li>
                                    <a class="ss-btn ss-btn--secondary ss-btn--sm"
                                       href="{{ route('analytics.index', ['ss_view' => $saved->id]) }}">{{ $saved->name }}</a>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                {{-- SAVING IS A WRITE, so it is a POST with a token, and it posts the period that is
                     CURRENTLY ON SCREEN rather than whatever is in the select — the two differ after a
                     clamp, and saving the un-clamped request would store a period the merchant has
                     never actually seen. --}}
                <form method="POST" action="{{ route('saved-views.store') }}" class="row g-2 align-items-end mt-2">
                    @csrf
                    <input type="hidden" name="screen" value="analytics">

                    {{-- `filters[...]`, NOT flat keys. `SavedViewController::store()` reads
                         `$request->input('filters')` and runs it through the screen's vocabulary; flat
                         `ss_period` would sanitise to `[]` and the controller would answer "Select at
                         least one filter before saving a view" on a screen where one is always
                         selected. Measured against the controller rather than guessed from the form. --}}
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

{{-- ANA-003 — SCHEDULED EXPORTS OF THIS FILE.

     THE "LAST SENT" COLUMN IS THE POINT OF THIS TABLE, not decoration. Delivery depends on the
     server running `php artisan schedule:run` every minute, and the project's own Phase 7 readiness
     notes record that as an UNVERIFIED item for production — "a deployment without a scheduler
     passes §4–§10 and fails silently". A schedule that has never fired must therefore look
     different from one that is working, or its absence looks like success. So each row says when it
     last ran and how that run ended, and a row that has never run says so in words.

     THE RECIPIENT IS NOT A FIELD. It is the signed-in employee's own account address, shown so the
     merchant knows where the file goes. An e-mail input here would make this an authenticated mail
     relay: store figures to any address on the internet, on a timer.

     The form posts the period that is CURRENTLY ON SCREEN, clamps included, for the same reason the
     saved-period form does — saving the un-clamped request would store a window the merchant has
     never seen. --}}
<div class="row mb-4">
    <div class="col-12">
        <div class="ss-card">
            <div class="ss-card__body">
                <h2 class="h5 mb-1">{{ __('Scheduled exports') }}</h2>

                <p class="ss-muted">
                    {{ __('Receive this file by e-mail on a schedule, at :email.', ['email' => auth('web')->user()?->email]) }}
                </p>

                @if (! empty($schedules) && count($schedules) > 0)
                    {{-- P2.5-TBL-RESIDUAL, and it is two changes for two reasons.

                         `.ss-table ss-table--stack` on all three tables of this screen: static markup
                         no library initialises, so `table.dataTable` would never match and
                         `.ss-dt-card-body` would be inert. `.ss-table` mirrors by `text-align: start`
                         with no RTL arm, rules its rows in both themes, and drops the vendored
                         uppercase that Arabic cannot render; `--stack` turns each row into one
                         labelled block below 768px and is what observeStackedTables() selects in
                         order to state the ARIA roles that `display: block` destroys.

                         `.ss-table-wrap` ALONGSIDE Bootstrap's `.table-responsive`, not instead of
                         it, because each of these three tables holds a `<caption
                         class="ss-visually-hidden">`. That class is `position: absolute !important`,
                         and GAP-378 measured what an absolutely positioned descendant of a STATIC
                         scroll container does to a phone layout: +484px of document overflow on
                         /platform/approvals, from a single visually hidden label whose containing
                         block sat outside the wrapper. `.ss-table-wrap` is `position: relative`, so
                         the caption resolves inside the scroller. Bootstrap's own `.table-responsive`
                         is deliberately NOT changed -- it wraps the grids of all 70 vendored modules,
                         whose action dropdowns rely on escaping it -- so the two classes sit together
                         and `ScrollWrapperIsAPositioningContextTest` keeps that division. --}}
                    <div class="table-responsive ss-table-wrap">
                        <table class="table ss-table ss-table--stack">
                            <caption class="ss-visually-hidden">{{ __('Scheduled exports') }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Name') }}</th>
                                    <th scope="col">{{ __('Period') }}</th>
                                    <th scope="col">{{ __('How often') }}</th>
                                    <th scope="col">{{ __('Last sent') }}</th>
                                    <th scope="col">{{ __('Action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($schedules as $schedule)
                                    <tr>
                                        <th scope="row">{{ $schedule->name }}</th>
                                        {{-- P05-16. THREE CELLS HERE PRINTED WHAT NO MERCHANT SHOULD BE SHOWN: the
                                             period's internal key, the outcome's internal code, and a date from
                                             `toDayDateTimeString()`, which is English whatever the locale. The
                                             period is named the way the period control names it; the outcome is
                                             a sentence from the model; the date is formatted for the reader's
                                             language. A key this version has no name for is still shown as
                                             itself -- hiding it would lose the only clue to a stale row. --}}
                                        <td>{{ $schedule->period_key === 'custom'
                                            ? $schedule->period_from?->toDateString() . ' — ' . $schedule->period_to?->toDateString()
                                            : ($periodOptions[$schedule->period_key] ?? $schedule->period_key) }}</td>
                                        <td>{{ $scheduleFrequencies[$schedule->frequency] ?? $schedule->frequency }}</td>
                                        <td>
                                            {{-- ANA-003(d) — A PAUSED SCHEDULE MUST NOT READ AS A LIVE ONE.
                                                 Both of the states below print nothing about sending, so without
                                                 this sentence a report somebody paused last month and a report
                                                 whose scheduler has never run look identical in this column --
                                                 and the hint under the table then tells the merchant to go and
                                                 ask their administrator about a schedule they switched off
                                                 themselves. It sits FIRST because it governs what follows: a
                                                 date here is the last send, not evidence that sending continues. --}}
                                            @if (! $schedule->is_active)
                                                <span class="ss-stat__hint d-block">{{ __('Paused — not being sent') }}</span>
                                            @endif

                                            @if ($schedule->hasEverRun())
                                                <span class="ss-num">{{ $schedule->last_run_at->locale(app()->getLocale())->isoFormat('D MMMM YYYY') }}</span>
                                                {{-- J183. Was `->format('H:i')`, a hardcoded 24-hour clock on the one panel site that prints a
                                                     BARE time -- so a merchant who chose `10:30 PM` saw `22:30` here. `dir="ltr"` stays:
                                                     a clock is read left to right in both languages. --}}
                                                <span class="ss-num" dir="ltr">{{ \App\Models\Utility::timeFormat($schedule->last_run_at) }}</span>
                                                @if ($schedule->last_outcome !== \App\Models\AnalyticsReportSchedule::OUTCOME_SENT)
                                                    <span class="ss-stat__hint">{{ $scheduleOutcomes[$schedule->last_outcome] ?? $schedule->last_outcome }}</span>
                                                @endif
                                            @else
                                                {{ __('Never sent yet') }}
                                            @endif
                                        </td>
                                        <td>
                                            {{-- ANA-003(d) — PAUSE BESIDE STOP, because the screen had only STOP and
                                                 stop DELETES. A merchant silencing a daily report for a week lost the
                                                 name, the period and the cadence and rebuilt them from memory. The
                                                 engine could always do this: `ScheduledReportRunner::runDue()` has
                                                 filtered on `is_active` since ANA-003 and nothing ever wrote it after
                                                 creation.

                                                 THE DESIRED STATE IS POSTED, NOT TOGGLED. A toggle applied twice -- a
                                                 double submit, a back button, two tabs -- lands on the opposite of
                                                 what was pressed. The hidden `active` makes the request say what it
                                                 means, so pressing Pause twice leaves it paused.

                                                 TWO FORMS AND NOT ONE, and `d-inline` on both so they sit on one row
                                                 in either direction without a directional margin. --}}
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

                    {{-- ANA-003(d). The two controls look alike and do very different things, so the
                         difference is stated rather than left to be discovered by a merchant who meant
                         to pause and finds their configuration gone. --}}
                    <p class="ss-stat__hint">
                        {{ __('Pausing keeps the name, the period and the cadence; stopping deletes them.') }}
                    </p>
                @else
                    {{-- P02-I3 residual, and the easiest one to see once it is named: the form that
                         creates a scheduled export is immediately below this, so "what to do next" was
                         on screen and unsaid. --}}
                    <x-ss.empty
                        :title="__('You have no scheduled exports.')"
                        :body="__('Use the form below to have this report e-mailed to you on a schedule.')"
                        icon="calendar-time" />
                @endif

                <form method="POST" action="{{ route('analytics.schedules.store') }}" class="row g-2 align-items-end mt-2">
                    @csrf
                    <input type="hidden" name="ss_period" value="{{ $periodKey }}">
                    <input type="hidden" name="ss_from" value="{{ $periodFrom }}">
                    <input type="hidden" name="ss_to" value="{{ $periodTo }}">

                    <div class="col-sm-5">
                        <label class="ss-field__label" for="schedule_name">{{ __('Send this period as') }}</label>
                        <input class="form-control" type="text" id="schedule_name" name="name" maxlength="60"
                               placeholder="{{ __('e.g. Monday morning numbers') }}">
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
                        <button type="submit" class="ss-btn ss-btn--secondary w-100">{{ __('Schedule') }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

{{-- ANA-009 — A FLOOR ON A METRIC, AND THE MERCHANT SETS IT.

     THE WHOLE POINT OF THIS CARD IS THAT THE NUMBER IS THEIRS. The traceability row for ANA-009
     names the trap rather than the feature: deciding what counts as a "drop" — 20%? against last
     week? against the same week last year? — is a BUSINESS POLICY, and this project does not invent
     those. So nothing is pre-filled, nothing is suggested, and a store with every field blank has
     no alerts at all. That is the shipped state.

     IT IS A FLOOR, NOT A TREND, and the card says so in those words. A merchant who reads
     "alerts" and expects anomaly detection has been misled by the heading, so the hint states the
     comparison exactly: this period's figure is below the number you typed. Trend, seasonality and
     forecasting remain genuinely absent and the requirement row records that.

     A BLANK FIELD IS NOT A ZERO. Clearing a field switches that metric off; typing 0 asks to be
     told when the store takes nothing at all. Both are real instructions and the hint distinguishes
     them, because a form that silently treats one as the other is how a merchant ends up either
     spammed or unwatched without knowing which.

     WHERE THE ALERT GOES is stated too. It is written to the store's notifications — the same bell
     the rest of the panel uses — and it is NOT e-mailed or pushed, which is a scope statement and
     not an oversight. Saying "you will be alerted" while only writing a row would be the dishonest
     version of this card. --}}
<div class="row mb-4">
    <div class="col-12">
        <div class="ss-card">
            <div class="ss-card__body">
                <h2 class="h5 mb-1">{{ __('Alert me when a figure falls below') }}</h2>

                <p class="ss-muted">
                    {{ __('Set your own floor for a figure. If the last few days add up to less than the number you type, a notice is written to this store\'s notifications. Nothing is set until you set it, and a figure you leave blank is not watched at all.') }}
                </p>

                <form method="POST" action="{{ route('analytics.thresholds.store') }}" class="row g-2 align-items-end mt-2">
                    @csrf

                    @foreach ($thresholdMetrics as $metricKey => $metricSpec)
                        <div class="col-sm-4">
                            <label class="ss-field__label" for="threshold_{{ $metricKey }}">
                                {{ __($metricSpec['label']) }}
                            </label>
                            {{-- `step="any"` because money is not an integer, and `min="0"` because a
                                 negative floor is not a configuration. `MetricThreshold` refuses both on
                                 read as well; the browser's refusal is a courtesy, never the control. --}}
                            <input class="form-control ss-num" type="number" step="any" min="0"
                                   id="threshold_{{ $metricKey }}" name="{{ $metricKey }}"
                                   value="{{ $thresholds[$metricKey] ?? '' }}"
                                   placeholder="{{ __('Not watched') }}">
                        </div>
                    @endforeach

                    <div class="col-sm-2">
                        <label class="ss-field__label" for="threshold_window_days">{{ __('Over how many days') }}</label>
                        <input class="form-control ss-num" type="number" step="1" min="1" max="365"
                               id="threshold_window_days" name="window_days"
                               value="{{ $thresholds['window_days'] ?? '' }}"
                               placeholder="7">
                    </div>

                    <div class="col-sm-2">
                        <button type="submit" class="ss-btn ss-btn--secondary w-100">{{ __('Save') }}</button>
                    </div>
                </form>

                <p class="ss-stat__hint mt-2">
                    {{ __('The figures are the same ones on this screen, in your store\'s currency. A period that mixes currencies is not compared, because there is no exchange rate here to compare it with.') }}
                </p>

                <p class="ss-stat__hint">
                    {{ __('Typing 0 asks to be told when the store takes nothing at all. Clearing the field switches that alert off. One notice is written per figure per day, however often the check runs.') }}
                </p>

                <p class="ss-stat__hint">
                    {{ __('This is a floor, not a trend: it compares the period against the number you typed, and nothing else. The check runs on the server, so if no notice ever arrives, the server\'s scheduler may not be running — ask whoever administers it.') }}
                </p>
            </div>
        </div>
    </div>
</div>


{{--
    D2 / GAP-225 -- TRENDS, UNUSUAL FIGURES AND FORECASTS: WHAT IS KNOWN, AND WHAT IS NOT.

    The owner's D2 asked for configurable infrastructure and TRUTHFUL INDICATORS, and forbade
    inventing unsupported forecasts or business thresholds. So every line in this card is one of
    three things: a figure that was really measured, or a statement that a definition has not been
    approved, or a statement that nothing in this product can produce the answer at all.

    IT PRINTS NO FIGURE FOR A READING THAT DOES NOT HAVE ONE, and it cannot: the reading object
    refuses a value on any state but computed, in its constructor. That is the point of the
    invariant -- the way a figure like this misleads is not a wrong number, it is a PLAUSIBLE number
    standing in for an absent one, which reads on a screen exactly like a real measurement.

    THE UNUSUAL-FIGURE SENTENCE SAYS WHAT IT IS NOT SAYING, in so many words. "Nothing is unusual"
    and "nobody has said what unusual means" would otherwise render identically as a blank and mean
    opposite things.

    THERE IS NO FORECAST FIELD and the absence is the decision: this product implements no model, so
    a field would offer a choice between nothing and nothing.
--}}
<div class="row mb-4">
    <div class="col-12">
        <div class="ss-card">
            <div class="ss-card__body">
                <h2 class="h5 mb-1">{{ __('Trends, unusual figures and forecasts') }}</h2>

                <p class="ss-muted">
                    {{ __('A change between one period and the period before it is arithmetic and is always shown. Whether a change is big enough to call a drop, and what counts as an unusual figure, are judgements about your business — so you set them, and until you do nothing is judged.') }}
                </p>

                <form method="POST" action="{{ route('analytics.movement.store') }}" class="row g-2 align-items-end mt-2">
                    @csrf

                    <div class="col-sm-4">
                        <label class="ss-field__label" for="movement_significance">
                            {{ __('A change this big is a drop (%)') }}
                        </label>
                        <input class="form-control ss-num" type="number" step="any" min="1" max="1000"
                               id="movement_significance"
                               name="{{ \App\Support\Analytics\MetricMovement::SIGNIFICANCE_PERCENT_SETTING }}"
                               value="{{ $movementSettings[\App\Support\Analytics\MetricMovement::SIGNIFICANCE_PERCENT_SETTING] ?? '' }}"
                               placeholder="{{ __('Not judged') }}">
                    </div>

                    <div class="col-sm-3">
                        <label class="ss-field__label" for="movement_baseline">
                            {{ __('Earlier periods that count as normal') }}
                        </label>
                        <input class="form-control ss-num" type="number" step="1" min="1" max="52"
                               id="movement_baseline"
                               name="{{ \App\Support\Analytics\MetricMovement::BASELINE_WINDOWS_SETTING }}"
                               value="{{ $movementSettings[\App\Support\Analytics\MetricMovement::BASELINE_WINDOWS_SETTING] ?? '' }}"
                               placeholder="{{ __('Not set') }}">
                    </div>

                    <div class="col-sm-3">
                        <label class="ss-field__label" for="movement_deviation">
                            {{ __('This far from normal is unusual (%)') }}
                        </label>
                        <input class="form-control ss-num" type="number" step="any" min="1" max="1000"
                               id="movement_deviation"
                               name="{{ \App\Support\Analytics\MetricMovement::DEVIATION_PERCENT_SETTING }}"
                               value="{{ $movementSettings[\App\Support\Analytics\MetricMovement::DEVIATION_PERCENT_SETTING] ?? '' }}"
                               placeholder="{{ __('Not set') }}">
                    </div>

                    <div class="col-sm-2">
                        <button type="submit" class="ss-btn ss-btn--secondary w-100">{{ __('Save') }}</button>
                    </div>
                </form>

                <p class="ss-stat__hint mt-2">
                    {{ __('Both unusual-figure fields are needed together: a number of periods with no distance from normal cannot say what is far from it, and the other way round.') }}
                </p>

                <dl class="mt-3 mb-0">
                    @foreach ($movementReadings as $readingKey => $reading)
                        <dt class="ss-field__label">
                            @if ($readingKey === 'significance')
                                {{ __('What counts as a drop') }}
                            @elseif ($readingKey === 'anomaly')
                                {{ __('What counts as unusual') }}
                            @else
                                {{ __('Forecast') }}
                            @endif
                        </dt>
                        <dd class="ss-stat__hint">
                            @if ($reading->isKnown())
                                <span class="ss-num">{{ $reading->value }}</span>
                            @endif
                            {{ $reading->explanation }}
                        </dd>
                    @endforeach
                </dl>
            </div>
        </div>
    </div>
</div>


@if (! empty($figures['period']['clamped']))
    <div class="row mb-4">
        <div class="col-12">
            <p class="ss-stat__hint" role="status">{{ $figures['period']['clamped'] }}</p>
        </div>
    </div>
@endif

{{-- ACTIVITY. Orders and page views are counts of rows, so they are always available; conversion is
     a ratio and is "Not available" whenever there is nothing to divide by. --}}
<div class="row mb-4">
    <div class="col-12">
        <x-ss.stats :label="__('Store activity')">
            {{-- GAP-152: the carrier, not three strings -- see components/ss/figure.blade.php.
                 The trend is a SEPARATE prop because a carrier's wire form is value/period/hint/
                 caveats/authoritative and nothing else; the figures class returns it under
                 `comparisons`, keyed by the figure it qualifies, and a null entry is the
                 deliberate suppression the figure's own hint explains. --}}
            <x-ss.figure :label="__('Orders')"
                         :figure="$figures['orders']"
                         :comparison="$figures['comparisons']['orders']" />

            <x-ss.figure :label="__('Page views')"
                         :figure="$figures['visits']"
                         :comparison="$figures['comparisons']['visits']" />

            {{-- `:comparison` was MISSING here while the two tiles above it carried one, so the
                 rate baseline GAP-227(a) added was computed and shown to nobody. Found by an
                 independent review after that slice's CI was green; every test asserted the
                 array rather than the page, so none of them could see it. --}}
            <x-ss.figure :label="__('Conversion')"
                         :figure="$figures['conversion']"
                         :comparison="$figures['comparisons']['conversion'] ?? null" />

            <x-ss.figure :label="__('Buyers')" :figure="$figures['customers']" />

            {{-- P5-6. Its PERIOD differs from its neighbours' thirty days on purpose: a repeat
                 purchase needs two orders, so a thirty-day window would report every store as less
                 loyal than it is. The tile states the period it really covers, which is the span the
                 financial record can vouch for (owner decision D1). --}}
            <x-ss.figure :label="__('Repeat purchase')" :figure="$figures['retention']" />
        </x-ss.stats>

        {{-- ANA-004(f) / GAP-227(a)(3) — FROM WHEN THE PAGE-VIEW RECORD RUNS.

             The money tiles below state the period their records can vouch for, because
             `LedgerCoverage` hands them one. The visit-derived tiles above had the same knowledge
             as a sentence inside a hint, reachable by nothing but this file — so a merchant
             reading a page-view count could not tell what period it really covers unless the
             chosen window happened to reach back past it. `VisitCoverage` is that knowledge as an
             object, and this is the object being read.

             A FACT, SAID ONCE, AND NOT A WARNING ON EVERY TILE. `VisitCoverage::
             partialPeriodNote()`'s own argument against a permanent "data may be incomplete"
             note — "not a disclosure, it is wallpaper" — is about a caution repeated beside every
             figure. This is the start date itself, stated once, exactly as the money tiles state
             theirs. A store with no page views has no date and prints nothing. --}}
        @if ($figures['visitCoverage']->recordedFromStatement() !== '')
            <p class="ss-stat__hint mt-2">{{ $figures['visitCoverage']->recordedFromStatement() }}</p>
        @endif

        {{-- ANA-008(d) — WHERE THESE FIGURES COME FROM, ON A MERCHANT'S OWN SCREEN.

             The requirement asks for metric definitions AND THEIR SOURCES. Until now the only
             rendered source statement in this product was the operator's platform-revenue screen,
             behind `PlatformOperatorOnly`, so a merchant could read one nowhere — which is what
             `ANA-008`(d) records as the requirement's unmet half.

             NOT ONE SENTENCE WRITTEN IN THIS FILE. Every string comes from
             `MerchantAnalyticsFigures::forStore()`'s `sources` map, authored beside the queries it
             describes, for the reason the operator screen states about its own: a source statement
             written in a view is a second claim about a query and is free to drift from it.

             A DEFINITION LIST, because that is what this is: each figure, then where it came from.
             The `<dt>` strings are the SAME `__()` keys as the tile labels above, so the two read as
             one statement rather than as two labels for one thing — and `__()` is called once per
             string here and once there, which is how `ArabicUiCoverageTest` sees both.

             COLLAPSED BY DEFAULT, PER `MKT-002`. This is eight sentences of provenance under five
             figures a merchant reads at a glance; `x-ss.advanced-fields`'s own line is that a field
             is advanced when the object is complete and correct without the merchant touching it,
             and a figure is correct whether or not its source is on screen. `<details>` carries no
             `required` control here, so the Chrome submit hazard that rule exists for cannot arise,
             and the summary states what is inside rather than inviting a click. --}}
        <details class="mt-3">
            <summary class="ss-stat__hint">{{ __('Where these figures come from') }}</summary>

            <dl class="ss-stat__hint mt-2 mb-0">
                <dt>{{ __('Orders') }}</dt>
                <dd class="mb-2">{{ $figures['figureSources']['orders'] }}</dd>

                <dt>{{ __('Page views') }}</dt>
                <dd class="mb-2">{{ $figures['figureSources']['visits'] }}</dd>

                <dt>{{ __('Conversion') }}</dt>
                <dd class="mb-2">{{ $figures['figureSources']['conversion'] }}</dd>

                <dt>{{ __('Buyers') }}</dt>
                <dd class="mb-2">{{ $figures['figureSources']['customers'] }}</dd>

                <dt>{{ __('Repeat purchase') }}</dt>
                <dd class="mb-2">{{ $figures['figureSources']['retention'] }}</dd>

                <dt>{{ __('Devices') }}</dt>
                <dd class="mb-2">{{ $figures['figureSources']['devices'] }}</dd>

                <dt>{{ __('Referring pages') }}</dt>
                <dd class="mb-2">{{ $figures['figureSources']['channels'] }}</dd>

                <dt>{{ __('Orders by channel') }}</dt>
                <dd class="mb-0">{{ $figures['figureSources']['sources'] }}</dd>
            </dl>
        </details>
    </div>
</div>

{{-- ANA-004. WHERE THE VISITS CAME FROM — two breakdowns, and neither invents a category.

     These are TABLES rather than tiles because a breakdown is a set of rows and a tile is one
     number; the platform screen made the same choice for its per-currency amounts. Nothing here
     computes, folds, orders or totals: MerchantAnalyticsFigures did all of it, including the
     decision to order by count rather than by label and to name an absence an absence.

     FIVE BREAKDOWNS, AND THEY ARE NOT MADE OF THE SAME STUFF — this comment said "THREE" while the
     loop held four. Devices and referring pages count PAGE VIEWS; orders by channel counts ORDERS;
     campaign traffic counts LANDINGS; loyalty points counts point quantities and movements. Nothing
     in this product links a visit to an order, so none of them can be divided by another. Each one's
     own hint says what it counts, which is why the count column header is per-breakdown.

     THE TWO VISIT DISCLOSURES ARE THE POINT OF THE SECTION. The device list says a visit is a REQUEST
     and not a person, and that an undetermined device is shown as not recorded rather than
     guessed. The referrer list says that no host is filed under a marketing channel — that would
     need a maintained list of search and social domains — and that a visit with no referring page
     is NOT a direct visit, which is the reading a merchant will otherwise make. --}}
<div class="row">
    @foreach ([
        'devices' => ['heading' => __('Devices'), 'column' => __('Device'), 'count' => __('Visits')],
        'channels' => ['heading' => __('Referring pages'), 'column' => __('Referring page'), 'count' => __('Visits')],
        {{-- ANA-004 / GAP-227(a). ORDERS, NOT VISITS, and the count column has to say so: this
             loop used to hardcode `Visits` as the second header, which over a breakdown of ORDERS
             would be a false label on a true number -- the defect class this screen keeps fixing.
             The header is per-breakdown now. --}}
        'sources' => ['heading' => __('Orders by channel'), 'column' => __('Sales channel'), 'count' => __('Orders')],
        {{-- ANA-004. Landings, not visits and not people: the column header says so, because the
             row beside it is headed `Visits` and a reader compares the two columns. --}}
        'campaigns' => ['heading' => __('Campaign traffic'), 'column' => __('Campaign'), 'count' => __('Landings')],
        {{-- P05-11 / section 17. LOYALTY POINTS, and the only panel here whose rows are not one
             measure bucketed: each row IS its own quantity, so the first column is headed `Measure`
             and the second `Value` rather than a unit that would be wrong for half of them (two
             rows are point quantities and four are counts of movements or people).

             IT HAS NO MONEY COLUMN BY DESIGN. What a point is worth as a discount is set per store
             at the moment of an order and is recorded against no movement, so the figures class
             states that rather than multiplying by today's rate. Points spent is reported as not
             derivable for the reason section 17 gives: the vendored module REPLACES a balance on
             redemption instead of debiting it, so one observed movement is the net of a spend and
             an award and names neither. --}}
        'loyalty' => ['heading' => __('Loyalty points'), 'column' => __('Measure'), 'count' => __('Value')],
    ] as $key => $meta)
        <div class="col-xl-6">
            {{-- `D-N35`: THE MARKUP IS NOW `<x-ss.breakdown>`, not written out here.

                 This card's table was the only copy of the breakdown shape until two money panels
                 needed the same one. Rather than write a second copy, the markup moved into the
                 component and this loop calls it -- so the hidden caption, the `<th scope="row">`
                 pairing, the stacking table and the honest empty state are the audited ones on
                 every panel, and a fix to any of them is a fix to all of them. Nothing about this
                 card's output changes: the component renders the same elements in the same order,
                 and `VisitBreakdownTest` and `DashboardTablesCannotOverflowThePageTest` read the
                 real page. --}}
            <x-ss.breakdown :heading="$meta['heading']"
                            :column="$meta['column']"
                            :measure="$meta['count']"
                            :block="$figures[$key]" />
        </div>
    @endforeach
</div>

{{-- ANA-004(f) — THE CROSS-TAB, AND WHY IT IS NOT IN THE LOOP ABOVE.

     ANA-004 is "conversion, device and channel analysis" and its traceability row's (f) says what
     keeps it partial: the three named analyses each exist as a store-wide figure and NONE as a
     cross-tab. The loop above renders a breakdown as one dimension and a count, which is the
     shape of every panel in it; a cross-tab has two dimensions, and folding them into one column
     ("iPhone — google.com") would defeat the point of it, which is reading one against the other.
     So it is its own card with three columns rather than a sixth entry in that list.

     WHAT IT IS NOT. It is not conversion by device and not conversion by channel. Nothing in this
     product links a page view to an order — measured, and asserted as a schema premise in
     `DeviceByChannelCrossTabTest` — so no row here can be divided into a rate. The hint says so,
     because three tables of counts on one screen invite exactly that division, and the "Orders by
     channel" panel above already makes the same statement about itself.

     THE FIGURES CLASS DID ALL OF IT, including the folding of an absent device and an unreadable
     referer, the ordering and the cap's disclosure. Nothing here computes. --}}
<div class="row">
    <div class="col-12">
        <div class="ss-card mt-3">
            <div class="ss-card__body">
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
                                {{ __('Devices by referring page') }} — {{ $figures['deviceChannels']['period'] }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Device') }}</th>
                                    <th scope="col">{{ __('Referring page') }}</th>
                                    <th scope="col">{{ __('Visits') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($figures['deviceChannels']['rows'] as $row)
                                    <tr>
                                        {{-- The DEVICE is the row's header, as it is in every other
                                             breakdown here: with three plain cells a screen reader
                                             announces the count with no indication of which pair it
                                             belongs to. The referring page is an ordinary cell, so the
                                             pairing announced is device → count and the second column
                                             is read as data about it. --}}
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
    </div>
</div>

{{-- MONEY. The same two tiles as `/finance`, from the same FinanceLedgerFigures, so the two screens
     cannot disagree about one number — which is the defect this reuse exists to prevent. Their
     period is the ledger's own coverage (store_order_financials has no backfill), not the 30-day
     window above, and each tile says so itself. --}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-3">{{ __('Money') }}</h2>

        <x-ss.stats :label="__('Financial ledger')">
            {{-- GAP-152: the carrier, not three strings -- see components/ss/figure.blade.php. --}}
            <x-ss.figure :label="__('Payments received')" :figure="$figures['payments']" />

            <x-ss.figure :label="__('Estimated gross profit')" :figure="$figures['profit']" />

            {{-- P5-5 / section 9. Shown only for a period whose redemption records are complete; for
                 any earlier period the figures class returns a null value and says why, because a
                 number with "this cannot be trusted" under it gets read as a number. --}}
            <x-ss.figure :label="__('Coupon discounts given')" :figure="$figures['redemptions']" />

            {{-- `D-N35`, 2026-12-13 — THREE OF THE FIVE §1–§10 FIGURES THAT REACHED NO SURFACE.

                 `P05-02`(2), `P05-03`(d) and `P05-04` all carried the same residual: five metrics
                 with passing verification tests and no screen, export or alert reading them. The
                 owner's `D-N35` asked whether and under which labels they should be shown; option
                 (a) was taken under the standing delegation of routine product decisions, and
                 `App\Support\Metrics\OrderSettlementFigures` argues every label it chose.

                 WHY THESE THREE ARE TILES AND THE OTHER TWO ARE PANELS: §4, §5 and §6 are one
                 amount each. §3 is three amounts split by WHY money is outstanding and §10 is two
                 charges that are not interchangeable, and both definitions forbid collapsing them —
                 so those two are tables below, with no total.

                 EACH READS THE SAME WINDOW AS THE TILES BESIDE IT (`P5-R15`): the chosen period when
                 one was asked for, and otherwise the whole record. Each states its own period and
                 its own limits, which is what `<x-ss.figure>` refuses to render without. --}}
            <x-ss.figure :label="__('Value of cancelled orders')" :figure="$figures['cancellations']" />

            <x-ss.figure :label="__('Refunds paid to customers')" :figure="$figures['refundsPaid']" />

            <x-ss.figure :label="__('Net money received')" :figure="$figures['netReceipts']" />
        </x-ss.stats>

        {{-- `D-N35` — THE OTHER TWO, AS PANELS, FOR THE REASON THEIR OWN DEFINITIONS GIVE.

             §3: "Three sub-metrics, never one. Collapsing them is how a COD book looks like bad
             debt." Cash a courier is carrying, a bank transfer waiting on a person, and an order
             nobody has paid for are three different facts with three different responses, so they
             are three rows and the panel prints no total.

             §10: tax is remitted and delivery is paid to a carrier, so the two are kept apart for
             the same reason.

             Both panels carry the counts their metrics expose for the money their predicates do NOT
             reach — a partly-paid order and an order awaiting payment by some other method are in
             none of §3's three rows, and the panel says how many there are rather than letting the
             three rows read as the whole of what is owed. --}}
        <div class="row">
            <div class="col-xl-6">
                <x-ss.breakdown :heading="__('Orders still awaiting payment')"
                                :column="__('Why it is outstanding')"
                                :measure="__('Amount')"
                                :block="$figures['unpaidOrders']" />
            </div>

            <div class="col-xl-6">
                <x-ss.breakdown :heading="__('Shipping and tax collected')"
                                :column="__('Charge')"
                                :measure="__('Collected')"
                                :block="$figures['shippingAndTax']" />
            </div>
        </div>

        {{-- `P05-10` / `P5-5` — COUPON AND PROMOTION ANALYTICS, UNDER THE TOTAL IT BREAKS DOWN.

             THE ROW WAS HELD ON AN OWNER REVIEW and is released by the owner's own 2026-12-13
             pricing ruling: its gap read "no coupon figure can be made authoritative", and the
             ruling names `applied_discount_amount` — the money actually deducted — as the
             authoritative monetary value. `CouponRedemption::byCoupon()` is the `Coupon discounts
             given` tile's own query with a second grouping, so these rows ADD UP to that tile.
             That identity is the reason the panel sits directly beneath it: a merchant checks it.

             IT IS A PANEL AND NOT A TILE because a coupon report is a ranking, and it carries no
             total of its own — the total is the tile above, and printing it twice invites a reader
             to add the two.

             UNDER THE BLOCKING COVERAGE CAVEAT THE PANEL HAS NO ROWS and `<x-ss.breakdown>` prints
             `Not available` with the reason beneath. Never a zero: a 0 beside a coupon code is the
             claim "this coupon discounted nothing", and in that state there is no period in which
             that could be checked. --}}
        <x-ss.breakdown :heading="__('Coupon performance')"
                        :column="__('Coupon')"
                        :detail="__('Orders')"
                        :measure="__('Discounted')"
                        :block="$figures['couponPerformance']" />

        {{-- ANA-001 — THE WAY TO THE SCREEN THESE TILES COME FROM.

             `ANA-001` asks for a centre covering sales, FINANCE, products, customers and
             marketing. The finance FIGURES have been in the centre since P5-4 (the three tiles
             above are `FinanceLedgerFigures`, the same class `/finance` reads, so the two screens
             cannot disagree about a number) and there was no way to GET there: this file rendered
             anchors to `analytics.index` and `analytics.export` and to nothing else.

             THE GATE IS `/finance`'s OWN PREDICATE, AND THE THREE ALTERNATIVES ARE EACH WRONG.
             The route carries `finance.permission:View Finance Dashboard`, which is the `finance`
             gate in `AuthServiceProvider`: the platform OPERATOR first (Laratrust has no
             super-admin bypass, so `isAbleTo()` alone refuses the one principal who reads every
             store), then the named permission. `@permission(...)` is `isAbleTo()` alone and would
             hide this from the operator. `ReportAccess::permits()` — which
             `marketing/_analytics_link.blade.php` uses for the opposite direction — admits the
             TENANT OWNER before consulting Laratrust, and `/finance` does not, so it would offer a
             merchant owner a link to a 403. No gate at all would do that for every staff member.
             So the question asked here is the question the DOOR will answer.

             NO NEW PERMISSION NAME. `View Finance Dashboard` is seeded by `Utility::addNewData()`;
             a name absent from there cannot exist as a row and evaluates false for everybody.

             `auth('web')` EXPLICITLY rather than the default guard, for the reason CLAUDE.md gives:
             `auth()->user()` reads whichever guard is default, and a storefront session can make
             that somebody else.

             IT IS `--secondary`, NEVER `--primary`: the design system allows one primary action per
             screen and two brand-filled buttons side by side mean no primary action at all. No
             directional margin, so the row mirrors with the page in Arabic. --}}
        @if (\Illuminate\Support\Facades\Gate::forUser(auth('web')->user())->allows('finance', 'View Finance Dashboard'))
            <a href="{{ route('finance.index') }}"
               class="ss-btn ss-btn--secondary ss-btn--sm ss-analytics-finance-link mt-3">
                <i class="ti ti-wallet" aria-hidden="true"></i>
                <span>{{ __('Open the finance screen') }}</span>
            </a>

            <p class="ss-stat__hint mt-2">
                {{ __('The money tiles above are the same figures as the finance screen. Open it for wallet movements, withdrawals and the full ledger.') }}
            </p>
        @endif
    </div>
</div>

<div class="row">
    <div class="col-12">
        <p class="ss-muted">
            {{ __('These figures are read from this store\'s own records and are never shared between stores.') }}
        </p>
    </div>
</div>
{{-- P5-8. The export is reachable from the screen it exports, and carries the same gate. The
     description below is not decoration: it is the one place a merchant learns that the file keeps
     the disclosures, which is why the file is worth downloading instead of copying the tiles.

     THE LINK CARRIES THE PERIOD THIS SCREEN WAS ASKED FOR. It used to be the bare address, so a
     week on screen downloaded as thirty days. `$exportQuery` is built in the controller from named
     keys only; see `MerchantAnalyticsController::periodAsAsked()` for why it is the period as
     asked rather than as resolved. --}}
<div class="row mb-4">
    <div class="col-12">
        <a class="btn btn-sm btn-outline-primary" href="{{ route('analytics.export', $exportQuery) }}">
            {{ __('Download as CSV') }}
        </a>
        <p class="ss-stat__hint mt-2">
            {{ __('Download these figures as a spreadsheet. Every row carries its own period and what it leaves out, so a number cannot be read apart from its limits.') }}
        </p>
    </div>
</div>
@endsection
