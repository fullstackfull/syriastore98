{{--
    `MKT-001` (c) — THE MARKETING SECTION'S LANDING PAGE, and `MKT-002`'s "simple by default".

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references, so a view in the component shape
    renders perfect chrome, HTTP 200 and an EMPTY content area — measured, in all four
    language/theme combinations. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on that shape
    because the failure is otherwise invisible.

    NOTHING HERE DECIDES WHO SEES WHAT. The controller has already asked
    `MarketingSection::visibleFor()`, which calls the destinations' own shared predicate; this file
    renders the answer. A `@permission` directive here would be a SECOND, different question —
    `isAbleTo()` alone, which hides a tile from the platform operator the routes admit — and that is
    the exact trap `marketing/_analytics_link.blade.php` records for direction (a).

    BILINGUAL BY CONSTRUCTION. Every string is `__()`; the capability titles and descriptions come
    from `MarketingSection::CAPABILITIES` and are passed through `__()` here, so a translator has one
    place to work from. There is no hard-coded `ltr`/`rtl` and no directional margin or padding in
    this file — the grid and the icon spacing mirror with the page, because direction comes from the
    layout's own `dir` (the admin side follows the locale, not a SITE_RTL setting).

    `me-2` IS NOT A DIRECTIONAL EXCEPTION: Bootstrap 5's `me-*` is the LOGICAL margin-inline-end
    utility, so it flips with `dir="rtl"` by itself. A `mr-*` here would not.
--}}
@extends('layouts.app')

@section('page-title', __('Marketing'))

@section('action-button')
    {{-- `MKT-001` (a), ALREADY BUILT AND REUSED RATHER THAN RE-IMPLEMENTED. The marketing→analytics
         direction is one shared partial gated on the analytics route's own predicate; the overview
         is a marketing surface like the other five, so it carries the same control. --}}
    <div class="text-end d-flex all-button-box justify-content-md-end justify-content-center">
        @include('marketing._analytics_link')
    </div>
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Marketing') }}</li>
@endsection

@section('content')
    <div class="row mb-4">
        <div class="col-12">
            <p class="ss-muted">
                {{ __('Everything that brings shoppers back. Only the tools you can open are listed.') }}
            </p>
        </div>
    </div>

    @if (empty($capabilities))
        {{--
            THE HONEST EMPTY STATE. A principal can hold `Manage Marketing` and none of the seven
            capability permissions — a delegated staff member given the section and nothing in it —
            and the platform operator reaches this arm by construction, holding no Laratrust role at
            all (`GAP-218`). Rendering an empty grid would read as "the store has no marketing
            tools", which is a different and false claim.
        --}}
        <div class="ss-scope ss-empty" role="status">
            <div class="ss-empty__icon" aria-hidden="true">
                <i class="ti ti-confetti"></i>
            </div>
            <h2 class="ss-empty__title">{{ __('No marketing tools are available to you') }}</h2>
            <p class="ss-empty__body">
                {{ __('Your role does not include any of the marketing capabilities. Ask the store owner to grant the ones you need.') }}
            </p>
        </div>
    @else
        <div class="row">
            @foreach ($capabilities as $capability)
                <div class="col-xl-4 col-md-6 mb-4 d-flex">
                    <x-ss.card class="w-100">
                        <h2 class="ss-card__title mb-2">
                            <i class="ti ti-{{ $capability['icon'] }} me-2" aria-hidden="true"></i>
                            {{ __($capability['title']) }}
                        </h2>

                        <p class="ss-muted mb-3">{{ __($capability['description']) }}</p>

                        {{--
                            THE ACCESSIBLE NAME CARRIES THE CAPABILITY, not just "Open".
                            `StorefrontAccessibleNamesTest`'s rule applies to any surface that
                            repeats one control: seven links all named "Open" give a screen-reader
                            user seven identical destinations. The visible label stays short and
                            `aria-label` carries the whole phrase.
                        --}}
                        <a href="{{ route($capability['route']) }}"
                           class="ss-btn ss-btn--secondary ss-btn--sm"
                           aria-label="{{ __('Open') }} — {{ __($capability['title']) }}">
                            <span>{{ __('Open') }}</span>
                            <i class="ti ti-arrow-right" aria-hidden="true"></i>
                        </a>
                    </x-ss.card>
                </div>
            @endforeach
        </div>
    @endif
@endsection
