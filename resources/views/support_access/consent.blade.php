{{--
    SUPPORT-004 / J30 — THE MERCHANT'S SUPPORT-ACCESS CONSENT SCREEN.

    The owner answered J30 on 2026-11-30: "Measure first, then enforce." This is the consent half.
    Enforcement stays off and this page neither reads nor implies it: a grant the merchant has not
    answered authorises nothing, and an operator reaching their store without one is still admitted
    while a support_access_ungranted row is written for the measurement to count.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references, so a view in the component shape
    renders perfect chrome, HTTP 200 and an EMPTY content area -- measured 2026-11-10 in all four
    language/theme combinations. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on that shape
    because the failure is otherwise invisible.

    NOT TAILWIND. The merchant admin is Blade plus the vendored Bootstrap 5 WorkDo theme plus
    `public/css/store-syria-ds.css`; `@vite` appears in zero views and there is no build, so a
    utility class written here would simply not paint.

    BILINGUAL BY CONSTRUCTION: every string is `__()` and direction comes from the layout's own
    `dir`, which follows the principal's own `language`. No hard-coded direction and no directional
    margin, so the page mirrors with the locale.

    THE CONTROL IS DRAWN FROM THE SAME PREDICATE THE DOOR CHECKS. `SupportAccessConsent::isConsentable()`
    and `::isWithdrawable()` decide here and in `SupportAccessConsentController::decide()`. A view
    that decided separately would offer a button that errors, or withhold one the merchant may use,
    and neither failure is visible in the source of either half.

    AN EMERGENCY GRANT IS LISTED WITHOUT A CONSENT CONTROL, and that is SUPPORT-005's separation:
    emergency access is authorised by other operators' approvals INSTEAD of by the merchant. The
    merchant must still SEE it -- it reached their data -- and may still end it.

    EVERY ROW CARRIES `data-ss-support-access-grant`, and a consentable one carries
    `data-ss-support-access-consent`. Those are the handles the door tests key on: a status code
    photographs the dashboard when a gate redirects, so the assertions name something that is only
    on THIS page.

    THE BUTTONS ARE `ss-btn`, NOT THE HOST THEME'S `btn btn-primary`, AND THAT IS A MEASURED
    CORRECTION RATHER THAN A PREFERENCE. The first version of this page used the host classes, and
    the real contrast harness (`measure-lynomia-merchant-live.cjs`, APP_DEBUG off) read the primary
    control at **2.58:1 against a 4.5 floor in BOTH dark combinations** -- rgb(4,34,42) on
    rgb(51,93,168) -- while both light combinations were clean. The design system carries host
    overrides for `.btn-info`, `.btn-warning`, `.btn-success`, `.btn-danger` and `.btn-secondary`
    and has NONE for `.btn-primary` in dark, so the vendored colour paints unaltered. `ss-btn--primary`
    takes `--ss-brand`/`--ss-on-brand`, the tokens the design system's own ratchets check in both
    themes. Re-measured after the swap: 0 findings in all four combinations.

    THE HOST GAP IS NOT FIXED HERE, deliberately: `public/css/store-syria-ds.css` is shared and
    heavily ratcheted, and other merchant views still use `btn btn-primary` (`kyc/index.blade.php`'s
    "Submit for review" among them). It is reported as a separate finding rather than patched from
    inside one feature's view.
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
        \App\Support\SupportAccess\SupportAccessScope::FULL => __('Everything, including signing in as you'),
    ];

    $kindLabels = [
        \App\Support\SupportAccess\AccessKind::SUPPORT => __('Support request'),
        \App\Support\SupportAccess\AccessKind::EMERGENCY => __('Emergency access'),
    ];
@endphp

<div class="row mb-4" data-ss-support-access-screen>
    <div class="col-12">
        <p class="ss-muted">
            {{ __('Store Syria support can ask to see your store\'s data to help you. Nothing is allowed until you say so here, and you can end it at any time.') }}
        </p>
        <p class="ss-muted">
            {{ __('Every request names why it was made, how much of your store it covers and when it runs out. Each time support uses it, that is recorded too.') }}
        </p>
    </div>
</div>

{{--
    NO FLASH BLOCK HERE, AND THAT IS NOT AN OMISSION. `layouts/app.blade.php` already renders
    `session('success')` and `session('error')` as toasts (`show_toastr`, near the foot of the
    layout), so an inline `alert` on this page would show the merchant the same sentence twice. The
    KYC merchant screens render none either, for the same reason. The toast's own contrast is
    ratcheted by `tests/Unit/Ui/ToastContrastTest`; a Bootstrap `.alert` here would have been a
    third flash surface with no override in the design system's host block.
--}}

<div class="row">
    <div class="col-12">
        @if ($grants->isEmpty())
            <x-ss.card :title="__('Support access')">
                <x-ss.empty
                    :title="__('Nobody has asked for access')"
                    :body="__('When Store Syria support asks to see your store\'s data, the request will appear here for you to allow or refuse. Nothing is missing from your account.')"
                    icon="shield-off" />
            </x-ss.card>
        @else
            @foreach ($grants as $grant)
                @php
                    $isConsentable = \App\Support\SupportAccess\SupportAccessConsent::isConsentable($grant);
                    $isWithdrawable = \App\Support\SupportAccess\SupportAccessConsent::isWithdrawable($grant);

                    if ($grant->isRevoked()) {
                        $stateTone = 'neutral';
                        $stateLabel = __('Ended');
                    } elseif ($grant->hasExpired()) {
                        $stateTone = 'neutral';
                        $stateLabel = __('Run out');
                    } elseif ($grant->isEmergency()) {
                        $stateTone = 'warning';
                        $stateLabel = __('Emergency access');
                    } elseif ($grant->isConsented()) {
                        $stateTone = 'success';
                        $stateLabel = __('Allowed by you');
                    } else {
                        $stateTone = 'info';
                        $stateLabel = __('Waiting for your answer');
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
                        <dd class="col-sm-8">{{ $storeNames[$grant->store_id] ?? __('Your store') }}</dd>

                        <dt class="col-sm-4">{{ __('Why') }}</dt>
                        <dd class="col-sm-8">{{ $grant->reason }}</dd>

                        <dt class="col-sm-4">{{ __('What it covers') }}</dt>
                        <dd class="col-sm-8">{{ $scopeLabels[$grant->scope] ?? $grant->scope }}</dd>

                        <dt class="col-sm-4">{{ __('Runs out') }}</dt>
                        <dd class="col-sm-8">
                            {{ $grant->expires_at ? $grant->expires_at->toDayDateTimeString() : __('Not recorded, so it is treated as already run out') }}
                        </dd>

                        @if ($grant->isConsented())
                            <dt class="col-sm-4">{{ __('You allowed it') }}</dt>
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

                    @if ($grant->isEmergency() && ! $grant->isRevoked())
                        <x-ss.help>
                            {{ __('Emergency access is approved by other Store Syria staff rather than by you, because it is used when something cannot wait. You were not asked, and you can still end it here.') }}
                        </x-ss.help>
                    @endif

                    {{-- SUPPORT-004 — THE TRAIL, WHICH IS THE PROMISE ABOVE KEPT.

                         This card used to end at "Times used: 3 — last on ...", under a sentence at
                         the top of the screen promising "Each time support uses it, that is recorded
                         too." The record was real — `SupportAccessAudit` writes ten action names
                         into `audit_logs` and `recordUse()`'s own docblock says the point is that a
                         merchant "gets a list rather than a yes" — and the only reader of those rows
                         anywhere was an operator-facing console report. A tally is not a list.

                         THE COUNTERS STAY. "Consented and never used" and "used sixty times" are
                         different facts a merchant should see without reading a trail, which is the
                         argument `recordUse()` makes for keeping both.

                         `<ol>` AND NOT A TABLE: this is a sequence of events, which is what an
                         ordered list means, and it reads correctly in both directions without a
                         column layout to mirror. Newest first, which the heading says. --}}
                    @php $ssTrail = $trails[$grant->id] ?? ['events' => [], 'truncated' => false]; @endphp

                    <h3 class="h6 mt-4 mb-1">{{ __('What happened, newest first') }}</h3>

                    @if (count($ssTrail['events']) === 0)
                        <p class="ss-muted mb-0" data-ss-support-access-trail="empty">
                            {{ __('Nothing has been recorded against this request yet.') }}
                        </p>
                    @else
                        <ol class="mb-0 ps-3" data-ss-support-access-trail="{{ $grant->id }}">
                            @foreach ($ssTrail['events'] as $ssEvent)
                                <li class="mb-2">
                                    <strong>{{ $ssEvent->label }}</strong>

                                    <span class="ss-muted d-block">
                                        @if ($ssEvent->at !== null)
                                            {{ $ssEvent->at->toDayDateTimeString() }}
                                        @endif

                                        @if ($ssEvent->actor_id === null)
                                            {{-- NO ACTOR IS A REAL STATE AND IS SAID, NOT GUESSED: consent
                                                 writes its row with a null actor because the merchant's own
                                                 click IS the event. Inventing a person here would be a
                                                 fabrication in an audit trail. --}}
                                            &mdash; {{ __('recorded by Store Syria') }}
                                        @else
                                            &mdash; {{ $ssEvent->actor_name ?? __('Unknown') }}
                                        @endif
                                    </span>

                                    @if (count($ssEvent->details) > 0)
                                        <span class="ss-field__hint d-block">
                                            @foreach ($ssEvent->details as $ssKey => $ssValue)
                                                {{ \App\Support\SupportAccess\SupportAccessTrail::detailLabel($ssKey) }}: {{ \App\Support\SupportAccess\SupportAccessTrail::detailValue($ssKey, $ssValue) }}@if (! $loop->last) · @endif
                                            @endforeach
                                        </span>
                                    @endif
                                </li>
                            @endforeach
                        </ol>

                        @if ($ssTrail['truncated'])
                            <p class="ss-muted mb-0 mt-2" data-ss-support-access-trail-truncated>
                                {{ __('This shows the most recent :count events on this request. There are more.', ['count' => \App\Support\SupportAccess\SupportAccessTrail::LIMIT]) }}
                            </p>
                        @endif
                    @endif

                    @if ($isConsentable)
                        <form method="POST" action="{{ route('support-access.consent', $grant->id) }}" class="d-inline mt-3">
                            @csrf
                            <button
                                type="submit"
                                class="ss-btn ss-btn--primary"
                                data-ss-support-access-consent="{{ $grant->id }}">
                                {{ __('Allow this access') }}
                            </button>
                        </form>
                    @endif

                    @if ($isWithdrawable)
                        <form method="POST" action="{{ route('support-access.revoke', $grant->id) }}" class="d-inline">
                            @csrf
                            <button
                                type="submit"
                                class="ss-btn ss-btn--secondary"
                                data-ss-support-access-revoke="{{ $grant->id }}">
                                {{ $grant->isConsented() ? __('End this access') : __('Refuse this request') }}
                            </button>
                        </form>
                    @endif
                </x-ss.card>
            @endforeach
        @endif
    </div>
</div>
@endsection
