{{--
    OPS-003 — THE PLATFORM'S OWN INCIDENT LOG.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references, so a view written in the component
    shape renders perfect chrome, HTTP 200 and an EMPTY content area — measured, in all four
    language/theme combinations. tests/Unit/Ui/SlotLayoutViewsRenderTest fails on that shape
    because the failure is otherwise invisible.

    A SEVERITY BADGE HERE IS NOT THE FORBIDDEN KIND OF VERDICT, and the distinction is worth
    stating because the two measurement screens beside this one are pinned against carrying any
    colour at all. There, a coloured figure would be the PRODUCT judging a measurement against a
    threshold nobody set. Here, the severity is what an OPERATOR said about an incident when they
    recorded it, and showing their own statement in their own words is not a judgement the product
    invented. `ss-badge` also carries a dot as well as the colour, because colour alone must not
    carry meaning (WCAG 1.4.1).

    NOT TAILWIND. The merchant admin is Blade plus the vendored Bootstrap 5 WorkDo theme plus
    `public/css/store-syria-ds.css`; `@vite` appears in zero views and there is no build, so a
    utility class written here would simply not paint.

    BILINGUAL BY CONSTRUCTION: every string is `__()` and direction comes from the layout's own
    `dir`. Every state and severity word comes from `IncidentState::label()` and
    `IncidentSeverity::label()`, which resolve in the reader's own language — the stored value is
    always the machine key, so an incident recorded in Arabic reads correctly in English.

    =============================================================================================
     P06-06 — RECOMPOSED AS A REGISTER (2026-12-16). Phase 06's premium Super Admin UX clause.
    =============================================================================================

    WHAT WAS MEASURED, AND WHY THIS SCREEN WAS ONE OF THE THREE. Across the 46 declared operator
    surfaces that map to a view, 42 declare a page title, ONE declared a subtitle, FOUR carried a
    summary band, and NONE scored 4/4 on composition (band + header action + composed empty state +
    more than one column width). This screen scored 1/4. Separately, `<div class="ss-card">`
    written by hand — with no `.ss-card__body`, which is where the design system puts the padding —
    occurs 88 times across 34 first-party views, and FOUR of them were here. Probed in Chromium on
    the running admin, each computed `padding: 0px 0px 0px 0px` with its first child inset 1px: the
    border. Every section heading on this page was printed across the rule above it.

    WHAT CHANGED. The order, the weight and the frames; not a single sentence. This is a REGISTER —
    a thing an operator reads down, not a dashboard they glance at — so it is composed as a ruled
    document: a summary band of four measures across the top, then the one thing a person opens
    this screen to DO (record an incident) beside a margin rail holding the copy that explains the
    log, then the two tables at full width with their captions ruled OUTSIDE the surfaces they
    introduce. The teaching copy is DEMOTED to the rail rather than deleted: it was the first and
    widest block on the page, so the first thing an operator saw during an incident was three
    paragraphs about what an incident log is.

    THE TABLES ARE OUTSIDE THE SPLIT, AND THAT IS A MEASUREMENT RATHER THAN A PREFERENCE. Six
    columns (reference, what happened, severity, state, began, recorded by) clip at the main
    column's edge at 1440px with the rail beside them, exactly as the host-claims trail did.

    THE NEW CLASSES COME FROM `public/css/store-syria-premium-operator.css`, a layer of its own
    loaded AFTER the design system. It holds no colour of its own — every value is an `--ss-*`
    token — and uses logical properties only, so the Arabic page mirrors by construction.
    `tests/Unit/Ui/OperatorRegisterCompositionTest` and
    `tests/Feature/Ui/OperatorRegisterCompositionRendersTest` fail if any of this is reverted.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Platform incidents') }}
@endsection

@section('page-subtitle')
    {{ __('The operator\'s own record of what went wrong with the platform, what state each thing is in, and what was done about it.') }}
@endsection

{{-- The action in the header, which 10 of the 46 operator surfaces do and this one did not. It is
     an in-page anchor rather than a route: recording an incident happens on this screen, and
     sending somebody to another one to do it would be worse than the scroll. --}}
@section('action-button')
    <a href="#record-an-incident" class="ss-btn ss-btn--primary">
        {{ __('Record an incident') }}
    </a>
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Platform incidents') }}
    </li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')
    {{-- AFTER the design system, never before: at equal specificity source order decides. --}}
    @include('layouts.includes.store-syria-premium-operator')

@php
    /*
     * The badge tone per severity. A map and not a conditional chain, so adding a level to
     * `IncidentSeverity` fails loudly here (no tone) rather than silently rendering every new
     * level as neutral.
     */
    $toneOf = [
        \App\Support\Operations\IncidentSeverity::CRITICAL => 'danger',
        \App\Support\Operations\IncidentSeverity::MAJOR => 'warning',
        \App\Support\Operations\IncidentSeverity::MINOR => 'info',
        \App\Support\Operations\IncidentSeverity::INFORMATIONAL => 'neutral',
    ];

    /*
     * THE BAND'S FOUR MEASURES, COUNTED OFF THE COLLECTIONS THE HANDLER ALREADY BUILT -- no second
     * query, and no threshold. "Critical open" is a count of what an OPERATOR called critical when
     * they recorded it, which is the same distinction the severity badge rests on: the product is
     * repeating a person's own statement, not judging a figure against a line nobody drew.
     */
    $liveCount = $live->count();
    $closedCount = $closed->count();
    $criticalOpen = $live->filter(
        static fn ($incident): bool => (string) $incident->severity === \App\Support\Operations\IncidentSeverity::CRITICAL
    )->count();
@endphp

    @if (session('error'))
        {{-- `.ss-alert` and not `.ss-card`: an alert is padded and tinted in its own right, and a
             hand-written card is not padded at all. The role is preserved either way. --}}
        <div class="ss-alert ss-alert--danger" role="alert">
            {{ session('error') }}
        </div>
    @endif

    @if (session('success'))
        <div class="ss-alert ss-alert--success" role="status">
            {{ session('success') }}
        </div>
    @endif

    <div class="ss-op">

        <x-ss.stats class="ss-op-band" :label="__('What this log holds')">
            <x-ss.stat :label="__('Open now')" :value="$liveCount" :period="__('right now')"
                       :hint="__('Incidents somebody has recorded and nobody has closed.')" />
            <x-ss.stat :label="__('Critical open')" :value="$criticalOpen" :period="__('right now')"
                       :hint="__('Open incidents an operator called critical when they recorded them. Severity describes impact and obliges nothing.')" />
            <x-ss.stat :label="__('Closed')" :value="$closedCount" :period="__('all time')"
                       :hint="__('Resolved and closed. Nothing removes one, so this only grows.')" />
            <x-ss.stat :label="__('Recorded in all')" :value="$liveCount + $closedCount" :period="__('all time')"
                       :hint="__('Every incident ever written down here. An incident exists only once a person records one.')" />
        </x-ss.stats>

        <div class="ss-op__split">
            <div class="ss-op__main">

                {{-- RECORD ONE. First in the main column because the commonest reason to open this
                     screen is to write something down while it is happening. --}}
                <section class="ss-op-section" id="record-an-incident" aria-labelledby="ss-op-record">
                    <div class="ss-op-section__head">
                        <h2 class="ss-op-section__title" id="ss-op-record">{{ __('Record an incident') }}</h2>
                    </div>

                    {{-- `<x-ss.card>` with NO title: the section caption above is the heading, and a
                         titled card would print a second `<h2>` saying the same words. --}}
                    <x-ss.card>
                        <p class="ss-muted">
                            {{ __('What was measured at the moment you record this is saved with it, so the incident keeps the figures as they were rather than as they are when somebody reads it later.') }}
                        </p>

                        <form method="POST" action="{{ route('platform.incidents.store') }}" class="row g-3 mt-2">
                            @csrf

                            <div class="col-md-6">
                                {{-- The required marker; see the note beside the note field on the
                                     detail page for why it is written out rather than left to the
                                     browser. --}}
                                <label class="ss-field__label" for="incident_title">{{ __('What happened') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                <input class="form-control" type="text" id="incident_title" name="title"
                                       maxlength="160" required value="{{ old('title') }}"
                                       placeholder="{{ __('e.g. Card payments failing at the gateway') }}">
                            </div>

                            <div class="col-md-3">
                                <label class="ss-field__label" for="incident_severity">{{ __('Severity') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                <select class="form-control" id="incident_severity" name="severity" required>
                                    @foreach ($severities as $severity)
                                        <option value="{{ $severity }}" @selected(old('severity') === $severity)>
                                            {{ \App\Support\Operations\IncidentSeverity::label($severity) }}
                                        </option>
                                    @endforeach
                                </select>
                                <span class="ss-field__hint d-block">
                                    {{ __('Severity describes impact. It carries no response time and notifies nobody: what each level obliges has not been decided.') }}
                                </span>
                            </div>

                            <div class="col-md-3">
                                <label class="ss-field__label" for="incident_detected_at">{{ __('When it began') }}</label>
                                <input class="form-control" type="datetime-local" id="incident_detected_at"
                                       name="detected_at" value="{{ old('detected_at') }}">
                                <span class="ss-field__hint d-block">
                                    {{ __('Leave blank for now. This is when the problem started, not when you are writing it down — they are usually different and the difference is how long it was broken.') }}
                                </span>
                            </div>

                            <div class="col-12">
                                <label class="ss-field__label" for="incident_summary">{{ __('What is known so far') }}</label>
                                <textarea class="form-control" id="incident_summary" name="summary" rows="3"
                                          maxlength="5000">{{ old('summary') }}</textarea>
                            </div>

                            <div class="col-12">
                                <button type="submit" class="ss-btn ss-btn--primary">{{ __('Record it') }}</button>
                            </div>
                        </form>
                    </x-ss.card>
                </section>

            </div>

            {{-- THE MARGIN RAIL. Every sentence here was on the page before this slice; what
                 changed is that it no longer comes FIRST and no longer runs the full width. During
                 an incident the first thing on the screen should not be three paragraphs about
                 what an incident log is. --}}
            <aside class="ss-op__rail" aria-label="{{ __('About this log') }}">
                <h2 class="ss-op-note__title">{{ __('What this log is for') }}</h2>

                <p class="ss-op-note__body">
                    {{ __('One row per thing that went wrong with the platform itself — the shared database, the queues, an integration, a host. It is not a support ticket and it is not an error report: it is the human record of an operational event, with the states it passed through and who moved it.') }}
                </p>

                <p class="ss-op-note__body">
                    {{ \App\Support\Operations\PlatformIncidentPolicy::howIncidentsAreOpenedNotice() }}
                </p>

                <p class="ss-op-note__body">
                    {{ __('Nothing here is ever edited or deleted. A move is recorded as a move and a correction is recorded as a note, because a history that can be rewritten is not a history.') }}
                </p>

                <h2 class="ss-op-note__title">{{ __('What this log does not do') }}</h2>

                <p class="ss-op-note__body">
                    {{ \App\Support\Operations\PlatformIncidentPolicy::noAlertingNotice() }}
                </p>

                <p class="ss-op-note__body">
                    {{ __('This log is for the platform operator only. Whether a merchant ever sees a platform incident has not been decided, so nothing here is shown to anybody else.') }}
                </p>
            </aside>
        </div>

        <!-- ss-incident-log-start -->
        {{-- THE TWO REGISTERS, AT FULL WIDTH AND OUTSIDE THE SPLIT. Six columns clip at the main
             column's edge at 1440px with the rail beside them -- measured in Chromium, not
             assumed. Worst first: ordered by `IncidentSeverity::rank()` in the handler and not by
             the column, because a string sort puts `critical` after `major` alphabetically. --}}
        <section class="ss-op-section" aria-labelledby="ss-op-live">
            <div class="ss-op-section__head">
                <h2 class="ss-op-section__title" id="ss-op-live">{{ __('Open now') }}</h2>
                <span class="ss-op-section__count" dir="ltr">{{ $liveCount }}</span>
            </div>

            <div class="ss-op-entries">
                @if ($live->isEmpty())
                    <x-ss.empty :title="__('No incident is open.')"
                                :body="__('Nothing is being worked on. This is not a statement that the platform is healthy: nothing watches the figures, so an incident exists only once a person records one.')"
                                icon="check" />
                @else
                    @include('superadmin.platform_incidents._table', ['incidents' => $live, 'toneOf' => $toneOf])
                @endif
            </div>
        </section>

        {{-- THE HISTORY. "Has this happened before" is the question an operations log exists to
             answer, and it cannot be answered by a list of only what is currently broken. --}}
        <section class="ss-op-section" aria-labelledby="ss-op-closed">
            <div class="ss-op-section__head">
                <h2 class="ss-op-section__title" id="ss-op-closed">{{ __('Closed') }}</h2>
                <span class="ss-op-section__count" dir="ltr">{{ $closedCount }}</span>
            </div>

            <p class="ss-muted">
                {{ __('Kept for as long as the platform runs. How long an incident is kept has not been decided, so nothing removes one.') }}
            </p>

            <div class="ss-op-entries">
                @if ($closed->isEmpty())
                    <x-ss.empty :title="__('No incident has been closed yet.')"
                                :body="__('Resolved incidents stay here, so the next time something like this happens you can see what was done about it last time.')"
                                icon="history" />
                @else
                    @include('superadmin.platform_incidents._table', ['incidents' => $closed, 'toneOf' => $toneOf])
                @endif
            </div>
        </section>
        <!-- ss-incident-log-end -->

    </div>
@endsection
