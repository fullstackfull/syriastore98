@extends('layouts.app')

@section('page-title', __('Theme Customize'))

@section('breadcrumb')
<li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('theme.index') }}">{{ __('Themes') }}</a></li>
<li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('theme.pages', $theme) }}">{{ __('Pages') }}</a></li>
<li aria-current="page" class="ss-breadcrumb__item">{{ __('Customize') }}</li>
@endsection

@push('css')
{{-- P03-B-02. THE RULES THAT USED TO BE A `<style>` BLOCK HERE now live in
     `public/css/store-syria-theme-editor.css`, additive over the design system and token-only.

     A `<style>` pushed from a view is the thing the design system exists instead of: it is
     re-sent on every render, cannot be cached, and is invisible to the token audit that would
     otherwise have caught the four light-only literals GAP-098 found in it. The rules themselves
     are unchanged in substance -- the icon picker's dropdown and hover surface, the upload
     thumbnail's border and the repeater item's border -- and the behaviour-hook class names they
     select on are deliberately kept, because `customize-script.blade.php` and `repeater.js` bind
     to exactly those names. --}}
<link rel="stylesheet" href="{{ asset('css/store-syria-theme-editor.css') }}">
@endpush

@section('content')
{{--
    P03-B-02 — THE SECTION EDITOR, ON THE DESIGN SYSTEM.

    THIS VIEW WAS 301 OF THE SHELL'S 544 CLASS TOKENS and 34 of its distinct host component
    classes (`PHASE-03-THEME-EDITOR-SHELL-DISPOSITION.md` §3). It is not a hand-written page: the
    `@switch` below renders 23 field types GENERATED from each theme's own JSON, so every control
    here is the control three themes' settings are drawn with.

    THE TWO NAVIGATION RAILS were `nav nav-pills flex-column` with `.active` on the current link.
    `.active` is a CLASS and tells assistive technology nothing, so the current page was carried by
    colour alone — and the host's filled pill is the same shape that measured 2.59:1 on the stock
    report, which is the only reason `.ss-tabrail` exists. `.ss-navlist` paints `aria-current`
    instead, so the state the stylesheet shows and the state a screen reader announces are one fact.

    THE `switch` FIELD RENDERED THE SECTION TITLE AS AN `<h4>` INSIDE EVERY FIELD, so a section
    with three switches printed its own name three times, and the two radios shared one group with
    no legend at all — announced as two unrelated radios called "On" and "Off". They are a
    `<fieldset>` with the FIELD's label as the legend now.

    AND BOTH RADIOS CARRIED `class` TWICE (`class="m-0" … class="custom-control-input"`). A
    duplicate attribute is ignored by every parser, so `custom-control-input` never applied to
    either — which is also why nothing changed when it went.
--}}
<div class="ss-card">
    <div class="ss-card__header">
        <div class="ss-page-header__text">
            <h2 class="ss-card__title">{{ ucfirst($theme) }}</h2>
            <p class="ss-page-header__subtitle">{{ __('Organize and adjust all settings about') }} {{ $theme }}.</p>
        </div>
    </div>
    <div class="ss-card__body">
        <div class="row row-gap-3">
            <div class="col-xxl-2 col-sm-6 col-12">
                <div class="ss-card">
                    <div class="ss-card__header">
                        <h3 class="ss-card__title">{{ __('Jump To Page') }}</h3>
                    </div>
                    <div class="ss-card__body">
                        <ul class="ss-navlist" aria-label="{{ __('Jump To Page') }}">
                            @foreach ($page_json as $page)
                            <li><a href="{{ route('theme.customize', [$theme, $page['slug']]) }}"
                                    class="ss-navlist__link"
                                    @if ($page['slug'] == $slug) aria-current="page" @endif>{{ __($page['title']) }}</a>
                            </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            </div>
            <div class="col-xxl-2 col-sm-6 col-12">
                <div class="ss-card">
                    <div class="ss-card__header">
                        <h3 class="ss-card__title">{{ __('Jump To Settings') }}</h3>
                    </div>
                    <div class="ss-card__body">
                        <ul class="ss-navlist" aria-label="{{ __('Jump To Settings') }}">
                            @if (isset($theme_json['slug']) && $slug == $theme_json['slug'])
                            @foreach ($theme_json['sections'] as $json_setting)
                            <li><a
                                    href="{{ route('theme.customize', [$theme, $theme_json['slug'], $json_setting['slug']]) }}"
                                    class="ss-navlist__link"
                                    @if ($json_setting['slug'] == $sub_slug) aria-current="page" @endif>{{ __($json_setting['title']) }}</a>
                            </li>
                            @endforeach
                            @endif
                        </ul>
                    </div>
                </div>
            </div>
            <div class="col-xxl-8 col-12">
                {{-- PHASE 03 M4-7. Draft state, preview, publish, history and rollback. --}}
                @includeWhen(isset($liveVersion) || isset($latestDraft), 'theme_customize._version-panel')
                @if (isset($theme_json['slug']) && $theme_json['slug'] == $slug)
                {!! Form::open(['route' => ['theme.customize.update', $theme], 'enctype' => 'multipart/form-data', 'id'
                => 'setting-form']) !!}
                @csrf
                <div class="ss-card" id="settings-card">
                    <div class="ss-card__header">
                        <div class="ss-page-header__text">
                            <h3 class="ss-card__title">{{ __($theme_json['title']) }} {{ __('Settings') }}</h3>
                            <p class="ss-page-header__subtitle">{{ __($theme_json['detail']) }}</p>
                        </div>
                    </div>
                    {{-- ONE `Save`, NOT TWO. The header and the footer each carried a submit with
                         the identical label, posting the identical form: a screen-reader user
                         heard "Save, button" twice with nothing to tell them apart, and a sighted
                         one had to decide whether the two did different things. The footer keeps
                         it, beside `Back`, which is where every converted settings panel in this
                         admin puts it. --}}
                    <div class="ss-card__body">
                        <div class="ss-stack">
                            @foreach ($theme_json['sections'] as $json_setting)
                            @if ($json_setting['slug'] == $sub_slug)
                            @foreach ($json_setting['settings'] as $key => $fields)
                            <div>
                                @switch($fields['type'])
                                @case('switch')
                                @php
                                    $switchKey = $json_setting['key'] . '_' . $fields['key'];

                                    /*
                                     * THE LEGEND IS THE SECTION'S NAME WHEN THE FIELD'S OWN LABEL SAYS
                                     * NOTHING. Measured across stylique's 91 switch fields: 83 are
                                     * labelled exactly "On/Off", which is the answer rather than the
                                     * question, and 8 carry a real name ("Wishlist On/Off",
                                     * "Account Details On/Off"). So a legend taken from the field label
                                     * would read "On/Off" on 91% of them, and one taken from the section
                                     * title would print that title three times in a section with three
                                     * switches. The test is on the RAW JSON value, which is theme data in
                                     * English and not a translated string.
                                     */
                                    $switchLabel = (($fields['label'] ?? '') === '' || ($fields['label'] ?? '') === 'On/Off')
                                        ? $json_setting['title']
                                        : $fields['label'];
                                @endphp
                                <fieldset class="ss-choicegroup">
                                    <legend class="ss-choicegroup__legend">{{ __($switchLabel) }}</legend>
                                    <div class="ss-row">
                                        <div class="ss-choice">
                                            <input class="ss-choice__input" type="radio"
                                                id="{{ $switchKey }}"
                                                name="{{ $switchKey }}"
                                                value="1"
                                                @if(isset($settings[$switchKey]) && $settings[$switchKey] == '1')
                                                {{ 'checked' }} @elseif ($fields['value']=='1' ) {{ 'checked' }} @endif>
                                            <label class="ss-choice__label" for="{{ $switchKey }}">{{ __('On') }}</label>
                                        </div>
                                        <div class="ss-choice">
                                            <input class="ss-choice__input" type="radio"
                                                id="{{ $switchKey }}2"
                                                name="{{ $switchKey }}"
                                                value="0"
                                                {{ isset($settings[$switchKey]) && $settings[$switchKey] == '0' ? 'checked' : '' }}>
                                            <label class="ss-choice__label" for="{{ $switchKey }}2">{{ __('Off') }}</label>
                                        </div>
                                    </div>
                                </fieldset>
                            @break

                            @case('textarea')
                            <div class="ss-field">
                                {!! Form::label($json_setting['key'] . '_' . $fields['key'], __($fields['label']), [
                                'class' => 'ss-label',
                                ]) !!}
                                {!! Form::textarea( $json_setting['key'] . '_' . $fields['key'],
                                isset($settings[$json_setting['key'] . '_' . $fields['key']]) ?
                                $settings[$json_setting['key'] . '_' . $fields['key']] : $fields['value'], [ 'id' =>
                                $json_setting['key'] . '_' . $fields['key'], 'class' => 'ss-textarea summernote-simple',
                                'rows' => $fields['rows'] ? $fields['rows'] : 5, 'placeholder' =>
                                $fields['placeholder'], ], ) !!}
                            </div>
                            @break

                            @case('text')
                            <div class="ss-field">
                                {!! Form::label($json_setting['key'] . '_' . $fields['key'], __($fields['label']), [
                                'class' => 'ss-label',
                                ]) !!}
                                {!! Form::text(
                                $json_setting['key'] . '_' . $fields['key'],
                                isset($settings[$json_setting['key'] . '_' . $fields['key']])
                                ? $settings[$json_setting['key'] . '_' . $fields['key']]
                                : $fields['value'],
                                [
                                'id' => $json_setting['key'] . '_' . $fields['key'],
                                'class' => 'ss-input',
                                'placeholder' => $fields['placeholder'] ?? __('Enter here...'),
                                ],
                                ) !!}
                            </div>
                            @break

                            @case('image')
                            @php $imageKey = $json_setting['key'] . '_' . $fields['key']; @endphp
                            <div class="ss-field">
                                {{-- THE UPLOAD TRIGGER WAS A BARE `<div class="bg-primary">` INSIDE A LABEL,
                                     so the thing that looked like a button was a block of text on a brand
                                     fill with no role, no focus ring and no keyboard affordance of its own;
                                     the only focusable element was the raw file input beside it. The label
                                     still wraps the input -- which is what keeps the native picker and its
                                     announcement -- but it is painted as a control and takes the focus ring
                                     through `:focus-within`.

                                     The preview `<img>` carries `alt=""` and `aria-hidden`: it duplicates the
                                     field's own label and the file name below it, and an image whose only
                                     description is the label beside it is noise in the accessibility tree.
                                     Same decision as `brand_setting.blade.php`'s three previews. --}}
                                <label class="ss-label" for="{{ $imageKey }}">{{ __($fields['label']) }}</label>
                                <div class="choose-files ss-filepick">
                                    <img src="{{ isset($settings[$imageKey])
                                    ? get_file($settings[$imageKey])
                                    : get_file($fields['value']) }}" width="100" height="100" alt="" aria-hidden="true">
                                    {{-- A `<label>`, NOT A `<span>`, AND THAT IS THE WHOLE CONTROL. The input is
                                         visually hidden, so the only thing a person can click is this; a `<span>`
                                         would be a piece of text that looks like a button and activates nothing.
                                         Two labels point at one input on purpose: the accessible name becomes the
                                         field's own name followed by the action ("Logo Choose file here"), which
                                         is better than either alone. --}}
                                    {{-- The input is FIRST, which is a focus decision rather than a layout
                                         one: it is clipped to a pixel, so DOM order changes nothing on
                                         screen, and it lets the stylesheet draw the focus ring on the label
                                         with `.ss-filepick__input:focus-visible + .ss-filepick__trigger`.
                                         A sibling combinator cannot reach backwards, and without it a
                                         keyboard user's focus would land on something with no visible
                                         indicator at all. --}}
                                    <input type="file" class="ss-filepick__input file"
                                        name="{{ $json_setting['key'] }}_{{ $fields['key'] }}"
                                        id="{{ $imageKey }}"
                                        data-filename="{{ $settings[$imageKey] ?? '' }}">
                                    <label class="ss-filepick__trigger" for="{{ $imageKey }}">
                                        <i class="ti ti-upload" aria-hidden="true"></i>{{ __('Choose file here') }}
                                    </label>
                                </div>
                                <input type="hidden" name="slug" value="{{ $json_setting['key'] }}">
                            </div>
                            @break

                            @case('menu')
                            @php
                            $menus = getWebNavMenu();
                            @endphp
                            <div class="ss-field">
                                <label for="{{ $json_setting['key'] . '_' . $fields['key'] }}"
                                    class="ss-label">{{ __($fields['label']) }}</label>
                                <select id="{{ $json_setting['key'] . '_' . $fields['key'] }}" class="ss-select"
                                    name="{{ $json_setting['key'] . '_' . $fields['key'] }}">
                                    @foreach ($menus as $menu)
                                    <option value="{{ $menu->id }}" @if (isset($settings[$json_setting['key'] . '_' .
                                        $fields['key']]) && $settings[$json_setting['key'] . '_' .
                                        $fields['key']]==$menu->id) {{ 'selected' }} @endif>
                                        {{ $menu->name }}
                                    </option>
                                    @endforeach
                                </select>
                            </div>
                            @break

                            @case('icon')
                            @php $iconKey = $json_setting['key'] . '_' . $fields['key']; @endphp
                            <div class="ss-stack">
                                {{-- TWO DEFECTS IN ONE CONTROL, AND THE SECOND IS WHY THE FIRST NEVER SHOWED.

                                     THE TRIGGER WAS A DEAD CONTROL. `icp icp-dd` with
                                     `data-bs-toggle="dropdown"` is bootstrap-iconpicker's trigger, and
                                     MEASURED REPO-WIDE: the string `iconpicker` appears in no JavaScript, no
                                     stylesheet and no other view in this repository, and `icp-dd` appeared in
                                     this file alone. The plugin is not installed, so the button opened an
                                     empty `<div class="dropdown-menu"></div>` through Bootstrap's own
                                     dropdown handler -- a control that does nothing, which is exactly what
                                     the version panel's rule forbids. It is a non-interactive PREVIEW now,
                                     and the hidden input that actually carries the value is untouched.

                                     AND TWO CONTROLS SHARED ONE `id`: the trigger and the title text field
                                     were both built from `$iconKey`, so the label pointed at whichever the
                                     browser found first. The text field owns that id now. --}}
                                <div class="ss-field">
                                    {!! Form::label($iconKey . '_title', __($fields['label']), ['class' => 'ss-label']) !!}
                                    <div class="ss-input-group">
                                        {!! Form::hidden(
                                        $iconKey,
                                        isset($settings[$iconKey]) ? $settings[$iconKey] : $fields['class'],
                                        ['id' => ''],
                                        ) !!}
                                        {!! Form::text(
                                        $iconKey . '_title',
                                        isset($settings[$iconKey . '_title'])
                                        ? $settings[$iconKey . '_title']
                                        : $fields['value'],
                                        [
                                        'id' => $iconKey . '_title',
                                        'class' => 'ss-input',
                                        'placeholder' => $fields['placeholder'] ?? __('Enter here...'),
                                        ],
                                        ) !!}
                                        <span class="ss-input-group__suffix">
                                            <i aria-hidden="true"
                                               class="{{ isset($settings[$iconKey]) ? $settings[$iconKey] : $fields['class'] }}"></i>
                                            <span class="ss-visually-hidden">{{ __('Current icon') }}</span>
                                        </span>
                                    </div>
                                </div>
                                @if (isset($fields['text']))
                                <div class="ss-field">
                                    {!! Form::label($iconKey . '_text',
                                    __($fields['label']) . ' ' . __('Text'), ['class' => 'ss-label']) !!}
                                    {!! Form::text(
                                    $iconKey . '_text',
                                    isset($settings[$iconKey . '_text'])
                                    ? $settings[$iconKey . '_text']
                                    : $fields['text'],
                                    ['id' => $iconKey . '_text', 'class' => 'ss-input'],
                                    ) !!}
                                </div>
                                @endif
                            </div>
                            @break

                            @case('brand_carousel')
                            <div class="repeater1">
                                <div data-repeater-list="{{ $json_setting['key'] . '_' . $fields['key'] }}">
                                    <div data-repeater-item>
                                        <div class="row align-items-center">
                                            <div class="col-10">
                                                <div class="ss-field">
                                                    <div class="choose-files ss-filepick">
                                                        <label class="ss-filepick__trigger">
                                                            <i class="ti ti-upload" aria-hidden="true"></i>{{ __('Choose file here') }}
                                                            <input type="file" class="ss-filepick__input file" name="image"
                                                                data-filename="image">
                                                        </label>
                                                        <img src="" width="100" height="100" alt="" aria-hidden="true">

                                                        <input type="hidden" name="image" class="selected-files">
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-2 text-center">
                                                {{-- NAMELESS BEFORE. An `<i>` glyph contributes no accessible
                                                     name, and there was no aria-label, no title and no hidden
                                                     text -- so all three delete controls on this screen were
                                                     announced as "button" and nothing else. And this one was
                                                     an `<a href="#">`: a link that performs an action, which
                                                     also moves the page to the top on activation. --}}
                                                <button type="button" class="ss-btn ss-btn--danger-quiet ss-btn--sm ss-btn--icon"
                                                        data-repeater-delete>
                                                    <i class="ti ti-trash" aria-hidden="true"></i>
                                                    <span class="ss-visually-hidden">{{ __('Remove this item') }}</span>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="ss-repeater__add">
                                    <p id="repeaters-data" data-json='{!! isset($settings[$json_setting['key'] . '_' .
                                        $fields['key']]) ? $settings[$json_setting['key'] . '_' . $fields['key']] : ""
                                        !!}' class="d-none">

                                    </p>
                                    <button type="button" class="ss-btn ss-btn--secondary"
                                        data-repeater-create>
                                        <i class="ti ti-plus" aria-hidden="true"></i>
                                        <span>{{ __('Add More') }}</span>
                                    </button>
                                </div>
                            </div>
                            @break

                            @case('slider')
                            @php
                                if(in_array('menu', $fields['fields'])) {
                                    $menus = getWebNavMenu();
                                }
                            @endphp

                            <div class="repeater-slider">
                                <div data-repeater-list="{{ $json_setting['key'] . '_' . $fields['key'] }}">
                                    <div data-repeater-item>
                                        <div class="d-flex gap-3 flex-wrap flex-sm-nowrap justify-content-between align-items-center">
                                            @if(in_array('image', $fields['fields']))
                                            <div class="ss-field w-100">
                                                <div class="choose-files ss-filepick">
                                                    <label class="ss-filepick__trigger">
                                                        <i class="ti ti-upload" aria-hidden="true"></i>{{ __('Choose file here') }}
                                                        <input type="file" class="ss-filepick__input file" name="image"
                                                            data-filename="image">
                                                    </label>
                                                    <img src="" width="100" height="100" alt="" aria-hidden="true">
                                                    <input type="hidden" name="image" class="selected-files">
                                                </div>
                                            </div>
                                            @endif
                                            @if(in_array('background_image', $fields['fields']))
                                            <div class="ss-field w-100">
                                                <div class="choose-files ss-filepick">
                                                    <label class="ss-filepick__trigger">
                                                        <i class="ti ti-upload" aria-hidden="true"></i>{{ __('Choose file here') }}
                                                        <input type="file" class="ss-filepick__input file" name="background_image"
                                                            data-filename="background_image">
                                                    </label>
                                                    <img src="" width="100" height="100" alt="" aria-hidden="true">
                                                    <input type="hidden" name="background_image" class="selected-files">
                                                </div>
                                            </div>
                                            @endif
                                            @if(in_array('title', $fields['fields']) || in_array('small_text',
                                            $fields['fields']) || in_array('big_text', $fields['fields'])
                                            || in_array('content', $fields['fields']) || in_array('button_text',
                                            $fields['fields']) || in_array('button_link', $fields['fields'])
                                            || in_array('menu', $fields['fields']) || in_array('link', $fields['fields']))
                                            <div class="ss-stack ss-grow">
                                                @if(in_array('title', $fields['fields']))
                                                <div class="ss-field">
                                                    {!! Form::label('form-repeater-1-1', __('Title'),
                                                    ['class' => 'ss-label']) !!}
                                                    {!! Form::text('title', null, [
                                                    'id' => 'form-repeater-1-1',
                                                    'class' => 'ss-input',
                                                    'placeholder' => __('Enter here...'),
                                                    ]) !!}
                                                </div>
                                                @endif
                                                @if(in_array('small_text', $fields['fields']))
                                                <div class="ss-field">
                                                    {!! Form::label('form-repeater-1-1', __('Small Text'),
                                                    ['class' => 'ss-label']) !!}
                                                    {!! Form::text('small_text', null, [
                                                    'id' => 'form-repeater-1-1',
                                                    'class' => 'ss-input',
                                                    'placeholder' => __('Enter here...'),
                                                    ]) !!}
                                                </div>
                                                @endif
                                                @if(in_array('big_text', $fields['fields']))
                                                <div class="ss-field">
                                                    {!! Form::label('form-repeater-1-2', __('Big Text'),
                                                    ['class' => 'ss-label']) !!}
                                                    {!! Form::text('big_text', null, [
                                                    'id' => 'form-repeater-1-2',
                                                    'class' => 'ss-input',
                                                    'placeholder' => __('Enter here...'),
                                                    ]) !!}
                                                </div>
                                                @endif
                                                @if(in_array('content', $fields['fields']))
                                                <div class="ss-field">
                                                    {!! Form::label('form-repeater-1-6', __('Content'),
                                                    ['class' => 'ss-label']) !!}
                                                    {!! Form::textarea('content', null, [
                                                    'id' => 'form-repeater-1-2',
                                                    'class' => 'ss-textarea',
                                                    'rows' => '3',
                                                    'placeholder' => __('Enter here...'),
                                                    ]) !!}
                                                </div>
                                                @endif
                                                @if(in_array('button_text', $fields['fields']))
                                                <div class="ss-field">
                                                    {!! Form::label('form-repeater-1-3', __('Button text'),
                                                    ['class' => 'ss-label']) !!}
                                                    {!! Form::text('button_text', null, [
                                                    'id' => 'form-repeater-1-3',
                                                    'class' => 'ss-input',
                                                    'placeholder' => __('Enter here...'),
                                                    ]) !!}
                                                </div>
                                                @endif
                                                @if(in_array('button_link', $fields['fields']))
                                                <div class="ss-field">
                                                    {!! Form::label('form-repeater-1-4', __('Button Link'), ['class' => 'ss-label']) !!}
                                                    {{-- The wrapper was `<div class="link-type-container"
                                                         id="staticLinkContainer">`. Measured: neither the class
                                                         nor the id is read by any script or stylesheet in this
                                                         repository, and the div wrapped one select. --}}
                                                    <select name="button_link" class="ss-select" id="form-repeater-1-4">
                                                        @foreach(getPredefinedLinks() as $link)
                                                            <option value="{{ $link['url'] }}">{{ $link['label'] }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                @endif
                                                @if(in_array('menu', $fields['fields']))
                                                <div class="ss-field">
                                                    <label for="form-repeater-1-5"
                                                        class="ss-label">{{ __('Menu') }}</label>
                                                    <select id="form-repeater-1-5" class="ss-select" name="menu">
                                                        @foreach ($menus as $menu)
                                                        <option value="{{ $menu->id }}">
                                                            {{ $menu->name }}
                                                        </option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                @endif
                                                @if(in_array('link', $fields['fields']))
                                                <div class="ss-field">
                                                    {!! Form::label('form-repeater-1-6', __('Link'),
                                                    ['class' => 'ss-label']) !!}
                                                    {!! Form::text('link', null, [
                                                    'id' => 'form-repeater-1-6',
                                                    'class' => 'ss-input',
                                                    'placeholder' => __('Enter here...'),
                                                    ]) !!}
                                                </div>
                                                @endif
                                                @if(in_array('icon', $fields['fields']))
                                                <div class="ss-field position-relative">
                                                    {{-- THE PICKER TRIGGER WAS A `<span>` WITH `style="cursor:pointer"`,
                                                         which is a click target and nothing else: not focusable, not
                                                         in the tab order, not announced as a control, and with no
                                                         name. `customize-script.blade.php` binds to the CLASS, so a
                                                         real `<button>` carrying the same class keeps the behaviour
                                                         and gains the keyboard path and the name. --}}
                                                    <label class="ss-label icon-field-label">{{ __('Icon') }}</label>
                                                    <div class="ss-input-group">
                                                        {!! Form::text('icon', null, [
                                                        'class' => 'ss-input icon-input',
                                                        'placeholder' => __('Choose icon...'),
                                                        ]) !!}
                                                        <button type="button" class="ss-btn ss-btn--secondary ss-btn--icon icon-picker-button">
                                                            <i class="ti ti-apps" aria-hidden="true"></i>
                                                            <span class="ss-visually-hidden">{{ __('Choose icon...') }}</span>
                                                        </button>
                                                    </div>
                                                    <div class="icon-preview ss-icon-preview">
                                                        <i class=""></i>
                                                    </div>
                                                </div>
                                                @endif
                                                
                                                @if(in_array('summernote', $fields['fields']))
                                                    <div class="ss-field">
                                                        {!! Form::label('form-repeater-1-7', __('Content'),
                                                        ['class' => 'ss-label']) !!}
                                                        {!! Form::textarea('summernote', null, [
                                                            'id' => 'form-repeater-1-7',
                                                            'class' => 'ss-textarea summernote-simple',
                                                            'placeholder' => __('Enter here...'),
                                                        ]) !!}
                                                    </div>
                                                @endif
                                            </div>
                                            @endif
                                            <div>
                                                <button type="button" class="ss-btn ss-btn--danger-quiet ss-btn--sm ss-btn--icon"
                                                        data-repeater-delete>
                                                    <i class="ti ti-trash" aria-hidden="true"></i>
                                                    <span class="ss-visually-hidden">{{ __('Remove this item') }}</span>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="ss-repeater__add">
                                    <p id="repeaters-data"
                                        data-json='{!! $settings[$json_setting["key"] . "_" . $fields["key"]] ?? "" !!}'
                                        class="d-none">
                                    </p>
                                    <button type="button" class="ss-btn ss-btn--secondary" data-repeater-create>
                                        <i class="ti ti-plus" aria-hidden="true"></i>
                                        <span>{{ __('Add More') }}</span>
                                    </button>
                                </div>
                            </div>
                            @break

                            @case('select_category')
                            <div class="ss-field">
                                {!! Form::label($json_setting['key'] . '_' . $fields['key'], __($fields['label']), [
                                'class' => 'ss-label',
                                ]) !!}
                                @php $is_multiple = ($fields['multiple']) ? '[]' : ''; @endphp
                                {!! Form::select(
                                $json_setting['key'] . '_' . $fields['key'] . $is_multiple,
                                $categories,
                                isset($settings[$json_setting['key'] . '_' . $fields['key']])
                                ? explode(',', $settings[$json_setting['key'] . '_' . $fields['key']])
                                : [],
                                [
                                'class' => 'ss-select select2',
                                'id' => $json_setting['key'] . '_' . $fields['key'],
                                'multiple' => $fields['multiple'],
                                'data-placeholder' => __('Select an option'),
                                ],
                                ) !!}
                                @if ($fields['multiple'])
                                <p class="ss-field__hint">{{ __('Leave blank for show all active categories.') }}</p>
                                @endif
                            </div>
                            @break

                            @case('meta_keywords')
                            <div class="ss-field">
                                {!! Form::label($json_setting['key'] . '_' . $fields['key'], __($fields['label']), [
                                'class' => 'ss-label',
                                ]) !!}
                                @php $is_multiple = ($fields['multiple']) ? '[]' : ''; @endphp
                                {!! Form::select(
                                $json_setting['key'] . '_' . $fields['key'] . $is_multiple,
                                $map_area_meta_keywords,
                                array_keys($map_area_meta_keywords),
                                [
                                'class' => 'ss-select select2',
                                'data-tags' => 'true',
                                'id' => $json_setting['key'] . '_' . $fields['key'],
                                'multiple' => $fields['multiple'],
                                'data-placeholder' => __('Select an option'),
                                ],
                                ) !!}
                            </div>
                            @break
                            @case('date')
                            <div class="ss-field">
                                {!! Form::label($json_setting['key'] . '_' . $fields['key'], __($fields['label']), [
                                    'class' => 'ss-label',
                                ]) !!}

                                {!! Form::date(
                                    $json_setting['key'] . '_' . $fields['key'],
                                    isset($settings[$json_setting['key'] . '_' . $fields['key']])
                                        ? \Carbon\Carbon::createFromTimestampMs($settings[$json_setting['key'] . '_' . $fields['key']])
                                            ->format(
                                                \App\Models\Utility::dateFormat('date_format')
                                            )  
                                        : null,
                                    {{-- `date-input` went with the conversion: MEASURED REPO-WIDE, the only
                                         `.date-input` rules in this repository are inside three vendored
                                         Marketing EMAIL-TEMPLATE stylesheets, and no JavaScript anywhere
                                         selects it. This is `<input type="date">`, which needs no
                                         initialiser. --}}
                                    ['class' => 'ss-input', 'placeholder' => __('Select Date')]
                                ) !!}
                            </div>
                            @break

                            @case('announce_title')
                            <div class="repeater">
                                <div data-repeater-list="{{ $json_setting['key'] . '_' . $fields['key'] }}">
                                    <div data-repeater-item>
                                        <div class="row align-items-center">
                                            <div class="col-10">

                                                <div class="row">
                                                    <div class="col-6">
                                                        <div class="ss-field">
                                                            {!! Form::label('form-repeater-1-1', __('Title'), ['class'
                                                            => 'ss-label']) !!}
                                                            {!! Form::text('title', null, [
                                                            'id' => 'form-repeater-1-1',
                                                            'class' => 'ss-input',
                                                            'placeholder' => __('Enter Text'),
                                                            ]) !!}
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-2 text-center">
                                                <button type="button" class="ss-btn ss-btn--danger-quiet ss-btn--sm ss-btn--icon"
                                                        data-repeater-delete>
                                                    <i class="ti ti-trash" aria-hidden="true"></i>
                                                    <span class="ss-visually-hidden">{{ __('Remove this item') }}</span>
                                                </button>
                                            </div>
                                        </div>
                                        <hr>
                                    </div>
                                </div>
                                <div class="ss-repeater__add">
                                    <p id="repeater-data" data-json='{!! isset($settings[$json_setting['key'] . '_' .
                                        $fields['key']]) ? $settings[$json_setting['key'] . '_' . $fields['key']] : ""
                                        !!}' class="d-none"> {!! isset($settings['announce_bar_repeater']) ?
                                        $settings['announce_bar_repeater'] : '' !!} </p>
                                    <button type="button" class="ss-btn ss-btn--secondary"
                                        data-repeater-create>
                                        <i class="ti ti-plus" aria-hidden="true"></i>
                                        <span>{{ __('Add More') }}</span>
                                    </button>
                                </div>
                            </div>
                            @break

                            @default
                            @endswitch
                            @endforeach
                            @endif
                            @endforeach
                        </div>
                    </div>
                    <div class="ss-card__footer ss-card__footer--between">
                        <a href="{{ route('theme.pages', $theme) }}" class="ss-btn ss-btn--secondary">{{ __('Back') }}</a>
                        {{-- GAP-098: same conversion. `Form::button` renders the class verbatim. --}}
                        {!! Form::button(__('Save'), ['type' => 'submit', 'class' => 'ss-btn ss-btn--primary']) !!}
                    </div>
                </div>
                {!! Form::close() !!}
                @endif
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
    @include('theme_customize.customize-script')
@endpush