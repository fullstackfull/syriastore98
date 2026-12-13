{{--
    SUPPORT-004 (fourth clause) — THE SCOPED SUPPORT CONSOLE, index.

    What the mechanism was missing: a surface that SERVES a narrow grant. The scopes were
    expressible, consentable and refused at the impersonation door, and opened nothing -- so every
    real support interaction had to be requested as the widest scope, which is impersonation. This
    page is the narrow ones leading somewhere.

    IT LISTS ONLY THE SIGNED-IN OPERATOR'S OWN LIVE GRANTS. A grant is personal: it authorises one
    named human, so the audit trail names a person and not a team. The platform QUEUE
    (`support_access_queue.blade.php`) is the cross-tenant view of every request; this is the much
    smaller question "what may I open right now".

    EVERY CONTROL IS DRAWN FROM THE PREDICATE THE DOOR CHECKS. The slices offered per grant come
    from `SupportAccessConsole::slicesFor()`, which asks `SupportAccessScope::covers()` -- the same
    call `SupportAccessGate::grantIsActive()` makes when the link is followed. A view that decided
    for itself would offer a link that refuses, and neither half's source would show it.

    `@extends` + `@section`, NEVER the component-slot shape. `layouts/app.blade.php` is the vendored
    WorkDo layout and holds zero slot references, so a view in that shape renders perfect chrome,
    HTTP 200 and an EMPTY content area. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on it.

    NOT TAILWIND on this side, and the buttons are `ss-btn` rather than the host theme's
    `btn btn-primary`: the contrast harness read the host primary control at 2.58:1 against a 4.5
    floor in both dark combinations, because the design system carries host overrides for
    info/warning/success/danger/secondary and none for primary in dark.

    NO FLASH BLOCK: the layout renders session success and error as toasts already, so an inline
    alert would show the operator the same sentence twice. Every refusal in
    `SupportAccessConsoleController` lands here with its own distinct sentence.

    THE DATA HANDLES are what the door tests key on, because a status code photographs the dashboard
    when a gate redirects: `data-ss-support-access-console` for the screen, one per grant and one
    per slice link.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Support console') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Support console') }}
    </li>
@endsection

@section('content')
@php
    /* THE FULL SCOPE VOCABULARY, not just the served slices: a grant's own scope is stated on its
       card whether or not this surface serves it, and a `settings` grant printing the bare word
       `settings` is the machine name reaching a human that `SupportAccessTrail::detailValue()`
       exists to prevent. `$sliceLabels` comes from the controller and covers the three served ones;
       these two are the rest of `SupportAccessScope::all()`. */
    $scopeLabels = $sliceLabels + [
        \App\Support\SupportAccess\SupportAccessScope::SETTINGS => __('Settings'),
        \App\Support\SupportAccess\SupportAccessScope::FULL => __('Everything, including signing in as the merchant'),
    ];
@endphp

<div class="row mb-4" data-ss-support-access-console>
    <div class="col-12">
        <p class="ss-muted">
            {{ __('What you may read right now, and nothing else. Each card is one merchant\'s own consent, for one store, for one part of it, until the time it says.') }}
        </p>
        <p class="ss-muted">
            {{ __('Every page you open here is recorded on the merchant\'s own screen, naming you, the part you opened and when. Nothing on these pages can be changed from them.') }}
        </p>
    </div>
</div>

@if ($grants->isEmpty())
    <div class="row">
        <div class="col-12">
            <x-ss.empty
                icon="shield-off"
                :title="__('You have no open support access')"
                :body="__('Ask for access from the support access queue. A support request waits for that merchant\'s own consent, and emergency access waits for other operators to approve it.')">
                <x-slot:action>
                    <a class="ss-btn ss-btn--primary" href="{{ route('platform.support_access.index') }}">
                        {{ __('Open the support access queue') }}
                    </a>
                </x-slot:action>
            </x-ss.empty>
        </div>
    </div>
@else
    <div class="row">
        <div class="col-12">
            @foreach ($grants as $grant)
                @php
                    $slices = $slicesByGrant[(int) $grant->id] ?? [];
                @endphp

                <x-ss.card
                    :title="$storeNames[$grant->store_id] ?? __('Store :id', ['id' => $grant->store_id])"
                    class="mb-4"
                    data-ss-console-grant="{{ $grant->id }}">

                    <dl class="row">
                        <dt class="col-sm-4">{{ __('What it covers') }}</dt>
                        <dd class="col-sm-8">{{ $scopeLabels[$grant->scope] ?? $grant->scope }}</dd>

                        <dt class="col-sm-4">{{ __('Why you asked') }}</dt>
                        <dd class="col-sm-8">{{ $grant->reason }}</dd>

                        <dt class="col-sm-4">{{ __('Runs out') }}</dt>
                        <dd class="col-sm-8">
                            {{ $grant->expires_at ? $grant->expires_at->toDayDateTimeString() : __('Not recorded, so it is treated as already run out') }}
                        </dd>

                        <dt class="col-sm-4">{{ __('Times used') }}</dt>
                        <dd class="col-sm-8">
                            {{ (int) $grant->uses }}
                            @if ($grant->last_used_at)
                                &mdash; {{ __('last on :date', ['date' => $grant->last_used_at->toDayDateTimeString()]) }}
                            @endif
                        </dd>
                    </dl>

                    @if (($unservedByGrant[(int) $grant->id] ?? false))
                        {{-- A `settings` grant. The console serves no settings page at all, by a
                             recorded decision rather than an omission -- `settings` is a name/value
                             store whose key set is open (the settings controller writes
                             `$request->all()`) and gateway credentials live in it, so neither a
                             whole-table reader nor a hand-picked allowlist is honest. Saying so is
                             the point: an empty page would read as "this store has no settings". --}}
                        <x-ss.help>
                            {{ __('Store settings are not shown here. A settings grant opens nothing in the support console, because that part of a store holds payment credentials among everything else and there is no safe list of what to show.') }}
                        </x-ss.help>
                    @elseif (count($slices) === 0)
                        <x-ss.help>
                            {{ __('This grant opens no page in the support console.') }}
                        </x-ss.help>
                    @else
                        <p class="ss-muted mb-2">
                            {{ __('Opening any of these records a use on the merchant\'s screen. Each page shows at most :count rows.', ['count' => $rowLimit]) }}
                        </p>

                        @foreach ($slices as $slice)
                            <a class="ss-btn ss-btn--secondary me-2 mb-2"
                               data-ss-console-slice="{{ $grant->id }}:{{ $slice }}"
                               href="{{ route('platform.support_access_console.show', ['grant' => $grant->id, 'slice' => $slice]) }}">
                                {{ $sliceLabels[$slice] ?? $slice }}
                            </a>
                        @endforeach
                    @endif
                </x-ss.card>
            @endforeach
        </div>
    </div>
@endif
@endsection
