@extends('layouts.app')

@section('page-title')
    {{ __('Plan') }}
@endsection

@php
    $logo = asset(Storage::url('uploads/profile/'));
@endphp

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Plan') }}</li>
@endsection

@section('action-button')
    @permission('Create Plan')
    @if (auth()->user()->type == 'super admin')
        <div class="text-end d-flex all-button-box justify-content-md-end justify-content-center">
            <a href="{{ route('plan.create') }}" class="ss-btn ss-btn--primary ss-btn--sm ss-btn--icon" data-bs-toggle="tooltip"
            title="{{ __('Create New Plan') }}" aria-label="{{ __('Create New Plan') }}">
                <i class="ti ti-plus"></i>
            </a>
        </div>
    @endif
    @endpermission
@endsection

@section('content')

    <div class="row plan_card_wrp mb-4">
        @foreach ($plans as $plan)
            <div class="col-xl-3 col-lg-4 col-md-6 col-sm-6 col-12">
                <div class="plan_card">
                    <div class="card price-card price-1 wow animate__fadeInUp" data-wow-delay="0.2s"
                        style="visibility: visible; animation-delay: 0.2s; animation-name: fadeInUp;">
                        <div class="card-body">
                            <div class="d-flex flex-wrap justify-content-between">
                                <span class="price-badge text-dark f-w-600 text-start f-16 ps-0 mb-2">{{ $plan->name }}</span>
                                @if (\Auth::user()->type == 'admin' && \Auth::user()->plan_id == $plan->id)
                                    <div class="product-content-top d-flex flex-row-reverse m-0 p-0 plan-active-status btn-primary">
                                        <span class="btn btn-sm btn-icon badges bg-success">
                                            <span class="m-2">{{ __('Active') }}</span>
                                        </span>
                                    </div>
                                @endif

                                <div class="d-flex flex-row-reverse gap-1 active-tag mb-2 align-items-center">
                                    @if (\Auth::user()->type != 'admin')
                                        @permission('Edit Plan')
                                        <div class="d-inline-flex align-items-center">
                                            {{-- GAP-179 / P06-06 slice 2. THE GLYPH WAS INVISIBLE, not merely
                                                 dim. `.btn-info` in the dark admin fills with the host's pale
                                                 rgb(232,248,255) and the `<i>` inside is painted WHITE:
                                                 1.09:1, against a 3:1 non-text floor, on the only edit
                                                 affordance this card has. The button's own ink was legible,
                                                 which is why a reading that measured the BUTTON and not the
                                                 glyph would have called this fine.

                                                 `.ss-btn--ghost` is this screen's own precedent -- the row
                                                 actions in `plans/action.blade.php` already use exactly
                                                 `ss-btn ss-btn--sm ss-btn--icon ss-btn--ghost` -- and takes
                                                 `--ss-fg-muted`, which re-themes. `aria-label` and
                                                 `aria-hidden` come from that precedent too: a `title` alone
                                                 is not an accessible name on every assistive technology. --}}
                                            <a class="ss-btn ss-btn--sm ss-btn--icon ss-btn--ghost"
                                                href="{{ route('plan.edit', $plan->id) }}"
                                                aria-label="{{ __('Edit') }}"
                                                data-bs-toggle="tooltip"
                                                title="{{ __('Edit') }}">
                                                <i class="ti ti-pencil" aria-hidden="true"></i>
                                            </a>
                                        </div>
                                        @endpermission

                                        @if ($plan->price > 0)
                                            <div class="">
                                                {!! Form::open([
                                                    'method' => 'DELETE',
                                                    'route' => ['plan.destroy', $plan->id],
                                                    'id' => 'delete-form-' . $plan->id,
                                                ]) !!}
                                                <a href="#!"
                                                    class="bs-pass-para btn btn-danger show_confirm btn-icon btn-sm" data-bs-toggle="tooltip" data-confirm="{{ __('Are You Sure?') }}"
                                                    data-text="{{ __('This action can not be undone. Do you want to continue?') }}" data-text-yes="{{ __('Yes') }}" data-text-no="{{ __('No') }}" 
                                                    title="{{ __('Delete') }}" aria-label="{{ __('Delete') }}">
                                                    <i class="ti ti-trash"></i>
                                                </a>
                                                {!! Form::close() !!}
                                            </div>
                                        @endif
                                    @endif
                                    @if (\Auth::user()->type == 'super admin' && $plan->price > 0)
                                        <div class="form-check form-switch custom-switch-v1 float-end">
                                            <input type="checkbox" name="plan_disable"
                                                class="form-check-input input-primary is_disable" value="1"
                                                data-id='{{ $plan->id }}' data-name="{{ __('plan') }}" data-bs-toggle="tooltip"
                                                title="{{ __('Enable/Disable') }}"
                                                {{ $plan->is_disable == 1 ? 'checked' : '' }}>
                                            <label class="form-check-label" for="plan_disable"></label>
                                        </div>
                                    @endif
                                </div>
                            </div>

                            {{-- P2.5-F-02 / P06-06. THE PLAN PRICE IS A DELIBERATE BRAND ACCENT, so it
                                 keeps the merchant's colour and stops taking it raw.

                                 It wore the host's `.text-primary`, whose light-mode value is the raw
                                 `--theme-color`: 6.42:1 at the shipped default and, measured over the
                                 whole space the brand picker accepts, below the 3:1 floor this figure
                                 needs as large text for 274,219 of 636,056 sampled colours (43.1%),
                                 worst 1.00:1. Three of the eleven shipped presets fail it.

                                 `.ss-text-brand` is the design system's brand-as-text utility and
                                 carries the measured guarantee (4.70:1 worst on the light card,
                                 4.50:1 worst on the dark one, over the same 636,056) -- so the accent
                                 survives and the arithmetic moves out of this view.

                                 ON A SPAN, NOT ON THE <h3>. `style-dark.css` declares
                                 `h1,h2,h3,h4,h5,h6 { color: var(--bs-white) !important }`, which beats
                                 any class rule, so a utility placed on the heading would be silently
                                 dropped in dark mode and the accent would vanish with no error. The
                                 design system records that trap above `.ss-text-danger`; this is it.

                                 The stray `</small>` went with it: nothing opened it, so the parser
                                 discarded it and it painted nothing either way. --}}
                            <h3 class="mb-3 f-w-600 text-start">
                                <span class="ss-text-brand">{{ !empty($setting['CURRENCY']) ? $setting['CURRENCY'] : '$' }}{{ $plan->price . ' / ' . (\App\Models\Plan::getDurationsArr()[$plan->duration]) }}</span>
                            </h3>
                            @if ($plan->price > 0 && $plan->trial != 0)
                                <p class="mb-0">
                                    {{ __('Free Trial Days : ') . __($plan->trial_days ? $plan->trial_days : 0) }}<br />
                                </p>
                            @endif
                            @if ($plan->description)
                                <p class="text-start">
                                    {!! strip_tags($plan->description) !!}<br />
                                </p>
                            @endif
                            <div class="row mb-0 gx-2 justify-content-between">
                                <div class="col-auto text-start">
                                    @if ($plan->max_products == '-1')
                                        <span class="h5 mb-0 ss-text-strong"><span class="small">{{ __('Unlimited') }}</span></span>
                                    @else
                                        <span class="h5 mb-0 ss-text-strong">{{ $plan->max_products }}</span>
                                    @endif
                                    <span class="d-block text-sm"><span class="ss-muted">{{ __('Products') }}</span></span>
                                </div>
                                <div class="col-auto text-start">
                                    <span class="h5 mb-0 ss-text-strong">
                                        @if ($plan->max_stores == '-1')
                                            <span class="h5 mb-0 ss-text-strong"><span class="small">{{ __('Unlimited') }}</span></span>
                                        @else
                                            <span class="h5 mb-0 ss-text-strong">{{ $plan->max_stores }}</span>
                                        @endif
                                    </span>
                                    <span class="d-block text-sm"><span class="ss-muted">{{ __('Store') }}</span></span>
                                </div>
                                <div class="col-auto text-start">
                                    <span class="h5 mb-0 ss-text-strong">
                                        @if ($plan->max_users == '-1')
                                            <span class="h5 mb-0 ss-text-strong"><span class="small">{{ __('Unlimited') }}</span></span>
                                        @else
                                            <span class="h5 mb-0 ss-text-strong">{{ $plan->max_users }}</span>
                                        @endif
                                    </span>
                                    <span class="d-block text-sm"><span class="ss-muted">{{ __('Users') }}</span></span>
                                </div>
                            </div>
                            <div class="plan-card-detail d-flex text-center">
                                <ul class="list-unstyled d-inline-block my-2">
                                    @if ($plan->enable_domain == 'on')
                                        <li class="d-flex align-items-center">
                                            <span class="theme-avtar">
                                                <i
                                                    class="text-primary ti ti-circle-plus"></i></span><span class="ss-text-strong">{{ __('Custom Domain') }}</span>
                                        </li>
                                    @else
                                        <li class="d-flex align-items-center">
                                            <span class="theme-avtar">
                                                <i
                                                    class="ss-text-danger ti ti-circle-x" role="img" aria-label="{{ __('Not included') }}"></i></span><span class="ss-text-danger">{{ __('Custom Domain') }}</span>
                                        </li>
                                    @endif
                                    @if ($plan->enable_subdomain == 'on')
                                        <li class="d-flex align-items-center">
                                            <span class="theme-avtar">
                                                <i class="text-primary ti ti-circle-plus"></i></span><span class="ss-text-strong">{{ __('Sub Domain') }}</span>
                                        </li>
                                    @else
                                        <li class="d-flex align-items-center">
                                            <span class="theme-avtar">
                                                <i class="ss-text-danger ti ti-circle-x" role="img" aria-label="{{ __('Not included') }}"></i></span><span class="ss-text-danger">{{ __('Sub Domain') }}</span>
                                        </li>
                                    @endif
                                    @if ($plan && $plan->enable_chatgpt == 'on')
                                        <li class="d-flex align-items-center">
                                            <span class="theme-avtar">
                                                <i class="text-primary ti ti-circle-plus"></i></span><span class="ss-text-strong">{{ __('Chatgpt') }}</span>
                                        </li>
                                    @else
                                        <li class="d-flex align-items-center">
                                            <span class="theme-avtar">
                                                <i class="ss-text-danger ti ti-circle-x" role="img" aria-label="{{ __('Not included') }}"></i></span><span class="ss-text-danger">{{ __('Chatgpt') }}</span>
                                        </li>
                                    @endif
                                    @if ($plan && $plan->pwa_store == 'on')
                                        <li class="d-flex align-items-center">
                                            <span class="theme-avtar">
                                                <i class="text-primary ti ti-circle-plus"></i></span>
                                            <span class="ss-text-strong">{{ __('Progressive Web App (PWA)') }}</span>
                                        </li>
                                    @else
                                        <li class="d-flex align-items-center">
                                            <span class="theme-avtar">
                                                <i
                                                    class="ss-text-danger ti ti-circle-x" role="img" aria-label="{{ __('Not included') }}"></i></span><span class="ss-text-danger">{{ __('Progressive Web App (PWA)') }}</span>
                                        </li>
                                    @endif
                                    @if ($plan && $plan->shipping_method == 'on')
                                        <li class="d-flex align-items-center">
                                            <span class="theme-avtar">
                                                <i class="text-primary ti ti-circle-plus"></i></span>
                                            <span class="ss-text-strong">{{ __('Shipping Method') }}</span>
                                        </li>
                                    @else
                                        <li class="d-flex align-items-center">
                                            <span class="theme-avtar">
                                                <i
                                                    class="ss-text-danger ti ti-circle-x" role="img" aria-label="{{ __('Not included') }}"></i></span><span class="ss-text-danger">{{ __('Shipping Method') }}</span>
                                        </li>
                                    @endif
                                    @if ($plan && $plan->enable_tax == 'on')
                                        <li class="d-flex align-items-center">
                                            <span class="theme-avtar">
                                                <i class="text-primary ti ti-circle-plus"></i></span><span class="ss-text-strong">{{ __('Enable Tax') }}</span>
                                        </li>
                                    @else
                                        <li class="d-flex align-items-center">
                                            <span class="theme-avtar">
                                                <i class="ss-text-danger ti ti-circle-x" role="img" aria-label="{{ __('Not included') }}"></i></span><span class="ss-text-danger">{{ __('Enable Tax') }}</span>
                                        </li>
                                    @endif
                                    @if ($plan && $plan->storage_limit != '0.00')
                                        <li class="d-flex align-items-center">
                                            <span class="theme-avtar">
                                                <i class="text-primary ti ti-circle-plus"></i></span>
                                            <span class="ss-text-strong">{{ (float) $plan->storage_limit === -1.0 ? __('Unlimited storage') : $plan->storage_limit . __('MB Storage') }}</span>
                                        </li>
                                    @else
                                        <li class="d-flex align-items-center">
                                            <span class="theme-avtar">
                                                <i
                                                    class="ss-text-danger ti ti-circle-x" role="img" aria-label="{{ __('Not included') }}"></i></span><span class="ss-text-danger">{{ __('0 MB Storage') }}</span>
                                        </li>
                                    @endif
                                </ul>
                            </div>
                            <div class="row d-flex">
                                @if (\Auth::user()->type != 'super admin')
                                    @if (\Auth::user()->type == 'admin' && \Auth::user()->trial_expire_date)
                                        @if (\Auth::user()->type == 'admin' && \Auth::user()->trial_plan == $plan->id)
                                            <p class="display-total-time mb-0">
                                                {{ __('Plan Trial Expired : ') }}
                                                {{ !empty(\Auth::user()->trial_expire_date) ? \Auth::user()->dateFormat(\Auth::user()->trial_expire_date) : 'Unlimited' }}
                                            </p>
                                        @elseif(
                                            \Auth::user()->plan_id == $plan->id &&
                                                !empty(\Auth::user()->trial_expire_date) &&
                                                \Auth::user()->trial_expire_date < date('Y-m-d') &&
                                                $plan->price > 0)
                                            <div class="col-12">
                                                <p
                                                    class="server-plan font-bold text-center bg-primary mb-0 btn btn-primary w-100 text-success">
                                                    {{ __('Expired') }}
                                                </p>
                                            </div>
                                        @endif
                                    @else
                                        @if (\Auth::user()->type == 'admin' && \Auth::user()->plan_id == $plan->id)
                                            <p class="display-total-time mb-0">
                                                {{ __('Plan Expired : ') }}
                                                {{ !empty(\Auth::user()->plan_expire_date) ? \Auth::user()->dateFormat(\Auth::user()->plan_expire_date) : 'Unlimited' }}
                                            </p>
                                        @elseif(
                                            \Auth::user()->plan_id == $plan->id &&
                                                !empty(\Auth::user()->plan_expire_date) &&
                                                \Auth::user()->plan_expire_date < date('Y-m-d') &&
                                                $plan->price > 0)
                                            <div class="col-12">
                                                <p
                                                    class="server-plan font-bold text-center bg-primary mb-0 btn btn-primary w-100 text-success">
                                                    {{ __('Expired') }}
                                                </p>
                                            </div>
                                        @endif
                                    @endif
                                    @if ($plan->id != \Auth::user()->plan_id)
                                        @if ($plan->price > 0)
                                            <div class="{{ $plan->id == 1 ? 'col-12' : 'col-12'  }}">
                                                <div class="row">
                                                    <div class="col-9">
                                                    <a href="{{ route('stripe', \Illuminate\Support\Facades\Crypt::encrypt($plan->id)) }}"
                                                        class="ss-btn ss-btn--primary w-100 d-flex align-items-center gap-2 justify-content-center">{{ __('Subscribe') }}
                                                        <i class="fas fa-arrow-right"></i>
                                                    </a>
                                                    </div>  
                                                    <div class="col-3">
                                                    @if (\Auth::user()->type != 'super admin' && \Auth::user()->plan_id != $plan->id)
                                                        @if ($plan && $plan->id != 1)
                                                            @if (\Auth::user()->requested_plan != $plan->id)
                                                                <a href="{{ route('send.request', [\Illuminate\Support\Facades\Crypt::encrypt($plan->id)]) }}"
                                                                    class="ss-btn ss-btn--primary w-100"
                                                                    data-title="{{ __('Send Request') }}" data-bs-toggle="tooltip"
                                                                    data-bs-placement="top" title="{{ __('Send Request') }}">
                                                                    <span class="btn-inner--icon"><i class="fas fa-share"></i></span>
                                                                </a>
                                                            @else
                                                                <a href="{{ route('request.cancel', \Auth::user()->id) }}"
                                                                    class="btn btn-badge btn-icon btn-danger w-100"
                                                                    data-title="{{ __('Cancel Request') }}" data-bs-toggle="tooltip"
                                                                    data-bs-placement="top" title="{{ __('Cancel Request') }}">
                                                                    <span class="btn-inner--icon"><i class="fas fa-times"></i></span>
                                                                </a>
                                                            @endif
                                                        @endif
                                                    @endif
                                                    </div>  
                                                </div>  
                                                <div class="row">  
                                                    <div class="col-12">  
                                                        @if (\Auth::user()->type != 'super admin' && \Auth::user()->plan_id != $plan->id)
                                                            @if ($plan->price > 0 && \Auth::user()->trial_plan == 0 && \Auth::user()->plan_id != $plan->id && $plan->trial == 1)
                                                                <a href="{{ route('plan.trial', \Illuminate\Support\Facades\Crypt::encrypt($plan->id)) }}"
                                                                    class="ss-btn ss-btn--primary ss-btn--lg m-1 w-100">{{ __('Start Free Trial') }}</a>
                                                            @endif
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>
                                        @endif
                                    @endif
                                
                                @elseif (\Auth::user()->type == 'super admin' && isset($plan->trial) && ($plan->trial == 1) && isset($plan->trial_days) && !empty($plan->trial_days))
                                    <p class="display-total-time mb-0">
                                        {{ __('Plan Expired : ') }}
                                        {{ $plan->trial_days .' '. __('Days') }}
                                    </p>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>
    <div class="row">
        <div class="col-md-12">
        <x-datatable :dataTable="$dataTable" />
        </div>
    </div>
@endsection
@push('custom-script')
    <script>
        $(document).on('change', '#trial', function() {
            if ($(this).is(':checked')) {
                $('.plan_div').removeClass('d-none');
                $('#trial_days').attr("required", true);

            } else {
                $('.plan_div').addClass('d-none');
                $('#trial_days').removeAttr("required");
            }
        });
    </script>

    <script>
        $(document).on("click", ".is_disable", function() {

            var id = $(this).attr('data-id');
            var is_disable = ($(this).is(':checked')) ? $(this).val() : 0;
            $.ajax({
                url: '{{ route('plan.disable') }}',
                type: 'POST',
                data: {
                    "is_disable": is_disable,
                    "id": id,
                    "_token": "{{ csrf_token() }}",
                },
                success: function(data) {
                    $('#loader').fadeOut();
                    if (data.success) {
                        show_toastr('Success', data.success, 'success');
                    } else {
                        show_toastr('error', data.error);

                    }
                }
            });
        });
    </script>
@endpush
