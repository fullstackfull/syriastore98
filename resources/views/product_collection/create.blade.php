{{-- PRD-006 — create a product collection.

     `@extends('layouts.app')` AND `@section('content')`, NOT the `<x-app-layout>` slot shape.
     Measured 2026-11-10: `layouts/app.blade.php` is the WorkDo layout and contains ZERO `$slot`
     references, so a view in the slot shape renders perfect chrome, HTTP 200 and an EMPTY content
     area in all four language/theme combinations. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails
     on it, because the failure is otherwise invisible. --}}
@extends('layouts.app')

@section('page-title', __('Add Collection'))

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('product-collection.index') }}">{{ __('Product Collections') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Add Collection') }}</li>
@endsection

@section('content')
    <div class="row">
        <div class="col-xl-12">
            <x-ss.card :title="__('Add Collection')">
                {{ Form::open(['route' => 'product-collection.store', 'method' => 'post']) }}
                @include('product_collection._form', ['collection' => null])
                <div class="ss-actionbar mt-3">
                    <a href="{{ route('product-collection.index') }}" class="ss-btn ss-btn--ghost">
                        {{ __('Cancel') }}
                    </a>
                    <button type="submit" class="ss-btn ss-btn--primary">{{ __('Save') }}</button>
                </div>
                {{ Form::close() }}
            </x-ss.card>
        </div>
    </div>
@endsection
