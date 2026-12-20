{{--
    `P01-F7` — THE OPERATOR'S SECURITY LOG. The reader half.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape: `layouts/app.blade.php` is the
    vendored WorkDo layout and has zero `$slot` references, so the component shape renders perfect
    chrome, HTTP 200 and an EMPTY content area. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on
    it because the failure is otherwise invisible.

    NOT TAILWIND — Blade plus the vendored Bootstrap 5 theme plus `public/css/store-syria-ds.css`;
    `@vite` is in zero views and there is no `public/build`, so a utility class would not paint.

    THIS SCREEN IS A READER AND SAYS SO AT THE TOP. Nobody is notified by it. Who gets told, at what
    threshold, how fast and whether merchants see any of it is owner decision `J42`, which needs an
    address, a channel or a provider account that cannot be invented — so the screen states plainly
    that it is pull, not push, rather than letting an operator assume somebody was paged.

    COLOUR NEVER CARRIES MEANING ALONE (WCAG 1.4.1): every level badge spells its level out, and the
    tone only repeats the word. A row's severity is never only its colour.

    `dir="ltr"` ON THE MACHINE TEXT. Log messages, JSON context, timestamps, file names and stack
    frames are not prose in either language: in an Arabic page a bidirectional run would reorder a
    host name, an id or a bracket and change what the operator reads. The surrounding page stays
    `rtl` and only these runs are pinned.

    NO PATH IS EVER PRINTED FROM A REQUEST, and none is printed at all: the file SELECT lists the
    basenames the reader found, so the markup cannot disclose the storage layout even if a caller
    sends a path. See `SecurityLogReader` for why a basename is a selector rather than a path.

    -----------------------------------------------------------------------------------------------
     P06-06 — RECOMPOSED AS A REGISTER, 2026-12-16
    -----------------------------------------------------------------------------------------------

    THIS SCREEN WAS FOUR IDENTICAL FULL-WIDTH BOXES AND ITS SECTION HEADINGS WERE PRINTED ON THEIR
    OWN BORDERS, measured in Chromium as `operator@example.test` rather than judged: `.ss-card`
    carries no padding of its own -- the padding is on `.ss-card__body`, which `<x-ss.card>` supplies
    and a hand-written `<div class="ss-card">` does not -- so all four read `padding: 0px` with their
    first child inset 1px, the border. The events an operator opens this screen for were the FOURTH
    thing on it, under two explanatory boxes and a filter.

    THE FIGURES AND THE FACTS ARE NOW DIFFERENT KINDS OF THING AND ARE PUT IN DIFFERENT PLACES.
    What was one undifferentiated row of four `.ss-stat`s mixed a COUNT OF EVENTS with the
    CONFIGURATION OF THE READER. The band at the head now answers what the operator came to ask --
    how many events, how many of them critical, over how many days -- and the channel, the retention
    window and the files the reader found moved to the margin rail as the instrument's own facts,
    where they annotate the record instead of competing with it.

    EXCEPT WHEN THE INSTRUMENT IS BROKEN, which is why `admitsTheInventory` did NOT move with them.
    If the configured level is above warning the list below is incomplete, and a fact that changes
    what every other figure on the page MEANS is not margin material: it is now a page-level alert
    in the danger tone, rendered only in that state. The healthy state stays in the rail and says so
    in words, so nothing is lost -- the screen is quiet when there is nothing to say and loud when
    there is, rather than the same size either way.

    NOTHING IS DELETED. Every sentence that was on this screen is still on it.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Security log') }}
@endsection

@section('page-subtitle')
    {{ __('A reader of what the application recorded. Opening this page is the only way anybody learns what is on it.') }}
@endsection

{{-- A HEADER ACTION THAT ONLY EXISTS WHEN IT DOES SOMETHING. "Clear filters" was the second button
     on a form three blocks down the page; here it is beside the title, where an operator looking at
     a short list can see at once that the list is short because THEY narrowed it. With no filter
     applied this section renders nothing and the header region is unchanged. --}}
@section('action-button')
    @if ($selectedFile !== null || $selectedLevel !== null || ($search !== null && $search !== ''))
        <a class="ss-btn ss-btn--secondary" href="{{ route('platform.security-log.index') }}">
            {{ __('Clear filters') }}
        </a>
    @endif
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Security log') }}
    </li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')
    @include('layouts.includes.store-syria-premium-operator')

@php
    /* Counts of the rows the reader already handed this view. Nothing here reads a file, parses a
       line or applies a threshold: `level` is the word `SecurityLogReader` put on each record. */
    $criticalShown = count(array_filter($records, fn ($record) => $record['level'] === 'critical'));
    $warningShown = count($records) - $criticalShown;
    $isFiltered = $selectedFile !== null || $selectedLevel !== null || ($search !== null && $search !== '');
@endphp

<div class="ss-scope ss-op">

    {{-- THE ONE FACT THAT CHANGES WHAT EVERY FIGURE BELOW MEANS, and the only one promoted out of
         the margin. It renders in the broken state only. --}}
    @unless ($admitsTheInventory)
        <div class="ss-alert ss-alert--danger" role="alert">
            <div class="ss-alert__content">
                <p class="ss-alert__title">{{ __('Warnings are being discarded') }}</p>
                <p class="ss-alert__body">
                    {{ __('The configured level is held at or below warning, so the environment cannot silence these lines. If this ever says otherwise, the list below is incomplete and the deployment is misconfigured.') }}
                </p>
            </div>
        </div>
    @endunless

    <x-ss.stats class="ss-op-band" :label="__('What was read')">
        <x-ss.stat :label="__('Events')" :value="count($records)" :period="__('in what was read')"
                   :hint="__('Warnings and critical lines matching the current filter, newest first.')" />
        <x-ss.stat :label="__('Critical')" :value="$criticalShown" :period="__('in what was read')"
                   :hint="__('The subset recorded at critical rather than warning.')" />
        <x-ss.stat :label="__('Warnings')" :value="$warningShown" :period="__('in what was read')"
                   :hint="__('The rest. A warning is a refusal the application handled, not a crash.')" />
        <x-ss.stat :label="__('Days read')" :value="count($scanned)" :period="__('this view')"
                   :hint="__('One file per day the application logged anything. Filtering by day reads one.')" />
    </x-ss.stats>

    <div class="ss-op__split">
        <div class="ss-op__main">

            <section class="ss-op-section" aria-labelledby="ss-op-filter">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-filter">{{ __('Narrow the list') }}</h2>
                    @if ($isFiltered)
                        <span class="ss-op-section__count">{{ __('Filtered') }}</span>
                    @endif
                </div>

                {{-- `.ss-filterbar` IS THE BOUNDED SURFACE -- it carries its own border, radius,
                     background and padding -- so wrapping it in a card draws two frames around one
                     control group. The old markup had that shape and it was invisible only because
                     the hand-written `.ss-card` around it had no padding, which this file's header
                     records measuring. A form is the one thing on a register that earns a frame; it
                     earns ONE.

                     GET, so a narrowed view is a bookmarkable address an operator can paste into an
                     incident note. No `@csrf`: nothing here writes, and a token on a GET form would
                     put a session value in the URL of a page people copy. --}}
                    <form method="GET" action="{{ route('platform.security-log.index') }}"
                          class="ss-scope ss-filterbar row g-3"
                          role="search" aria-label="{{ __('Filter the security log') }}">

                        <div class="col-md-4">
                            <label class="ss-field__label" for="log_file">{{ __('Day') }}</label>
                            <select class="form-control" id="log_file" name="file">
                                <option value="">{{ __('Every day available') }}</option>
                                @foreach ($files as $logFile)
                                    <option value="{{ $logFile['name'] }}" @selected($selectedFile === $logFile['name'])>
                                        {{ $logFile['name'] }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label class="ss-field__label" for="log_level">{{ __('Severity') }}</label>
                            <select class="form-control" id="log_level" name="level">
                                <option value="">{{ __('Warnings and critical') }}</option>
                                <option value="critical" @selected($selectedLevel === 'critical')>{{ __('Critical only') }}</option>
                                <option value="warning" @selected($selectedLevel === 'warning')>{{ __('Warnings only') }}</option>
                            </select>
                        </div>

                        <div class="col-md-5">
                            <label class="ss-field__label" for="log_search">{{ __('Contains') }}</label>
                            <input class="form-control" type="search" id="log_search" name="q" dir="ltr"
                                   maxlength="120" value="{{ $search }}"
                                   placeholder="{{ __('an order id, a store id, a gateway name') }}">
                            <span class="ss-field__hint d-block">
                                {{ __('Matched against the message and its context, ignoring letter case.') }}
                            </span>
                        </div>

                        <div class="col-12">
                            <button type="submit" class="ss-btn ss-btn--primary">{{ __('Apply') }}</button>

                            @if ($isFiltered)
                                <a class="ss-btn ss-btn--ghost ms-2" href="{{ route('platform.security-log.index') }}">
                                    {{ __('Clear filters') }}
                                </a>
                            @endif
                        </div>
                    </form>

                {{-- WHAT WAS ACTUALLY READ, BESIDE THE CONTROLS THAT DECIDED IT rather than above the
                     results: it is a statement about what the filter reached, not about what came
                     back. An operator looking at an empty list must be
                     able to tell "nothing happened" from "nothing was read", and the two look identical
                     otherwise — which is exactly the failure this whole row is about. --}}
                <p class="ss-field__hint mb-0">
                    @if (count($scanned) === 0)
                        {{ __('No log file was read. Either nothing has been logged yet, or the chosen day is no longer inside the retention window.') }}
                    @else
                        {{ __('Read from:') }}
                        <span dir="ltr" class="ss-op-machine">{{ implode(', ', $scanned) }}</span>
                    @endif
                </p>

                @if ($truncated)
                    <div class="ss-alert ss-alert--warning" role="status">
                        <div class="ss-alert__content">
                            <p class="ss-alert__title">{{ __('This list is cut short') }}</p>
                            <p class="ss-alert__body mb-0">
                                {{ __('More matching events exist than are shown. Narrow by day or by severity, or search for something specific, before drawing a conclusion from what is here.') }}
                            </p>
                        </div>
                    </div>
                @endif

            </section>

        </div>

        {{-- THE MARGIN RAIL: what this screen is, and what the instrument behind it is set to. Every
             sentence here was on the screen before, in the two boxes that used to come first. --}}
        <aside class="ss-op__rail" aria-label="{{ __('About this screen') }}">
            <div>
                <h2 class="ss-op-note__title">{{ __('What this screen is for') }}</h2>

                <p class="ss-op-note__body">
                    {{ __('The application records every security-relevant event — a refused permission, a rejected gateway callback, a tenancy mismatch, a failed signature — as a warning or a critical line in its log. This screen reads those lines back so you do not need shell access to the server to see them.') }}
                </p>

                <p class="ss-op-note__body">
                    {{ __('This is a reader, not an alert: opening this page is the only way anybody learns what is on it. Who is notified, at what threshold and how quickly is still an open decision, so do not treat an empty list as confirmation that somebody would have been told.') }}
                </p>
            </div>

            <div>
                <h2 class="ss-op-note__title">{{ __('Where these lines come from') }}</h2>

                <dl class="ss-op-meta">
                    <div>
                        <dt class="ss-op-meta__term">{{ __('Channel') }}</dt>
                        {{-- `dir` ON THE RUN, NOT ON THE BLOCK. Measured on the rendered Arabic
                             page: `dir="ltr"` on the `<dd>` makes the whole block left-to-right,
                             so its text aligns to the LEFT edge of a right-aligned label — the
                             value ends up the width of the rail away from the term it belongs to.
                             An inline `<bdi dir="ltr">` orders the characters without touching the
                             block's alignment, which is the distinction the attribute hides. --}}
                        <dd class="ss-op-meta__value"><bdi dir="ltr">{{ $channel ?? __('None') }}</bdi></dd>
                        {{-- The DEFINITION, kept from the stat tile this row replaced. A term and a
                             value with no definition is the thing the `x-ss.stat` hint census
                             exists to stop, and moving a figure into a description list is not a
                             reason to drop its sentence. --}}
                        <dd class="ss-op-meta__note">{{ __('The log channel the application writes files through.') }}</dd>
                    </div>

                    <div>
                        <dt class="ss-op-meta__term">{{ __('Retention') }}</dt>
                        <dd class="ss-op-meta__value">
                            @if ($retentionDays === null)
                                {{ __('Does not rotate') }}
                            @else
                                {{ $retentionDays }} {{ __('days') }}
                            @endif
                        </dd>
                    </div>

                    <div>
                        <dt class="ss-op-meta__term">{{ __('Files available') }}</dt>
                        <dd class="ss-op-meta__value">{{ count($files) }}</dd>
                        <dd class="ss-op-meta__note">{{ __('One per day the application logged anything, inside the retention window.') }}</dd>
                    </div>

                    <div>
                        <dt class="ss-op-meta__term">{{ __('Level') }}</dt>
                        <dd class="ss-op-meta__value">
                            @if ($admitsTheInventory)
                                <span class="ss-badge ss-badge--success">
                                    <span class="ss-badge__dot" aria-hidden="true"></span>{{ __('Warnings are recorded') }}
                                </span>
                            @else
                                <span class="ss-badge ss-badge--danger">
                                    <span class="ss-badge__dot" aria-hidden="true"></span>{{ __('Warnings are being discarded') }}
                                </span>
                            @endif
                        </dd>
                    </div>
                </dl>

                <p class="ss-op-note__body">
                    {{ __('Older files are deleted automatically. Anything you need to keep beyond this window must be copied out.') }}
                </p>
            </div>
        </aside>
    </div>

    {{-- THE RECORD RUNS FULL WIDTH, OUTSIDE THE SPLIT, AND THAT IS A MEASUREMENT RATHER THAN A
         PREFERENCE. With it inside the entries column the Event message was clipped at the
         wrapper's edge at 1440px -- captured, then moved. The rail annotates the QUERY, which is
         what an operator reads before they narrow; the events it returns want the page's full
         measure, because a log line is long and truncating it is the one thing this screen must
         not do. --}}
        <section class="ss-op-section" aria-labelledby="ss-op-events">
            <div class="ss-op-section__head">
                <h2 class="ss-op-section__title" id="ss-op-events">{{ __('Security events') }}</h2>
                <span class="ss-op-section__count">{{ count($records) }}</span>
            </div>

            @if (count($records) === 0)
                <x-ss.empty
                    icon="shield-check"
                    :title="__('No warnings or critical events in what was read')"
                    :body="__('That is the normal state. It is not proof that nothing happened outside the retention window, or on a day you have filtered out.')" />
            @else
                <div class="ss-op-entries">
                    <div class="ss-table-wrap">
                        <table class="table ss-table ss-table--stack mb-0">
                            <caption class="ss-visually-hidden">
                                {{ __('Security-relevant log events, newest first, with their severity, message and context') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('When') }}</th>
                                    <th scope="col">{{ __('Severity') }}</th>
                                    <th scope="col">{{ __('Event') }}</th>
                                    <th scope="col">{{ __('Day') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($records as $record)
                                    <tr>
                                        <th scope="row" dir="ltr" class="ss-op-machine">{{ $record['at'] }}</th>
                                        <td>
                                            @if ($record['level'] === 'critical')
                                                <span class="ss-badge ss-badge--danger">
                                                    <span class="ss-badge__dot" aria-hidden="true"></span>{{ __('Critical') }}
                                                </span>
                                            @else
                                                <span class="ss-badge ss-badge--warning">
                                                    <span class="ss-badge__dot" aria-hidden="true"></span>{{ __('Warning') }}
                                                </span>
                                            @endif
                                        </td>
                                        <td>
                                            <span class="d-block ss-op-machine" dir="ltr">{{ $record['message'] }}</span>

                                            @if ($record['context'] !== '')
                                                <details class="mt-2">
                                                    <summary>{{ __('Context') }}</summary>
                                                    <pre class="ss-code mb-0" dir="ltr">{{ $record['context'] }}</pre>
                                                </details>
                                            @endif

                                            @if (count($record['trace']) > 0)
                                                <details class="mt-2">
                                                    <summary>{{ __('Trace') }}</summary>
                                                    <pre class="ss-code mb-0" dir="ltr">{{ implode("\n", $record['trace']) }}</pre>
                                                    @if ($record['trace_truncated'])
                                                        <span class="ss-field__hint d-block">
                                                            {{ __('Only the first frames are shown. The full trace is in the log file itself.') }}
                                                        </span>
                                                    @endif
                                                </details>
                                            @endif
                                        </td>
                                        <td dir="ltr" class="ss-op-machine">{{ $record['file'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>

                <p class="ss-field__hint mb-0">
                    {{ __('At most :count events are shown at once, newest first.', ['count' => $maxRecords]) }}
                </p>
            @endif
        </section>
</div>
@endsection
