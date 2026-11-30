@extends('layouts.app')

@section('page-title', __('Theme Customize'))

@section('breadcrumb')
<li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('theme.index') }}">{{ __('Themes') }}</a></li>
 <li aria-current="page" class="ss-breadcrumb__item">{{ __('Pages') }}</li>
@endsection

@push('css')
<link rel="stylesheet" href="{{ asset('css/store-syria-theme-editor.css') }}">
@endpush

@section('content')
{{--
    P03-B-02 — THE PAGE LIST, ON THE DESIGN SYSTEM.

    THE DROPDOWN HELD EXACTLY ONE ITEM. Every one of the 25 cards carried a `btn-group` with a
    `dropdown-toggle` labelled "Change Setting" whose menu contained a single "Edit" link to
    `theme.customize`. So reaching a page's settings took two interactions and a menu, and the
    menu's own label said something different from the one thing inside it. A direct link is one
    interaction, is reachable by keyboard without opening anything, and loses nothing.

    AND THE 30-LINE INLINE SVG WAS IDENTICAL ON ALL 25 CARDS — the same decorative glyph in a
    `bg-primary` circle, repeated 25 times in the markup of every render, carrying no information
    at all. It is removed rather than tokenised: a decoration that is constant across every row
    cannot distinguish rows, and 25 copies of it is most of this view's weight.

    THE TITLES ARE `<h3>`, NOT `<h2>`. The page's own `<h1>` is in the layout and the theme name
    below is the section heading, so 25 sibling `<h2>`s under it skipped no level but flattened
    the outline: every page card read as a peer of "Stylique" rather than as something inside it.
--}}
<div class="ss-card">
    <div class="ss-card__header">
        <div class="ss-page-header__text">
            <h2 class="ss-card__title">{{ ucfirst($theme) }}</h2>
            <p class="ss-page-header__subtitle">{{ __('Organize and adjust all settings about') }} {{ $theme }}.</p>
        </div>
        <div class="ss-row">
            @stack('customizerBtn')
        </div>
    </div>

    <div class="ss-card__body">
        @if (empty($page_json))
            <x-ss.empty
                :title="__('No editable pages')"
                :body="__('This theme declares no page settings, so there is nothing to customize here.')"
                icon="file-off" />
        @else
            <div class="row row-gap-3">
                @foreach ($page_json as $page)
                    <div class="col-xxl-4 col-sm-6 col-12">
                        <div class="ss-card h-100">
                            <div class="ss-card__body">
                                <h3 class="ss-card__title">{{ __($page['title']) }}</h3>
                                <p class="ss-section__note">{{ __($page['detail']) }}</p>
                            </div>
                            <div class="ss-card__footer ss-card__footer--end">
                                <a href="{{ route('theme.customize', [$theme, $page['slug']]) }}"
                                   class="ss-btn ss-btn--secondary ss-btn--sm">
                                    {{ __('Edit') }}<span class="ss-visually-hidden"> {{ __($page['title']) }}</span>
                                </a>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</div>
@endsection
