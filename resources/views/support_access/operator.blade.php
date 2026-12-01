{{--
    SUPPORT-005 / SUPPORT-004 — THE OPERATOR'S SUPPORT-ACCESS DESK.

    The one piece both requirement rows name as outstanding engineering. SUPPORT-005's next action
    reads "Still to build: the operator approval screen -- SupportAccessGrants::decide() is callable
    and nothing calls it from a surface", and SUPPORT-004's gap (b) names the request half, whose
    absence is also why the merchant's consent screen ships with no "request access" control.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references, so a view written in the component
    shape renders perfect chrome, HTTP 200 and an EMPTY content area -- measured 2026-11-10 in all
    four language/theme combinations. tests/Unit/Ui/SlotLayoutViewsRenderTest fails on that shape
    because the failure is otherwise invisible.

    NOT TAILWIND. The merchant admin is Blade plus the vendored Bootstrap 5 WorkDo theme plus
    `public/css/store-syria-ds.css`; `@vite` appears in zero views and there is no `public/build`,
    so a utility class written here would simply not paint. `.ss-btn`, `.ss-input`, `.ss-select`,
    `.ss-label` and `.ss-code` and nothing else.

    THE BUTTONS ARE `ss-btn`, NOT THE HOST THEME'S `btn btn-primary`, AND THAT IS A MEASURED
    CORRECTION INHERITED FROM THE MERCHANT CONSENT SCREEN RATHER THAN A PREFERENCE. That page's
    first version used the host classes and the real compositing harness read the primary control at
    2.58:1 against a 4.5 floor in BOTH dark combinations -- the design system carries host overrides
    for `.btn-info`, `.btn-warning`, `.btn-success`, `.btn-danger` and `.btn-secondary` and NONE for
    `.btn-primary` in dark, so the vendored colour paints unaltered.

    BILINGUAL BY CONSTRUCTION: every string is `__()` and direction comes from the layout's own
    `dir`, which follows the principal's own language. No hard-coded direction and no directional
    margin, so the page mirrors with the locale.

    NO COLOUR CARRIES MEANING ALONE. Every state is an `<x-ss.status-badge>` whose dot is explicitly
    not decoration -- the dot plus the TEXT is the signal -- and the approval count beside it
    repeats the same fact in words, so a reader who cannot distinguish the hues loses nothing.

    THE CONTROLS ARE DRAWN FROM THE SAME PREDICATES THE DOORS CHECK.
    `SupportAccessOperatorDesk::isApprovableBy()` and `::isEndableBy()` decide here and in
    `PlatformSupportAccessController`. A view that decided separately would offer a button that
    errors, or withhold one the operator may use, and neither failure is visible in the source of
    either half.

    AN ORDINARY SUPPORT GRANT IS LISTED WITHOUT AN APPROVAL CONTROL, and that is SUPPORT-005's
    «منفصل» seen from the operator's side: emergency access is authorised by N operator approvals
    INSTEAD of merchant consent, so an approval control on an ordinary grant would collapse the two
    paths exactly as a forged consent control would have collapsed them from the merchant's side.
    The reason is printed instead, because the thing to do about such a grant is wait.

    DECLINING IS AS REACHABLE AS APPROVING. The N-approver rule is a control only if dissent is as
    easy to record as assent; a desk offering one button asks a leading question of the person whose
    refusal is the whole mechanism.

    NO FLASH BLOCK HERE, AND THAT IS NOT AN OMISSION. `layouts/app.blade.php` already renders
    `session('success')` and `session('error')` as toasts near its foot, so an inline alert would
    show the operator the same sentence twice. The toast's own contrast is ratcheted by
    tests/Unit/Ui/ToastContrastTest.

    EVERY ROW CARRIES `data-ss-support-access-grant` and an approvable one carries
    `data-ss-support-access-approve`. Those are the handles the door tests key on: a status code
    photographs the dashboard when a gate redirects, so the assertions name something that is only
    on THIS page.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Support access') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Support access') }}
    </li>
