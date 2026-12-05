{{-- PRD-006 — edit a product collection, and place it in a theme slot.

     TWO FORMS AND NOT ONE. The collection and its placements are separate writes on separate
     routes, because placements are per theme: a merchant editing their active theme's home page
     must not silently clear the arrangement they built for a theme they are about to switch back
     to, and one combined submit could not express "leave the other theme alone".

     `@extends('layouts.app')`, not the `<x-app-layout>` slot shape — see create.blade.php. --}}
@extends('layouts.app')

@section('page-title', __('Edit Collection'))

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('product-collection.index') }}">{{ __('Product Collections') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ $collection->name }}</li>
@endsection

@section('content')
    <div class="row">
        <div class="col-xl-8">
            <x-ss.card :title="__('Edit Collection')">
                {{ Form::model($collection, [
                    'route' => ['product-collection.update', $collection->id],
                    'method' => 'PUT',
                ]) }}
                @include('product_collection._form')
                <div class="ss-actionbar mt-3">
                    <a href="{{ route('product-collection.index') }}" class="ss-btn ss-btn--ghost">
                        {{ __('Cancel') }}
                    </a>
                    <button type="submit" class="ss-btn ss-btn--primary">{{ __('Save') }}</button>
                </div>
                {{ Form::close() }}
            </x-ss.card>
        </div>

        <div class="col-xl-4">
            <x-ss.card :title="__('Where it appears')"
                :note="__('Choose the places in a theme where this collection should be shown.')">
                {{-- A SEPARATE POST, and POST rather than GET because it WRITES. Four handlers on
                     these catalogue screens used to write a column from query input on a GET, so an
                     `<img src>` on any page a signed-in merchant visited flipped a row with no
                     token and no click. --}}
                <form method="POST" action="{{ route('product-collection.placements', $collection->id) }}">
                    @csrf

                    <div class="ss-field">
                        {!! Form::label('theme_id', __('Theme'), ['class' => 'ss-label']) !!}
                        {{-- The installed theme folders, from the controller. There is no `themes`
                             TABLE in this product — `stores.theme_id` holds a folder name — so the
                             list is a directory listing with `config('theme.active')` guaranteed to
                             be in it: a store with an empty `theme_id` renders that theme's views. --}}
                        <select name="theme_id" id="theme_id" class="ss-select">
                            @foreach ($themes as $theme)
                                <option value="{{ $theme }}"
                                    @selected($theme === ($collection->placements->first()->theme_id ?? config('theme.active')))>
                                    {{ $theme }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <fieldset class="ss-choicegroup mt-2">
                        <legend class="ss-form-legend">{{ __('Places') }}</legend>
                        @foreach ($slots as $slot => $label)
                            @php
                                $placed = $placements->first(fn ($p) => $p->slot === $slot);
                            @endphp
                            <div class="ss-choice">
                                <label class="ss-checkbox" for="slot-{{ $slot }}">
                                    <input type="checkbox" name="slots[]" value="{{ $slot }}"
                                        id="slot-{{ $slot }}" @checked($placed !== null)>
                                    <span>{{ $label }}</span>
                                </label>
                                <label class="ss-visually-hidden" for="heading-{{ $slot }}">
                                    {{ __('Heading for :place', ['place' => $label]) }}
                                </label>
                                <input type="text" class="ss-input" id="heading-{{ $slot }}"
                                    name="heading[{{ $slot }}]" maxlength="191"
                                    value="{{ $placed->heading ?? '' }}"
                                    placeholder="{{ __('Heading (optional)') }}">
                            </div>
                        @endforeach
                    </fieldset>

                    <div class="ss-actionbar mt-3">
                        <button type="submit" class="ss-btn ss-btn--secondary">{{ __('Save placement') }}</button>
                    </div>
                </form>

                @if ($placements->isNotEmpty())
                    <div class="ss-table-wrap mt-3">
                        <table class="table ss-table mb-0">
                            <caption class="visually-hidden">
                                {{ __('Every place this collection currently appears, across all themes') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Theme') }}</th>
                                    <th scope="col">{{ __('Place') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($placements as $placement)
                                    <tr>
                                        <th scope="row">{{ $placement->theme_id }}</th>
                                        <td>{{ $slots[$placement->slot] ?? $placement->slot }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-ss.card>
        </div>
    </div>
@endsection
