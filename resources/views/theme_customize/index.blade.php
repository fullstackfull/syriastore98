@extends('layouts.app')

@section('page-title', __('Themes'))

@section('breadcrumb')
 <li aria-current="page" class="ss-breadcrumb__item">{{ __('Themes') }}</li>
@endsection

@push('css')
<link rel="stylesheet" href="{{ asset('css/store-syria-theme-editor.css') }}">
@endpush

@section('content')
{{--
    P03-B-02 — THE THEME INDEX, ON THE DESIGN SYSTEM.

    FOUR THINGS WERE WRONG HERE AND ONLY ONE OF THEM WAS A COLOUR.

     1. THE TAB SCAFFOLD WAS DEAD MARKUP. The screen was wrapped in
        `tab-content > tab-pane#theme-setting > tab-content > tab-pane#theme-layout`, four
        elements deep, with `role="tabpanel"` and `aria-labelledby` pointing at tabs that do not
        exist on this page or any other. Measured across all five shell views: `nav-tabs` 0,
        `role="tab"` 0. So a screen reader was told it was inside two tab panels belonging to no
        tablist, and `.fade` was relying on `.show` being hard-coded to keep the content visible.

     2. EVERY CARD WAS WRAPPED IN `<label for="theme-1">` — the SAME id on every card, matching no
        control anywhere on the page, and wrapping two real controls. The host
        `.business-view-card` rules it came from are all keyed on an `input[type="radio"]` sibling
        that this view never renders, so the checkmark affordance and the selected border were
        unreachable by construction.

     3. THE LIVE THEME WAS IDENTIFIABLE ONLY BY ABSENCE — its card differs from the others solely
        in that "Make Active" is not rendered. The one piece of state on the screen was carried by
        a missing control. It is named now, and the ring on `.ss-theme-card--live` is a second,
        non-colour cue.

     4. NO EMPTY STATE. The grid renders a card only `@if (in_array($folder, $addons))` and
        nothing at all otherwise. MEASURED on a fixture whose `addons` table had no rows: a blank
        white bar, `h1` "Themes", HTTP 200, in all four combinations — a screen a capture premise
        keyed on the heading passes.

    AND THE `#theme-search` SCRIPT IS GONE. It filtered `#theme-list .theme-item` on
    `.theme-card-lable`; none of those three selectors has ever existed in this view, and there is
    no search input on the page to drive it.
--}}
<div class="ss-card">
    <div class="ss-card__body">
        @php
            $installedThemes = array_values(array_filter($themes, static fn ($folder) => in_array($folder, $addons)));
        @endphp

        @if (empty($installedThemes))
            <x-ss.empty
                :title="__('No themes available')"
                :body="__('No storefront theme is installed for your plan yet. Contact support if you expected one here.')"
                icon="layout" />
        @else
            <div class="row row-gap-3">
                @foreach ($installedThemes as $folder)
                    @php $isLive = APP_THEME() == $folder; @endphp
                    <div class="col-xxl-3 col-lg-4 col-sm-6 col-12">
                        <div class="ss-theme-card {{ $isLive ? 'ss-theme-card--live' : '' }}">
                            <span class="ss-theme-card__media">
                                <img src="{{ asset('themes/'.$folder.'/theme_img/img_1.png') }}"
                                     alt="{{ __(':theme storefront preview', ['theme' => ucfirst($folder)]) }}"
                                     loading="lazy">
                            </span>

                            <div class="ss-theme-card__body">
                                <div class="ss-theme-card__text">
                                    <h2 class="ss-theme-card__name">{{ ucfirst($folder) }}</h2>
                                    @if ($isLive)
                                        <span class="ss-badge ss-badge--success">{{ __('Live on your storefront') }}</span>
                                    @endif
                                </div>

                                <div class="ss-theme-card__actions">
                                    {{-- GAP-098. The host primary fill measured 2.58:1 in dark. NOT in the 16-cell capture's
                                         findings for /theme-customize, and the reason is worth recording:
                                         the index renders one card PER INSTALLED THEME and this control sits
                                         inside the ACTIVE theme's card only, which the fixture's single
                                         active theme reduces to one element the capture did reach -- it was
                                         counted under `button.btn.btn-primary` on the editor screens. The
                                         conversion is the same either way. --}}
                                    <a class="ss-btn ss-btn--primary ss-btn--sm" href="{{ route('theme.pages',$folder) }}">
                                        {{ __('Customize') }}<span class="ss-visually-hidden"> {{ ucfirst($folder) }}</span>
                                    </a>

                                    @if (! $isLive)
                                        {!! Form::open(['method' => 'POST', 'route' => ['theme-preview.make-active'], 'class' => 'd-inline']) !!}
                                            @csrf
                                            <input type="hidden" name="theme_id" value="{{ $folder }}">
                                            <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">
                                                {{ __('Make Active') }}<span class="ss-visually-hidden"> {{ ucfirst($folder) }}</span>
                                            </button>
                                        {!! Form::close() !!}
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</div>
@endsection
