{{-- J197 / GAP-662 -- THIS DOCUMENT HAD NO `<html>` AND NO DOCTYPE, so Chromium parsed it in
     QUIRKS MODE (`document.compatMode` == `BackCompat`) and no element carried a direction. Measured
     against a standards-mode twin whose only difference was this wrapper: the inputs computed
     `border-box` as shipped against `content-box` in the twin, and the ARABIC form rendered
     LEFT-TO-RIGHT -- the first label's `left` moved 240 -> 911 at 1280px and 23 -> 223 at 375px.
     It was NOT a reflow failure: `scrollWidth == clientWidth` at 375px either way.

     THE OWNER RULED (`J197`): "Correct document direction and standards-mode HTML. Verify payment
     layout changes using focused captures and regression tests. Do not defer known invalid markup
     indefinitely." The recommendation this overrules was "add `dir` now, add the doctype when a
     capture round is scheduled"; the captures are in
     `tests/Support/bin/measure-payment-document-mode.cjs` and the ratchet in
     `tests/Unit/Ui/PaymentDocumentModeTest`.

     ONLY A WRAPPER IS ADDED. `<head>` and `<body>` are still placed by the browser's own tree
     builder, from the same bytes in the same order, so the element tree is what it was and the
     rendering MODE is what changes. No handler, route, gateway parameter, price, field `name` or
     field `value` is touched -- proved by normalisation rather than asserted
     (`tests/Support/bin/normalise-j197-payment-views.py`). --}}
<!DOCTYPE html>
<html lang="{{ \App\Support\Html\DocumentDirection::langFromSetting($setting ?? null) }}" dir="{{ \App\Support\Html\DocumentDirection::dirFromSetting($setting ?? null) }}">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{{ __('PowerTranz Payment') }}</title>
<link rel="icon" href="{{ asset('assets/images/powertranz_payment_images/powertranz.png') }}">
@if (isset($setting['cust_darklayout']) && isset($setting['SITE_RTL']) && $setting['cust_darklayout'] == 'on' && $setting['SITE_RTL'] == 'on')
{{-- GAP-663. The segment was DOUBLED here: `asset('public/assets/css/...')` resolves to
     `/public/assets/css/...` and the docroot already IS `public/`, so the request 404s while the
     file sits on disk at `public/assets/css/rtl-style-dark.css`. This is `#main-style-link` --
     THE layout stylesheet -- so an Arabic merchant with dark mode on would have paid for their
     plan on a form with no layout CSS at all. The same defect was fixed in
     `layouts/app.blade.php` as P2-A-01, whose note records that the other `asset('public/...')`
     sites were NOT swept; this is one of them, and it is a payment page. The three sibling
     branches below always used the correct unprefixed form. --}}
<link rel="stylesheet" href="{{ asset('assets/css/rtl-style-dark.css') }}" id="main-style-link">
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
        /* GAP-664 (b). SC 1.4.11, NON-TEXT CONTRAST. The inherited field border measured 1.49:1
           in Chromium -- the Bootstrap grey, white on both sides of it -- against a 3:1 floor,
           on the four fields of a card-entry form. The replacement is the USER AGENT'S OWN
           border colour at 4.54:1 on white, which four of the nine payment hand-off surfaces
           already paint because their stylesheets never style the border at all: matching it
           makes the set consistent instead of adding a fifth border colour, and it removes the
           oddity where styling the border made the field harder to find than leaving it alone.
           Declared here rather than in public/assets/css/style.css, which is the whole merchant
           panel and carries that grey at 22 sites. Nothing the form posts changes. */
        border-color: #767676;
    }
</style>
<div class="container">
    <div class="payment-info-form">
        <div class="payment-inner">
            {{ Form::open(['route' => array('plan.pay.with.Powertranz'), 'method' => 'post', 'enctype' => 'multipart/form-data']) }}
            <div class="section-title">
                <h2>{{__('please enter payment info')}}</h2>
            </div>
            <div class="row">
                <div class="col-md-6 col-12">
                    <div class="form-group">
                        <label for="PowerTranz_cardholder_name"
                            class="col-form-label">{{ __('Cardholder Name') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input class="form-control"
                            placeholder="{{ __('Enter Cardholder Name') }}"
                            id="PowerTranz_cardholder_name" name="PowerTranz_cardholder_name" type="text"
                            value="" required>
                    </div>
                </div>
                <div class="col-md-6 col-12">
                    <div class="form-group">
                        <label for="PowerTranz_card_number"
                            class="col-form-label">{{ __('Credit Card Number') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input class="form-control"
                            placeholder="{{ __('Enter Credit Card Number') }}"
                            id="PowerTranz_card_number" name="PowerTranz_card_number" type="text"
                            value="" required maxlength="16">
                    </div>
                </div>
                <div class="col-md-6 col-12">
                    <div class="form-group">
                        <label for="PowerTranz_expiration_date"
                            class="col-form-label">{{ __('Expiration Date') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input class="form-control"
                            placeholder="MM/YY"
                            id="PowerTranz_expiration_date" name="PowerTranz_expiration_date" type="text"
                            pattern="\d{2}/\d{2}" maxlength="5" value="" required>
                    </div>
                </div>
                <div class="col-md-6 col-12">
                    <div class="form-group">
                        <label for="PowerTranz_cvv_code" class="col-form-label">{{ __('CVV') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input class="form-control cvv_code" placeholder="{{ __('Enter CVV') }}" id="PowerTranz_cvv_code" name="PowerTranz_cvv_code" type="number" required>
                    </div>
                </div>
                <input type="hidden" class="hiden" name="response_data" value= "{{ json_encode($response) }}">
                <div class="col-12 d-flex align-items-center all-submit-btn">
                    <input type="button" value="{{__('Cancel')}}" class="btn" onclick="window.location.href = '{{ route('plan.index') }}';">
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
</html>
