{{--
    IAM-001 — FINE-GRAINED AREAS FOR SUPER ADMIN STAFF.

    «صلاحيات دقيقة لموظفي Super Admin.» Operator access in this product was BINARY: every
    operator-gated route's only test is `UserPolicy::isOperator()`, a string comparison on
    `users.type`, so an account that could read platform revenue could also decommission a
    Lynomia link. This screen is where an UNRESTRICTED operator scopes a staff account.

    ONLY AN UNRESTRICTED OPERATOR SEES THIS PAGE, and the area it belongs to is the one area
    `OperatorAreas` refuses to make grantable — so a scoped account cannot widen itself, and
    there is no form field here that names a subject: the id is a route parameter.

    FAIL OPEN IS THE DEFAULT AND THE SCREEN SAYS SO. An account with no restriction reaches
    everything, exactly as today, so the page's own copy states what the default is rather
    than leaving an operator to infer it from an empty column.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape: `layouts/app.blade.php` is the
    vendored WorkDo layout and holds zero `$slot` references, so a view in the component shape
    renders perfect chrome, HTTP 200 and an EMPTY content area.

    NOT TAILWIND. Bootstrap 5 plus `public/css/store-syria-ds.css`. Every string `__()`, no
    hard-coded direction and no directional margin, so the page mirrors with the locale.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Operator access') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Operator access') }}
    </li>
@endsection

@section('content')
@php
    $areaLabels = [
        'analytics' => __('Platform analytics'),
        'revenue' => __('Platform revenue'),
        'resources' => __('Platform resources'),
        'operations' => __('Operations'),
        'stores' => __('Stores'),
        'decisions' => __('Decision queue'),
        'approvals' => __('Two-person approvals'),
        'verification' => __('Verification queue'),
        'support-access' => __('Support access'),
        'support-console' => __('Support console'),
        'incidents' => __('Incidents'),
        'maintenance' => __('Maintenance'),
        'feature-control' => __('Feature control'),
        'release-notes' => __('Release notes'),
        'site-content' => __('Official website content'),
        'documentation' => __('Documentation'),
        /* The three below were MISSING until 2026-12-13, and the fallback at the render
           site is `$areaLabels[$area] ?? $area`, so this screen printed the raw path
           segments `host-claims`, `security-log` and `staff` as checkbox labels and in
           the "Allowed:" line -- in BOTH languages, because a raw segment is not a
           translation key and never reaches the translator at all. Each label is the
           screen's OWN title, so the word on the box is the word on the screen it opens;
           all three keys already carried Arabic.
           A PHP comment and not a Blade one: this block is inside `@php`, where a Blade
           comment is a PHP syntax error. The delimiters are deliberately not written out
           here either -- CLAUDE.md records that Blade's comment pass is non-greedy over
           the whole file, so prose naming a delimiter is the census-reads-comments trap
           in its compiler form.
           `OperatorAreaCensusTest::test_every_grantable_area_is_labelled_on_this_screen()`
           asserts the set in both directions and asserts the Arabic. */
        'host-claims' => __('Domain claims'),
        'security-log' => __('Security log'),
        'staff' => __('Operator staff'),
        'plans' => __('Plans and plan coupons'),
        'payments' => __('Subscription payments and refunds'),
        $selfGoverning => __('Operator access'),
    ];
@endphp

<div class="row mb-4">
    <div class="col-12">
        <p class="ss-muted">
            {{ __('An operator account with no limit set reaches every part of the platform. Choose the areas a staff account may open, and everything else is refused.') }}
        </p>
        <p class="ss-muted">
            {{ __('Only an operator with full access can change these limits, and nobody can change their own. The Operator access area itself can never be granted, so a limited account cannot widen itself.') }}
        </p>
        <p class="ss-muted">
            {{ __('These limits cover the platform screens. They do not cover the Lynomia integration or the Zid channel screens, which a limited account can still open.') }}
        </p>
    </div>
</div>

@if (session('error'))
    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-alert ss-alert--danger" role="alert">{{ session('error') }}</div>
        </div>
    </div>
@endif

@if (session('success'))
    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-alert ss-alert--success" role="status">{{ session('success') }}</div>
        </div>
    </div>
@endif

@foreach ($operators as $operator)
    @php
        $operatorId = (int) $operator->id;
        $restriction = $restrictions[$operatorId] ?? null;
        $isSelf = $operatorId === $actorId;
    @endphp

    <div class="row mb-4">
        <div class="col-12">
            <x-ss.card :title="$operator->name ?: __('Operator :id', ['id' => $operatorId])">
                <p>
                    <x-ss.status-badge
                        :tone="$restriction === null ? 'info' : 'warning'"
                        :label="$restriction === null ? __('Full access') : __('Limited access')" />
                    @if ($isSelf)
                        <x-ss.status-badge tone="neutral" :label="__('This is you')" />
                    @endif
                </p>

                <p class="ss-muted">{{ $operator->email }}</p>

                @if ($restriction !== null)
                    <p class="ss-muted">
                        @if ($restriction === [])
                            {{ __('No platform area at all.') }}
                        @else
                            {{ __('Allowed:') }}
                            {{-- THROUGH `$grantable`, so a reserved area that somehow reached the
                                 stored row is never shown as allowed: `OperatorAreaAccess` refuses
                                 it whatever the row says, and a screen that listed it would be
                                 telling the operator the opposite of what the gate does. --}}
                            {{ implode(' · ', array_map(fn ($area) => $areaLabels[$area] ?? $area, array_values(array_intersect($restriction, $grantable)))) }}
                        @endif
                    </p>
                @endif

                @if ($isSelf)
                    <p class="ss-muted">{{ __('You cannot limit your own access.') }}</p>
                @else
                    <form method="POST" action="{{ route('platform.operator-access.restrict', $operatorId) }}">
                        @csrf

                        <x-ss.choice-group
                            :name="'areas-' . $operatorId"
                            :legend="__('Areas this account may open')"
                            :hint="__('Tick an area to allow it. Leaving every box clear limits the account to no platform area at all, which is how you suspend a staff member without deleting them.')">

                            <div class="row">
                                @foreach ($grantable as $area)
                                    <div class="col-lg-4 col-md-6 col-12">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox"
                                                   name="areas[]" value="{{ $area }}"
                                                   id="area-{{ $operatorId }}-{{ $area }}"
                                                   @checked(is_array($restriction) && in_array($area, $restriction, true))>
                                            <label class="form-check-label" for="area-{{ $operatorId }}-{{ $area }}">
                                                {{ $areaLabels[$area] ?? $area }}
                                            </label>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </x-ss.choice-group>

                        <div class="mt-3">
                            <button type="submit" class="ss-btn ss-btn--primary ss-btn--sm">
                                {{ __('Limit this account') }}
                            </button>
                        </div>
                    </form>

                    @if ($restriction !== null)
                        <form method="POST" action="{{ route('platform.operator-access.lift', $operatorId) }}" class="mt-3">
                            @csrf
                            <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">
                                {{ __('Give full access back') }}
                            </button>
                        </form>
                    @endif
                @endif
            </x-ss.card>
        </div>
    </div>
@endforeach
@endsection
