@extends('layouts.app')
@section('page-title')
    {{ __('Add-on Manager') }}
@endsection
@section('page-breadcrumb')
    {{ __('Add-on Manager') }}
@endsection
@push('css')
    <style>
        .product-img {
            padding-bottom: 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .system-version h5 {
            position: absolute;
            bottom: -44px;
            right: 27px;
        }

        .center-text {
            display: flex;
            flex-direction: column;
        }

        .center-text .text-primary {
            font-size: 14px;
            margin-top: 5px;
        }

        .theme-main {
            display: flex;
            align-items: center;
        }

        .theme-main .theme-avtar {
            margin-right: 15px;
        }

        .product-img .checkbox-custom .card-option {
            border: 0;
            outline: 0;
        }

        .product-img .checkbox-custom .card-option .btn.show {
            color: #000;
            border: 0;
        }

        .product-img .checkbox-custom .card-option .btn:focus {
            border: 0;
        }

        @media only screen and (max-width: 575px) {
            .system-version h5 {
                position: unset;
                margin-bottom: 0px;
            }

            .system-version {
                text-align: center;
                margin-bottom: -22px;
            }
        }
    </style>
@endpush
@section('page-action')
@endsection

@section('content')
<div class="row">
    <div class="col-xl-3">
        <div class="card sticky-top " style="top:60px">
            <div class="list-group list-group-flush addon-set-tab p-3" id="useradd-sidenav">
                <ul class="nav nav-pills flex-column w-100 gap-2" id="pills-tab" role="tablist">
                    <li class="nav-item " role="presentation">
                        <a href="#premiuem"
                            class="nav-link @if(isset($addon_tab) && ($addon_tab == 'pills-premium-tab')) active @endif list-group-item list-group-item-action border-0 rounded-1 text-center f-w-600"
                            id="pills-premium-tab" data-bs-toggle="pill" data-bs-target="#pills-premium" type="button"
                            role="tab" aria-controls="pills-premium" aria-selected="true">
                            {{ __('Add-On Premium') }}
                        </a>

                        </li>
                        <li class="nav-item " role="presentation">
                            <a href="#themes"
                                class="nav-link @if (isset($addon_tab) && $addon_tab == 'pills-themes-tab') active @endif list-group-item list-group-item-action border-0 rounded-1 text-center f-w-600"
                                id="pills-themes-tab" data-bs-toggle="pill" data-bs-target="#pills-themes" type="button"
                                role="tab" aria-controls="pills-themes" aria-selected="true">
                                {{ __('Add-On Themes') }}
                            </a>

                        </li>
                        <li class="nav-item " role="presentation">
                            <a href="#mobile-app"
                                class="nav-link @if (isset($addon_tab) && $addon_tab == 'pills-mobile-app-tab') active @endif list-group-item list-group-item-action border-0 rounded-1 text-center f-w-600"
                                id="pills-mobile-app-tab" data-bs-toggle="pill" data-bs-target="#pills-mobile-app"
                                type="button" role="tab" aria-controls="pills-mobile-app" aria-selected="true">
                                {{ __('Add-On Mobile Apps') }}
                            </a>
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="col-xl-9">
            <div class="tab-content" id="pills-tabContent">
                <div class="tab-pane fade @if (isset($addon_tab) && $addon_tab == 'pills-premium-tab') show active @endif" id="pills-premium"
                    role="tabpanel" aria-labelledby="pills-premium-tab">
                    <div id="premium">
                        <div class="col-md-12">
                            <div class="row justify-content-center px-0">
                                <div class="col-12">
                                    <div class="card">
                                        <div class="card-body package-card-inner gap-3 flex-wrap d-flex align-items-center">
                                            <div class="package-itm">
                                                <a href="https://workdo.io/?utm_source=demo&utm_medium=ecommercego&utm_campaign=btn"
                                                    target="new">
                                                    <img src="https://workdo.io/wp-content/uploads/2023/04/Logo.svg"
                                                        alt="">
                                                </a>
                                            </div>
                                            <div class="package-content flex-grow-1">
                                                <h4>{{ __('Buy More Add-on') }}</h4>
                                                <div class="text-muted">
                                                    {{ '+' . count($theme['add_ons'] ?? []) . ' ' . __('Premium Add-On') }}
                                                </div>
                                            </div>
                                            <div class="d-flex  gap-2">
                                                <div class="price">
                                                    <a class="ss-btn ss-btn--primary" title="{{ __('Buy More Add-on') }}" data-bs-toggle="tooltip"
                                                        href="https://workdo.io/product-category/ecommercego-saas-add-ons/ecommercego-add-ons/?utm_source=demo&utm_medium=ecommercego&utm_campaign=btn"
                                                        target="new">
                                                        {{ __('Buy More Add-on') }}
                                                    </a>
                                                </div>
                                                <div title="{{ __('Add More Add-ons') }}" data-bs-toggle="tooltip" class="text-end d-flex all-button-box justify-content-md-end justify-content-center">
                                                    <a href="{{ route('module.add') }}" class="ss-btn ss-btn--primary d-flex align-items-center justify-content-center" aria-label="{{ __('Add More Add-ons') }}">
                                                        <i class="ti ti-plus"></i>
                                                    </a>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Search Input -->
                            <div class="row mb-3">
                                <div class="col-8">
                                    <h4 class="mb-3">{{ __('Installed Add-on') }}</h4>
                                </div>
                                <div class="col-4">
                                    <input type="text" id="moduleSearch" aria-label="{{ __('Search Add-ons...') }}" class="form-control"
                                        placeholder="{{ __('Search Add-ons...') }}">
                                </div>
                            </div>
                            <!-- Installed Add-ons -->
                            <div class="event-cards row px-0">
                                @php
                                    $module_array = [];
                                @endphp
                                @foreach ($modules as $module)
                                    @php
                                        $module_name = $module->name;
                                        $id = strtolower(preg_replace('/\s+/', '_', $module_name));
                                        $module_array[] = $module->alias;
                                    @endphp
                                    @if (
                                        (!isset($module->display) || $module->display == true || $module_name == 'GoogleCaptcha') &&
                                            $module_name != 'LandingPage')
                                        <div class="col-xl-3 col-md-4 col-sm-6 product-card h-auto module-card"
                                            data-name="{{ strtolower($module->alias) }}">
                                            <div
                                                class="card {{ $module->isEnabled() ? 'enable_module' : 'disable_module' }} mb-0 h-100 justify-content-between">
                                                <div class="product-img">
                                                    <div class="theme-main">
                                                        <div class="theme-avtar">
                                                            <img src="{{ $module->image ?? '' }}"
                                                                alt="{{ $module->name }}" class="img-user"
                                                                style="max-width: 100%">
                                                        </div>
                                                        <div class="center-text">
                                                            {{-- GAP-179 / P06-06. THE ONE SPAN THAT IS 69% OF EVERY CONTRAST
                                                                 FAILURE ON THE OPERATOR SURFACE, because it renders once per
                                                                 module and this instance carries 67 of them.

                                                                 Measured in the running admin as the platform operator:
                                                                   light  rgb(216,0,39) on rgb(255,222,228)   4.26:1
                                                                   dark   rgb(216,0,39) on rgb(129,96,108)    1.03:1
                                                                 -- the host paints `.badge.bg-danger` as a soft tint, and on
                                                                 the dark card that tint composites to a muddy mauve the red
                                                                 ink simply disappears into. 134 findings per theme.

                                                                 `bg-danger` / `bg-success` ARE REMOVED RATHER THAN JOINED, and
                                                                 that is the one place this project's "add a DS class, never
                                                                 substitute" rule does not apply: those utilities carry
                                                                 `!important`, so an `.ss-badge--danger` sitting beside one
                                                                 would change nothing at all and the 1.03:1 would survive a
                                                                 change that looked complete. store-syria-ds.css:5640 names the
                                                                 same exception for the same reason. `.badge` goes with them:
                                                                 `.ss-badge` carries its own pill, padding and type scale.

                                                                 `.ss-badge--danger` is #f3a9a4 on #2c1413 in dark (9.06:1) and
                                                                 red-800 on red-50 in light -- designed pairs, so both themes
                                                                 are correct by construction. --}}
                                                            <small class="text-muted">
                                                                @if ($module->isEnabled())
                                                                    <span
                                                                        class="ss-badge ss-badge--success">{{ __('Enable') }}</span>
                                                                @else
                                                                    <span
                                                                        class="ss-badge ss-badge--danger">{{ __('Disable') }}</span>
                                                                @endif
                                                            </small>
                                                            <small class="text-primary">{{ __('Version') }}
                                                                {{ sprintf('%.1f', $module->version ?? '1.0') }}</small>
                                                        </div>
                                                    </div>
                                                    <div class="checkbox-custom">
                                                        <div class="btn-group card-option">
                                                            <button type="button" class="btn p-0" aria-label="{{ __('Options') }}" data-bs-toggle="dropdown"
                                                                aria-haspopup="true" aria-expanded="false">
                                                                <i class="ti ti-dots-vertical"></i>
                                                            </button>
                                                            <div class="dropdown-menu dropdown-menu-end" style="">
                                                                @if ($module->isEnabled())
                                                                    <a href="#!" class="dropdown-item module_change"
                                                                        data-id="{{ $id }}">
                                                                        <span>{{ __('Disable') }}</span>
                                                                    </a>
                                                                @else
                                                                    <a href="#!" class="dropdown-item module_change"
                                                                        data-id="{{ $id }}">
                                                                        <span>{{ __('Enable') }}</span>
                                                                    </a>
                                                                @endif
                                                                <form action="{{ route('module.enable') }}"
                                                                    method="POST" id="form_{{ $id }}">
                                                                    @csrf
                                                                    <input type="hidden" name="name"
                                                                        value="{{ $module->name }}">
                                                                </form>
                                                                <form action="{{ route('module.remove', $module->name) }}" method="POST" id="form_{{ $id }}">
                                                                    @csrf
                                                                    <button type="button" class="dropdown-item show_confirm"
                                                                        data-confirm="{{__('Are You Sure?')}}"
                                                                        data-text="{{__('This action can not be undone. Do you want to continue?')}}"
                                                                        data-confirm-yes="delete-form-{{$id}}" data-text-yes="{{ __('Yes') }}" data-text-no="{{ __('No') }}">
                                                                        <span class="text-danger">{{ __("Remove") }}</span>
                                                                    </button>
                                                                </form>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="product-content">
                                                    <h4 class="text-capitalize"> {{ $module->alias }}</h4>
                                                    <p class="text-muted text-sm mb-0">
                                                        {{ $module->description ?? '' }}
                                                    </p>
                                                    <a href="{{ route('software.details', $module->alias) }}"
                                                        class="btn  btn-outline-primary w-100 mt-2">{{ __('View Details') }}</a>
                                                </div>
                                            </div>
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                            <!-- Installed Add-ons End -->

                            <!-- Available Add-ons -->
                            <div class="col-md-4">
                                <h4 class="mb-3"> {{ __('Buy More Add-On') }}</h4>
                            </div>
                            <div class="event-cards row px-0">
                                @if (isset($theme['add_ons']))
                                    @foreach ($theme['add_ons'] as $key => $value)
                                        @if (!in_array(strtolower($value['name']), array_map('strtolower', $module_array)))
                                            <div class="col-xl-3 col-md-4 col-sm-6 product-card h-auto module-card"
                                                data-name="{{ strtolower($value['name']) }}">
                                                <div class="card mb-0 h-100 justify-content-between">
                                                    <div class="product-img">
                                                        <div class="theme-main">
                                                            <div class="theme-avtar">
                                                                <img src="{{ $value['image'] }}"
                                                                    alt="{{ $value['name'] }}" class="img-user"
                                                                    style="max-width: 100%">
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div class="product-content">
                                                        <h4 class="text-capitalize"> {{ ucwords($value['name']) }}</h4>
                                                        <p class="text-muted text-sm mb-0">
                                                            {{ isset($json['description']) ? $json['description'] : '' }}
                                                        </p>
                                                        <a href="{{ $value['url'] }}?utm_source=demo&utm_medium=ecommercego&utm_campaign=btn"
                                                            class="btn  btn-outline-primary w-100 mt-2">{{ __('View Details') }}</a>
                                                    </div>
                                                </div>
                                            </div>
                                        @endif
                                    @endforeach
                                @endif
                            </div>
                            <!-- Available Add-ons End -->
                        </div>
                    </div>
                </div>

                <div class="tab-pane fade @if (isset($addon_tab) && $addon_tab == 'pills-themes-tab') show active @endif" id="pills-themes"
                    role="tabpanel" aria-labelledby="pills-themes-tab">
                    <div id="themes">

                        <div class="col-md-12">
                            {{--<div class="row justify-content-center px-0">
                                <div class=" col-12">
                                    <div class="card">
                                        <div
                                            class="card-body package-card-inner gap-3 flex-wrap d-flex align-items-center">
                                            <div class="package-itm ">
                                                <a href="https://workdo.io/?utm_source=demo&utm_medium=ecommercego&utm_campaign=btn"
                                                    target="new">
                                                    <img src="https://workdo.io/wp-content/uploads/2023/04/Logo.svg"
                                                        alt="">
                                                </a>
                                            </div>
                                            <div class="package-content flex-grow-1">
                                                <h4>{{ __('Get More Themes Addon') }}</h4>
                                                <div class="text-muted">{{ __('+135 Complementary Themes Addon') }}</div>
                                            </div>
                                            <div class="d-flex align-items-center gap-2">
                                                <div class="price">
                                                    <a class="btn btn-primary btn-badge" title="{{ __('Buy More Themes') }}" data-bs-toggle="tooltip" href="https://workdo.io/product-category/ecommercego-saas-add-ons/ecommercego-theme/?utm_source=demo&utm_medium=ecommercego&utm_campaign=btn" target="new">
                                                        {{ __('Themes Addon') }}
                                                    </a>
                                                </div>
                                                <div class="text-end d-flex all-button-box justify-content-md-end justify-content-center">
                                                    <a href="{{ route('module.add') }}" class="btn btn-primary btn-badge" title="{{ __('Add More Themes') }}" data-bs-toggle="tooltip" aria-label="{{ __('Add More Themes') }}">
                                                        <i class="ti ti-plus"></i>
                                                    </a>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div> --}}

                            <div class="row mb-3">
                                <div class="col-md-8">
                                    <h4 class="mb-3"> {{ __('Installed Theme') }}</h4>
                                </div>
                                <div class="col-md-4 text-end">
                                    <input type="text" id="searchThemes" class="form-control"
                                        placeholder="{{ __('Search Themes...') }}">
                                </div>
                            </div>
                            <div class="event-cards row px-0">
                                @php
                                    $theme_array = [];
                                @endphp
                                @foreach ($addon_themes as $key => $value)
                                    @php
                                        $theme_array[] = $value->theme_id;
                                    @endphp
                                    <div class="col-lg-4 col-md-4 col-sm-6 card-wrapper">
                                        <div class="product-card ">
                                            <div class="product-card-inner border-primary">
                                                <div class="product-card-image img-wrapper">
                                                    <a href="{{ asset('themes/' . $value->theme_id . '/theme_img/img_1.png') }}"
                                                        class="pdp-img" target="_blank" tabindex="0">
                                                        <img
                                                            src="{{ asset('themes/' . $value->theme_id . '/theme_img/img_1.png') }}">
                                                    </a>

                                                  

                                                </div>
                                                <div class="product-content">
                                                    <div class="product-content-top d-flex align-items-center justify-content-between gap-2">
                                                        <h4 class="text-capitalize mb-0">{{ $value->theme_id }}</h4>
                                                            @if ($value->status == '1')
                                                                <span class="bg-success  enable-label">{{ __('Enable') }}</span>
                                                            @else
                                                                <span class="bg-danger  enable-label">{{ __('Disable') }}</span>
                                                            @endif

                                                              <div class="checkbox-custom">
                                                        <div class="btn-group card-option">
                                                            <button type="button" class="btn" aria-label="{{ __('Options') }}"
                                                                data-bs-toggle="dropdown" aria-haspopup="true"
                                                                aria-expanded="false">
                                                                <i class="ti ti-dots-vertical"></i>
                                                            </button>
                                                            <div class="dropdown-menu dropdown-menu-end" style="">
                                                                @if ($value->status == '1')
                                                                    <a href="#!" class="dropdown-item module_change"
                                                                        data-id="{{ $value->theme_id }}">
                                                                        <span>{{ __('Disable') }}</span>
                                                                    </a>
                                                                @else
                                                                    <a href="#!" class="dropdown-item module_change"
                                                                        data-id="{{ $value->theme_id }}">
                                                                        <span>{{ __('Enable') }}</span>
                                                                    </a>
                                                                @endif

                                                                <form action="{{ route('theme.enable') }}" method="POST"
                                                                    id="form_{{ $value->theme_id }}">
                                                                    @csrf
                                                                    <input type="hidden" name="name"
                                                                        value="{{ $value->theme_id }}">
                                                                </form>

                                                                {!! Form::open(['method' => 'DELETE', 'route' => ['addon.destroy', $value->theme_id], 'class' => 'd-inline']) !!}
                                                                <button type="button" class="dropdown-item show_confirm" data-confirm="{{ __('Are You Sure?') }}"
                                                                data-text="{{ __('This action can not be undone. Do you want to continue?') }}" data-text-yes="{{ __('Yes') }}" data-text-no="{{ __('No') }}" >
                                                                    <span class="text-danger">{{ __('Remove') }}</span>
                                                                </button>
                                                                {!! Form::close() !!}

                                                            </div>
                                                        </div>
                                                    </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>

                            {{--<div class="col-md-4">
                                <h4 class="mb-3"> {{ __('Buy More Themes') }}</h4>
                            </div>
                            <div class="event-cards row px-0">
                                @if (isset($theme['theme']))
                                    @foreach ($theme['theme'] as $key => $value)
                                        @if (!in_array($value[0], $theme_array))
                                            <div class="col-lg-4 col-md-4 col-sm-6 card-wrapper">
                                                <div class="product-card ">
                                                    <div class="product-card-inner border-primary">
                                                        <div class="product-card-image img-wrapper">
                                                            <a href="{{ $value[3] }}?utm_source=demo&utm_medium=ecommercego&utm_campaign=btn"
                                                                target="_new" class="pdp-img" tabindex="0">
                                                                <img src="{{ $value[2] }}">
                                                            </a>
                                                        </div>
                                                        <div class="product-content">
                                                            <div class="product-content-top">
                                                                @if (in_array($value[0], ['scent']))
                                                                    <small class="text-muted">
                                                                        <span
                                                                            class="badges bg-success premium-label">{{ __('Premium Add-On') }}</span>
                                                                    </small>
                                                                @else
                                                                    <small class="text-muted">
                                                                        <span
                                                                            class="badges bg-success free-label">{{ __('Free Add-On') }}</span>
                                                                    </small>
                                                                @endif
                                                                <div
                                                                    class="d-flex align-items-center justify-content-between gap-2">
                                                                    @if (in_array($value[0], ['scent']))
                                                                        <h4 class="text-capitalize">{{ $value[0] }}
                                                                            ({{ __('Premium Add-On') }})
                                                                        </h4>
                                                                    @else
                                                                        <h4 class="text-capitalize">{{ $value[0] }}
                                                                            ({{ __('Free Add-On') }})</h4>
                                                                    @endif
                                                                    @if (!in_array($value[0], ['stylique', 'greentic', 'techzonix']))
                                                                        <a href="https://s3.ap-southeast-1.wasabisys.com/workdo-main-file.rajodiya/ecommercego/main_files/{{ $value[0] }}/theme-addon/{{ $value[0] }}.zip"
                                                                            target="_new" class="btn btn-primary btn-sm"
                                                                            title="Free Download">{{ __('Free Download') }}
                                                                        </a>
                                                                    @endif
                                                                </div>
                                                            </div>
                                                            <div class="product-content-bottom d-flex gap-2">
                                                                <a href="{{ $value[1] }}?utm_source=demo&utm_medium=ecommercego&utm_campaign=btn"
                                                                    target="_new"
                                                                    class="btn btn-primary w-100 mt-2">{{ __('View Demo') }}</a>
                                                                <a href="{{ $value[3] }}?utm_source=demo&utm_medium=ecommercego&utm_campaign=btn"
                                                                    target="_new"
                                                                    class="btn btn-primary w-100 mt-2">{{ __('View Details') }}</a>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        @endif
                                    @endforeach
                                @endif
                            </div>--}}
                        </div>
                    </div>
                </div>

                <div class="tab-pane fade  @if (isset($addon_tab) && $addon_tab == 'pills-mobile-app-tab') show active @endif" id="pills-mobile-app" role="tabpanel" aria-labelledby="pills-mobile-app-tab">
                    <div id="mobile-app">
                        <div class="col-md-12">
                            <div class="row justify-content-between px-0">
                                <div class="col-12">
                                    <div class="card">
                                        <div class="card-body package-card-inner gap-3 flex-wrap d-flex align-items-center">
                                            <div class="package-itm ">
                                                <a href="https://workdo.io/?utm_source=demo&utm_medium=ecommercego&utm_campaign=btn"
                                                    target="new">
                                                    <img src="https://workdo.io/wp-content/uploads/2023/04/Logo.svg"
                                                        alt="">
                                                </a>
                                            </div>
                                            <div class="package-content flex-grow-1">
                                                <h4>{{ __('Buy More Android & iOS Apps Addon') }}</h4>
                                                <div class="text-muted">
                                                    {{ __('+2 Premium Android & iOS Native Apps Addon') }}</div>
                                            </div>
                                            <div class="price text-end">
                                                <a class="ss-btn ss-btn--primary" title="{{ __('Buy More Mobile Apps Add-on') }}" data-bs-toggle="tooltip"
                                                    href="https://workdo.io/product-category/ecommercego-saas-addon/ecommercego-mobile-apps/?utm_source=demo&utm_medium=ecommercego&utm_campaign=btn"
                                                    target="new">
                                                    {{ __('Buy More Mobile Apps Add-on') }}
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="row mb-3">
                                <div class="col-8">
                                    <h4 class="mb-3"> {{ __('Buy More Apps') }}</h4>
                                </div>
                                <div class="col-4">
                                    <input type="text" id="searchMobileApp" class="form-control"
                                        placeholder="{{ __('Search Mobile Apps...') }}">
                                </div>
                            </div>

                            <!-- Rest of the content -->
                            <div class="event-cards row px-0">
                                @php
                                    $theme_array = [];
                                @endphp
                                @if (isset($theme['apps']))
                                    @foreach ($theme['apps'] as $key => $value)
                                        <div class="col-lg-4 col-md-4 col-sm-6 card-wrapper">
                                            <div class="product-card">
                                                <div class="product-card-inner border-primary">
                                                    <div class="product-card-image img-wrapper">
                                                        <a href="{{ $value[1] }}" target="_new" class="pdp-img"
                                                            tabindex="0">
                                                            <img src="{{ $value[1] }}">
                                                        </a>
                                                    </div>
                                                    <div class="product-content">
                                                        <div class="product-content-top">
                                                            <small class="text-muted">
                                                                <span class="badges bg-success">{{ __('Buy Now') }}</span>
                                                            </small>
                                                            <h4 class="text-capitalize">{{ $value[0] }}
                                                                ({{ __('Premium Addon') }})
                                                            </h4>
                                                        </div>
                                                        @if (!in_array($value[0], $theme_array))
                                                            <div class="product-content-bottom d-flex gap-2">
                                                                <a href="{{ $value[2] }}?utm_source=demo&utm_medium=ecommercego&utm_campaign=btn"
                                                                    target="_new"
                                                                    class="ss-btn ss-btn--primary w-100 mt-2">{{ __('Mobile App') }}</a>
                                                            </div>
                                                        @else
                                                            <a href="{{ $value[2] }}?utm_source=demo&utm_medium=ecommercego&utm_campaign=btn"
                                                                target="_new"
                                                                class="ss-btn ss-btn--primary w-100 mt-2">{{ __('Buy Now') }}</a>
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    @endforeach
                                @endif
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        $(document).on('click', '.module_change', function() {
            var id = $(this).attr('data-id');
            $('#loader').show();
            $('#form_' + id).submit();
        });

        document.getElementById('moduleSearch').addEventListener('keyup', function() {
            let query = this.value.toLowerCase();
            let modules = document.querySelectorAll('.module-card');

            modules.forEach(function(module) {
                let moduleName = module.getAttribute('data-name');
                if (moduleName.includes(query)) {
                    module.style.display = 'block';
                } else {
                    module.style.display = 'none';
                }
            });
        });

        document.getElementById('searchMobileApp').addEventListener('keyup', function() {
            var value = $(this).val().toLowerCase();
            $("#mobile-app .card-wrapper").filter(function() {
                $(this).toggle($(this).text().toLowerCase().indexOf(value) > -1)
            });
        });

        document.getElementById('searchThemes').addEventListener('keyup', function() {
            var value = $(this).val().toLowerCase();
            $("#themes .card-wrapper").filter(function() {
                $(this).toggle($(this).text().toLowerCase().indexOf(value) > -1)
            });
        });
    </script>
@endpush
