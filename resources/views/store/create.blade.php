@extends('layouts.app')

@section('page-title')
    {{ __('Store Create') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Add') }}</li>
@endsection

@section('content')
    {!! Form::open(['route' => 'stores.store', 'method' => 'post', 'enctype' => 'multipart/form-data', 'autocomplete' => 'off']) !!}

    @if (auth()->user()->type == 'super admin' && !empty($setting['chatgpt_key']))
        <div class="d-flex justify-content-end">
            <a href="#" class="ss-btn ss-btn--secondary ss-btn--sm me-2 ai-btn" data-size="lg" data-ss-panel-open="ai-generate"
                data-ss-panel-url="{{ route('generate', ['store']) }}" data-bs-toggle="tooltip" data-bs-placement="top"
                title="{{ __('Generate') }}" data-title="{{ __('Generate Content With AI') }}">
                <i class="ti ti-wand"></i> {{ __('Generate with AI') }}
            </a>
        </div>
    @endif

    @if (auth()->user()->type == 'admin' && $plan && $plan->enable_chatgpt == 'on')
        <div class="d-flex justify-content-end">
            <a href="#" class="ss-btn ss-btn--secondary ss-btn--sm me-2 ai-btn" data-size="lg" data-ss-panel-open="ai-generate"
                data-ss-panel-url="{{ route('generate', ['store']) }}" data-bs-toggle="tooltip" data-bs-placement="top"
                title="{{ __('Generate') }}" data-title="{{ __('Generate Content With AI') }}">
                <i class="ti ti-wand"></i> {{ __('Generate with AI') }}
            </a>
        </div>
    @endif

    <div class="row">
        <div class="form-group col-md-12">
            {!! Form::label('storename', __('Store Name'), ['class' => 'form-label']) !!}
            {!! Form::text('storename', null, [
        'class' => 'form-control',
        'id' => 'storename',
        'placeholder' => __('Enter Store Name'),
        'required' => 'true',
    ]) !!}
        </div>

        {{-- GAP-264. WHY A MERCHANT WHO DID NOT ASK FOR THIS SCREEN IS LOOKING AT IT.

             A merchant with no resolvable store used to be signed out by their own dashboard, sign
             in again, and be signed out again -- forever. They are now sent here, with the session
             kept, because `StoreController::create()`/`store()` already admit a `type`-`admin`
             merchant: the capability existed and the one principal who needed it was bounced before
             reaching it.

             A ONE-SHOT SESSION FLAG, NOT A CONDITION ON THE STORE COUNT. "No store" is also true of
             a merchant who legitimately opened this form to create their first one, and a permanent
             notice on a normal screen is its own defect -- `x-ss.maintenance-notice`'s docblock
             records the same rule for the same reason. `StorelessMerchantCanProvisionAStoreTest`
             asserts both directions.

             NOT A TOAST. The layout's flash channel disappears after a few seconds; an explanation
             the merchant has to act on belongs on the page. --}}
        @if (session('storeless_recovery'))
            <div class="form-group col-md-12">
                <x-ss.card class="ss-storeless-notice mb-0">
                    <h2 class="h6 mb-2">
                        <x-ss.status-badge tone="warning" :label="__('Notice')" />
                        {{ __('Your panel has no store to show') }}
                    </h2>
                    <p class="mb-0">{{ __('The store this account was using is no longer available, so there is nothing for the dashboard to open. Create a store here and your panel will come back with it.') }}</p>
                </x-ss.card>
            </div>
        @endif

        @if (auth()->user()->type == 'admin')
            <div class="form-group col-md-12 select-themes plan-select">
                @php
                    $store = getStoreById(getCurrentStore());
                @endphp
                <div class=" d-flex align-items-center justify-content-between gap-2 mb-3">
                    {!! Form::label('', __('Theme'), ['class' => 'form-label mb-0']) !!}
                    <div class="col-md-2">
                        <input type="text" id="theme-search" aria-label="{{ __('Search Themes') }}" placeholder="{{ __('Search Themes') }}" class="mt-3 form-control">
                    </div>
                </div>
                <div class="uploaded-pics p-3" id="theme-list">
                    <div class="row">
                        @foreach ($themes as $key => $value)
                            <div class="col-xxl-3 col-xl-4 col-md-6 theme-item">
                                <input class="form-check-input email-template-checkbox d-none" type="radio"
                                    id="theme_{{ !empty($value) ? $value : '' }}" name="theme_id"
                                    value="{{ !empty($value) ? $value : '' }}" @if (!empty($value) && !empty($store) && $store->theme_id == $value)
                                    checked="checked" @endif />
                                <label for="theme_{{ !empty($value) ? $value : '' }}">
                                    <span class="theme-label">{{ ucfirst($value) }}</span>
                                    <div class="theme-label-img">
                                        <img src="{{ asset('themes/' . $value . '/theme_img/img_1.png') }}" />
                                    </div>
                                </label>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        @endif

        @if (auth()->user()->type == 'super admin')
            <div class="form-group col-md-12">
                {!! Form::label('name', __('Name'), ['class' => 'form-label']) !!}
                {!! Form::text('name', null, ['class' => 'form-control', 'id' => 'name', 'placeholder' => __('Enter Name'), 'aria-describedby' => 'name-help']) !!}
                <x-ss.field-help for="name" context="store" />
            </div>
            <div class="form-group col-md-12">
                {!! Form::label('email', __('Email'), ['class' => 'form-label']) !!}
                {!! Form::email('email', null, ['class' => 'form-control', 'id' => 'email', 'placeholder' => __('Enter Email'), 'aria-describedby' => 'email-help']) !!}
                <x-ss.field-help for="email" />
            </div>
            <div class="form-group col-md-12">
                {!! Form::label('password', __('Password'), ['class' => 'form-label']) !!}
                {{ Form::password('password', ['class' => 'form-control', 'id' => 'password', 'placeholder' => __('Enter Password'), 'aria-describedby' => 'password-help']) }}
                <x-ss.field-help for="password" />
            </div>
        @endif

        <div class="pb-0 modal-footer">
            <a href="{{ route('dashboard') }}" class="btn btn-secondary btn-badge me-2">{{ __('Back') }} </a>
            <input type="submit" value="Create" class="ss-btn ss-btn--primary">
        </div>
    </div>
    {!! Form::close() !!}


@endsection

@push('custom-script')
    <script>
        $(document).on('keyup', '#theme-search', function () {
            var value = $(this).val().toLowerCase();
            $('#theme-list .theme-item').filter(function () {
                $(this).toggle($(this).find('.theme-label').text().toLowerCase().indexOf(value) > -1)
            });
        });
    </script>
@endpush