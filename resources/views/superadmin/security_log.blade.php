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
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Security log') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Security log') }}
    </li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

<div class="row mb-4">
    <div class="col-12">
        <div class="ss-card">
            <h2 class="h5 mb-1">{{ __('What this screen is for') }}</h2>

            <p class="ss-muted">
                {{ __('The application records every security-relevant event — a refused permission, a rejected gateway callback, a tenancy mismatch, a failed signature — as a warning or a critical line in its log. This screen reads those lines back so you do not need shell access to the server to see them.') }}
            </p>

            <p class="ss-stat__hint mb-0">
                {{ __('This is a reader, not an alert: opening this page is the only way anybody learns what is on it. Who is notified, at what threshold and how quickly is still an open decision, so do not treat an empty list as confirmation that somebody would have been told.') }}
            </p>
        </div>
    </div>
</div>

<div class="row mb-4">
    <div class="col-12">
        <div class="ss-card">
            <h2 class="h5 mb-3">{{ __('Where these lines come from') }}</h2>

            <div class="ss-stats">
                <div class="ss-stat">
                    <span class="ss-stat__label">{{ __('Channel') }}</span>
                    <span class="ss-stat__value" dir="ltr">{{ $channel ?? __('None') }}</span>
                    <span class="ss-stat__hint">{{ __('The log channel the application writes files through.') }}</span>
                </div>

                <div class="ss-stat">
                    <span class="ss-stat__label">{{ __('Retention') }}</span>
                    <span class="ss-stat__value">
                        @if ($retentionDays === null)
                            {{ __('Does not rotate') }}
                        @else
                            {{ $retentionDays }} {{ __('days') }}
                        @endif
                    </span>
                    <span class="ss-stat__hint">{{ __('Older files are deleted automatically. Anything you need to keep beyond this window must be copied out.') }}</span>
                </div>

                <div class="ss-stat">
                    <span class="ss-stat__label">{{ __('Level') }}</span>
                    <span class="ss-stat__value">
                        @if ($admitsTheInventory)
                            <span class="ss-badge ss-badge--success">
                                <span class="ss-badge__dot" aria-hidden="true"></span>{{ __('Warnings are recorded') }}
                            </span>
                        @else
                            <span class="ss-badge ss-badge--danger">
                                <span class="ss-badge__dot" aria-hidden="true"></span>{{ __('Warnings are being discarded') }}
                            </span>
                        @endif
                    </span>
                    <span class="ss-stat__hint">{{ __('The configured level is held at or below warning, so the environment cannot silence these lines. If this ever says otherwise, the list below is incomplete and the deployment is misconfigured.') }}</span>
                </div>

                <div class="ss-stat">
                    <span class="ss-stat__label">{{ __('Files available') }}</span>
                    <span class="ss-stat__value">{{ count($files) }}</span>
                    <span class="ss-stat__hint">{{ __('One per day the application logged anything, inside the retention window.') }}</span>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row mb-4">
    <div class="col-12">
        <div class="ss-card">
            <h2 class="h5 mb-3">{{ __('Narrow the list') }}</h2>

            {{-- GET, so a narrowed view is a bookmarkable address an operator can paste into an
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

                    @if ($selectedFile !== null || $selectedLevel !== null || ($search !== null && $search !== ''))
                        <a class="ss-btn ss-btn--ghost ms-2" href="{{ route('platform.security-log.index') }}">
                            {{ __('Clear filters') }}
                        </a>
                    @endif
                </div>
            </form>
        </div>
    </div>
</div>

<div class="row mb-4">
    <div class="col-12">
        <div class="ss-card">
            <h2 class="h5 mb-3">{{ __('Security events') }}</h2>

            {{-- WHAT WAS ACTUALLY READ, SAID OUT LOUD. An operator looking at an empty list must be
                 able to tell "nothing happened" from "nothing was read", and the two look identical
                 otherwise — which is exactly the failure this whole row is about. --}}
            <p class="ss-field__hint">
                @if (count($scanned) === 0)
                    {{ __('No log file was read. Either nothing has been logged yet, or the chosen day is no longer inside the retention window.') }}
                @else
                    {{ __('Read from:') }}
                    <span dir="ltr">{{ implode(', ', $scanned) }}</span>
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

            @if (count($records) === 0)
                <x-ss.empty
                    icon="shield-check"
                    :title="__('No warnings or critical events in what was read')"
                    :body="__('That is the normal state. It is not proof that nothing happened outside the retention window, or on a day you have filtered out.')" />
            @else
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
                                    <th scope="row" dir="ltr">{{ $record['at'] }}</th>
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
                                        <span class="d-block" dir="ltr">{{ $record['message'] }}</span>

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
                                    <td dir="ltr">{{ $record['file'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <p class="ss-field__hint mt-3 mb-0">
                    {{ __('At most :count events are shown at once, newest first.', ['count' => $maxRecords]) }}
                </p>
            @endif
        </div>
    </div>
</div>
@endsection