@endsection

@section('content')
@php
    $scopeLabels = [
        \App\Support\SupportAccess\SupportAccessScope::ORDERS => __('Orders'),
        \App\Support\SupportAccess\SupportAccessScope::CATALOGUE => __('Products'),
        \App\Support\SupportAccess\SupportAccessScope::CUSTOMERS => __('Customers'),
        \App\Support\SupportAccess\SupportAccessScope::SETTINGS => __('Settings'),
        \App\Support\SupportAccess\SupportAccessScope::FULL => __('Everything, including signing in as the merchant'),
    ];

    $kindLabels = [
        \App\Support\SupportAccess\AccessKind::SUPPORT => __('Support request'),
        \App\Support\SupportAccess\AccessKind::EMERGENCY => __('Emergency access'),
    ];
@endphp

<div class="row mb-4" data-ss-support-access-desk>
    <div class="col-12">
        <p class="ss-muted">
            {{ __('Every request to reach a merchant\'s data is listed here, with who asked, why, how much of the store it covers and when it runs out.') }}
        </p>
        <p class="ss-muted">
            {{ __('An ordinary support request waits for the merchant to allow it. Emergency access does not ask the merchant: it waits for other Store Syria staff to approve it instead, and one refusal stops it.') }}
        </p>
    </div>
</div>

