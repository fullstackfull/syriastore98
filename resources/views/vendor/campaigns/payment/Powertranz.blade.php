{{--
    HOST OVERRIDE of packages/workdo/Campaigns/src/resources/views/payment/Powertranz.blade.php. J196 / GAP-660.
    =============================================================================================

    ONE DIFFERENCE FROM THE MODULE'S FILE: the `<meta name="viewport">` content string. Every other
    byte below is the vendored document verbatim, and ViewportAllowsZoomTest's
    `test_each_vendored_payment_override_is_its_module_view_with_only_the_viewport_changed` fails if
    that stops being true -- so an upstream module update is a RED BUILD rather than a silently
    frozen payment page.

    WHAT THE VENDORED TAG SAID:  width=device-width, initial-scale=1.0, user-scalable=0, minimal-ui
    WHAT THIS ONE SAYS:          width=device-width, initial-scale=1.0

    `user-scalable=0` / `maximum-scale=1` ask the browser to refuse pinch-zoom, which fails WCAG
    2.1 SC 1.4.4 (Resize Text, AA) wherever it is honoured: a shopper who needs to magnify a
    card-number field cannot. `minimal-ui` was removed in iOS 8 in 2014 and does nothing anywhere.
    The replacement is silent about scale rather than permissive about it -- no `user-scalable=yes`
    is added, because the browser default already permits zoom and a stated maximum is the thing
    that was wrong.

    WHY AN OVERRIDE AND NOT AN EDIT. `CLAUDE.md` section 2 forbids editing `packages/workdo/`, and
    none of these eight documents `@@extends` anything -- each carries its own `<head>` -- so there
    is no first-party layout where the fix could land instead. Laravel resolves
    `resources/views/vendor/campaigns/...` BEFORE the module's own directory
    (`loadViewsFrom(..., 'campaigns')`), which is the same mechanism the three `payment/midtrans.blade.php`
    overrides beside this file already use. The owner authorised exactly these eight (`J196`):
    "Authorize the eight necessary payment-view host overrides under `resources/views/vendor` where
    required. Preserve the approved WorkDo vendor boundary. Support accessible pinch-zoom without
    changing financial behaviour."

    NO FINANCIAL BEHAVIOUR MOVES, and that is proved by normalisation rather than asserted: strip
    this banner and normalise the one viewport attribute and the file is byte-identical to the
    module's. No handler, route, gateway parameter, price, field `name` or field `value` is touched.
--}}

<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{{ __('PowerTranz Payment') }}</title>
<link rel="icon" href="{{ asset('assets/images/powertranz_payment_images/powertranz.png') }}">
@if (isset($setting['cust_darklayout']) && isset($setting['SITE_RTL']) && $setting['cust_darklayout'] == 'on' && $setting['SITE_RTL'] == 'on')
<link rel="stylesheet" href="{{ asset('public/assets/css/rtl-style-dark.css') }}" id="main-style-link">
<link rel="stylesheet" href="{{ asset('css/rtl-custom.css') }}{{ '?v=' . time() }}"  id="main-style-custom-link">
@elseif(isset($setting['cust_darklayout']) && $setting['cust_darklayout'] == 'on')
<link rel="stylesheet" href="{{ asset('assets/css/style-dark.css') }}" id="main-style-link">
<link rel="stylesheet" href="{{ asset('css/custom.css') }}{{ '?v=' . time() }}"  id="main-style-custom-link">
@elseif(isset($setting['SITE_RTL']) && $setting['SITE_RTL'] == 'on')
<link rel="stylesheet" href="{{ asset('assets/css/style-rtl.css') }}" id="main-style-link">
<link rel="stylesheet" href="{{ asset('css/rtl-custom.css') }}{{ '?v=' . time() }}"  id="main-style-custom-link">
@else
<link rel="stylesheet" href="{{ asset('assets/css/style.css') }}" id="main-style-link">
<link rel="stylesheet" href="{{ asset('css/custom.css') }}{{ '?v=' . time() }}"  id="main-style-custom-link">
@endif
<style>
    .payment-info-form{
        height: 100vh;
        display: flex;
        align-items: center;
        justify-content: center;
        background-color: #ffffff;
        padding: 20px 0;
        color: #000000;
    }
    .payment-info-form .payment-inner{
        max-width: 800px;
        width: 100%;
        margin: auto;
        padding: 15px;
        box-shadow: rgba(149, 157, 165, 0.2) 0px 8px 24px;
    }
    .payment-info-form .section-title{
        text-align: center;
        margin-bottom: 26px;
    }
    .payment-info-form .form-group label{
        padding: 0;
    }
    .payment-info-form .all-submit-btn{
        justify-content: center;
        gap: 15px;
    }
    .payment-info-form .all-submit-btn .btn{
        width: auto;
    }
    .payment-info-form .payment-inner .form-control{
        background-color: #ffffff;
        color: #000000;
    }
</style>
<div class="container">
    <div class="payment-info-form">
        <div class="payment-inner">
            {{ Form::open(['route' => array('campaigns.pay.with.Powertranz'), 'method' => 'post', 'enctype' => 'multipart/form-data']) }}
            <div class="section-title">
                <h2>{{__('please enter payment info')}}</h2>
            </div>
            <div class="row">
                <div class="col-md-6 col-12">
                    <div class="form-group">
                        <label for="PowerTranz_cardholder_name"
                            class="col-form-label">{{ __('Cardholder Name') }}</label>
                        <input class="form-control"
                            placeholder="{{ __('Enter Cardholder Name') }}"
                            name="PowerTranz_cardholder_name" type="text"
                            value="" required>
                    </div>
                </div>
                <div class="col-md-6 col-12">
                    <div class="form-group">
                        <label for="PowerTranz_card_number"
                            class="col-form-label">{{ __('Credit Card Number') }}</label>
                        <input class="form-control"
                            placeholder="{{ __('Enter Credit Card Number') }}"
                            name="PowerTranz_card_number" type="text"
                            value="" required maxlength="16">
                    </div>
                </div>
                <div class="col-md-6 col-12">
                    <div class="form-group">
                        <label for="PowerTranz_expiration_date"
                            class="col-form-label">{{ __('Expiration Date') }}</label>
                        <input class="form-control"
                            placeholder="MM/YY"
                            name="PowerTranz_expiration_date" type="text"
                            pattern="\d{2}/\d{2}" maxlength="5" value="" required>
                    </div>
                </div>
                <div class="col-md-6 col-12">
                    <div class="form-group">
                        <label for="PowerTranz_cvv_code" class="col-form-label">{{ __('CVV') }}</label>
                        <input class="form-control cvv_code" placeholder="{{ __('Enter CVV') }}" name="PowerTranz_cvv_code" type="number" required>
                    </div>
                </div>
                <input type="hidden" class="hiden" name="requests_data" value= "{{ json_encode($requests_data) }}">
                <div class="col-12 d-flex align-items-center all-submit-btn">
                    <input type="button" value="{{__('Cancel')}}" class="btn" onclick="window.location.href = '{{ route('campaigns.index') }}';">
                    <input type="submit" value="{{__('Submit')}}" class="btn">
                </div>
            </div>
            {!! Form::close() !!}
        </div>
    </div>
</div>

<script src="{{ asset('assets/js/plugins/imask.min.js') }}"></script>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        var cvvElement = document.querySelector('.cvv_code');
        var cvvMask = IMask(cvvElement, {
            mask: '0000'
        });
    });
</script>