{{-- ================================ asking ================================ --}}
<div class="row mb-4">
    <div class="col-12">
        <x-ss.card :title="__('Ask for access to a store')"
                   :note="__('A new request allows nothing. An ordinary request waits for that merchant to allow it; an emergency one waits for other staff to approve it.')">
            @if ($storeChoices === [])
                <x-ss.empty
                    :title="__('There are no stores to ask about')"
                    :body="__('When a merchant creates a store it will appear in this list.')"
                    icon="store" />
            @else
                <form method="POST" action="{{ route('platform.support_access.request') }}">
                    @csrf

                    <div class="d-flex flex-wrap gap-3 align-items-end mb-3">
                        <div class="ss-field">
                            {{-- The design system's required marker, AFTER the label and not inside
                                 it, and `aria-hidden` because what announces the constraint to
                                 assistive technology is the control's own attribute. The class
                                 name is deliberately not written in this comment: that census is a
                                 text search over the view, so prose quoting the string it greps
                                 for would satisfy it while the span was missing. --}}
                            <label class="ss-label" for="support-access-store">{{ __('Store') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <select class="ss-select" id="support-access-store" name="store_id" required>
                                @foreach ($storeChoices as $storeId => $storeName)
                                    <option value="{{ $storeId }}">{{ $storeName }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="ss-field">
                            <label class="ss-label" for="support-access-kind">{{ __('Kind') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <select class="ss-select" id="support-access-kind" name="kind" required>
                                @foreach ($kinds as $kind)
                                    <option value="{{ $kind }}">{{ $kindLabels[$kind] ?? $kind }}</option>
                                @endforeach
                            </select>
                            <p class="ss-field__hint">
                                {{ __('Emergency access skips the merchant, so it runs out sooner and needs other staff to approve it.') }}
                            </p>
                        </div>

                        <div class="ss-field">
                            <label class="ss-label" for="support-access-scope">{{ __('What it covers') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <select class="ss-select" id="support-access-scope" name="scope" required>
                                @foreach ($scopes as $scope)
                                    <option value="{{ $scope }}">{{ $scopeLabels[$scope] ?? $scope }}</option>
                                @endforeach
                            </select>
                            <p class="ss-field__hint">
                                {{ __('Only the widest choice allows signing in as the merchant, because signing in as somebody cannot be narrowed afterwards.') }}
                            </p>
                        </div>

                        <div class="ss-field">
                            <label class="ss-label" for="support-access-minutes">{{ __('Minutes') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input class="ss-input" id="support-access-minutes" type="number" name="duration_minutes"
                                   min="1" max="{{ max($maxSupportMinutes, $maxEmergencyMinutes) }}" value="60" required>
                            <p class="ss-field__hint">
                                {{ __('At most :support minutes for a support request and :emergency for an emergency one.', ['support' => $maxSupportMinutes, 'emergency' => $maxEmergencyMinutes]) }}
                            </p>
                        </div>
                    </div>

                    <div class="ss-field mb-3">
                        <label class="ss-label" for="support-access-reason">{{ __('Why') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input class="ss-input" id="support-access-reason" type="text" name="reason" maxlength="1000" required>
                        <p class="ss-field__hint">
                            {{ __('The merchant and the approvers both read this, so write what you need to do and not a reference number.') }}
                        </p>
                    </div>

                    <button type="submit" class="ss-btn ss-btn--primary" data-ss-support-access-ask>
                        {{ __('Record this request') }}
                    </button>
                </form>
            @endif
        </x-ss.card>
    </div>
</div>

{{-- ================================ the queue ================================ --}}
<div class="row">
    <div class="col-12">
        @if ($grants->isEmpty())
            <x-ss.card :title="__('Requests')">
                <x-ss.empty
                    :title="__('Nothing has been asked for')"
                    :body="__('When somebody asks to reach a merchant\'s data, the request appears here with its reason and its state.')"
                    icon="shield-off" />
            </x-ss.card>
        @else
            @foreach ($grants as $grant)
                @php
                    $subject = $subjects[$grant->id] ?? ['store' => null, 'merchant' => null, 'grantee' => null];
                    $summary = \App\Support\SupportAccess\SupportAccessOperatorDesk::approvalSummary($grant);
                    $isApprovable = \App\Support\SupportAccess\SupportAccessOperatorDesk::isApprovableBy($grant, auth('web')->user());
                    $isEndable = \App\Support\SupportAccess\SupportAccessOperatorDesk::isEndableBy($grant, auth('web')->user());

                    if ($grant->isRevoked()) {
                        $stateTone = 'neutral';
                        $stateLabel = __('Ended');
                    } elseif ($grant->hasExpired()) {
                        $stateTone = 'neutral';
                        $stateLabel = __('Run out');
                    } elseif ($summary['declined'] > 0) {
                        $stateTone = 'danger';
                        $stateLabel = __('Refused by staff');
                    } elseif ($summary['live']) {
                        $stateTone = 'warning';
                        $stateLabel = __('Emergency access is live');
                    } elseif ($grant->isEmergency()) {
                        $stateTone = 'info';
                        $stateLabel = __('Waiting for staff approval');
                    } elseif ($grant->isConsented()) {
                        $stateTone = 'success';
                        $stateLabel = __('Allowed by the merchant');
                    } else {
                        $stateTone = 'info';
                        $stateLabel = __('Waiting for the merchant');
                    }
                @endphp

                <x-ss.card
                    :title="$kindLabels[$grant->kind] ?? $grant->kind"
                    class="mb-4"
                    data-ss-support-access-grant="{{ $grant->id }}">

                    <p>
                        <x-ss.status-badge :tone="$stateTone" :label="$stateLabel" />
                    </p>

                    <dl class="row">
                        <dt class="col-sm-4">{{ __('Store') }}</dt>
                        <dd class="col-sm-8">
                            {{ $subject['store'] ?? __('That store no longer exists') }}
                            <span class="ss-code">{{ $grant->store_id }}</span>
                        </dd>

                        <dt class="col-sm-4">{{ __('Merchant') }}</dt>
                        <dd class="col-sm-8">{{ $subject['merchant'] ?? __('That account no longer exists') }}</dd>

                        <dt class="col-sm-4">{{ __('Asked for by') }}</dt>
                        <dd class="col-sm-8">{{ $subject['grantee'] ?? __('That account no longer exists') }}</dd>

                        <dt class="col-sm-4">{{ __('Why') }}</dt>
                        <dd class="col-sm-8">{{ $grant->reason }}</dd>

                        <dt class="col-sm-4">{{ __('What it covers') }}</dt>
                        <dd class="col-sm-8">{{ $scopeLabels[$grant->scope] ?? $grant->scope }}</dd>

                        <dt class="col-sm-4">{{ __('Runs out') }}</dt>
                        <dd class="col-sm-8">
                            {{ $grant->expires_at ? $grant->expires_at->toDayDateTimeString() : __('Not recorded, so it is treated as already run out') }}
                        </dd>

                        @if ($grant->isEmergency())
                            <dt class="col-sm-4">{{ __('Approvals') }}</dt>
                            <dd class="col-sm-8">
                                {{ __(':approved of :required staff have approved, and :declined have refused.', [
                                    'approved' => $summary['approved'],
                                    'required' => $summary['required'],
                                    'declined' => $summary['declined'],
                                ]) }}
                            </dd>
                        @endif

                        @if ($grant->isConsented())
                            <dt class="col-sm-4">{{ __('Allowed by the merchant') }}</dt>
                            <dd class="col-sm-8">{{ $grant->consented_at->toDayDateTimeString() }}</dd>
                        @endif

                        @if ($grant->isRevoked())
                            <dt class="col-sm-4">{{ __('Ended') }}</dt>
                            <dd class="col-sm-8">{{ $grant->revoked_at->toDayDateTimeString() }}</dd>
                        @endif

                        <dt class="col-sm-4">{{ __('Times used') }}</dt>
                        <dd class="col-sm-8">
                            {{ (int) $grant->uses }}
                            @if ($grant->last_used_at)
                                &mdash; {{ __('last on :date', ['date' => $grant->last_used_at->toDayDateTimeString()]) }}
                            @endif
                        </dd>
                    </dl>

                    @if (! $grant->isEmergency() && ! $grant->isRevoked() && ! $grant->isConsented())
                        <x-ss.help>
                            {{ __('This one waits for the merchant. Nothing here can answer it on their behalf, because a request somebody could approve for themselves is not consent.') }}
                        </x-ss.help>
                    @endif

                    @if ($grant->isEmergency() && ! $isApprovable && ! $grant->isRevoked() && ! $grant->hasExpired())
                        <x-ss.help>
                            {{ __('You cannot decide on this one: either you asked for it, or you have already answered it.') }}
                        </x-ss.help>
                    @endif

                    @if ($isApprovable)
                        <div class="ss-field mb-3">
                            <label class="ss-label" for="support-access-note-{{ $grant->id }}">{{ __('A note, if you want one on the record') }}</label>
                            <input class="ss-input" id="support-access-note-{{ $grant->id }}" type="text"
                                   form="support-access-approve-{{ $grant->id }}" name="note" maxlength="1000">
                        </div>

                        <form method="POST" id="support-access-approve-{{ $grant->id }}"
                              action="{{ route('platform.support_access.approve', $grant->id) }}" class="d-inline">
                            @csrf
                            <button type="submit" class="ss-btn ss-btn--primary"
                                    data-ss-support-access-approve="{{ $grant->id }}">
                                {{ __('Approve this emergency access') }}
                            </button>
                        </form>

                        <form method="POST"
                              action="{{ route('platform.support_access.decline', $grant->id) }}" class="d-inline">
                            @csrf
                            <button type="submit" class="ss-btn ss-btn--danger-quiet"
                                    data-ss-support-access-decline="{{ $grant->id }}">
                                {{ __('Refuse it') }}
                            </button>
                        </form>
                    @endif

                    @if ($isEndable)
                        <form method="POST"
                              action="{{ route('platform.support_access.end', $grant->id) }}" class="d-inline">
                            @csrf
                            <button type="submit" class="ss-btn ss-btn--secondary"
                                    data-ss-support-access-end="{{ $grant->id }}">
                                {{ __('End this access now') }}
                            </button>
                        </form>
                    @endif
                </x-ss.card>
            @endforeach
        @endif
    </div>
</div>
@endsection
