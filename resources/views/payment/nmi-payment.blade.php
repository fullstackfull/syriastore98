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
<html lang="{{ \App\Support\Html\DocumentDirection::lang($currantLang ?? null) }}" dir="{{ \App\Support\Html\DocumentDirection::dir($currantLang ?? null) }}">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

    {{-- GAP-760. THE CONDITIONAL LINK NAMED A FILE THAT EXISTS IN NO THEME.
         Measured: `find themes public -name rtl-main-style.css` returns NOTHING; the only RTL
         stylesheet anywhere is `themes/stylique/assets/css/rtl.css`. So for `ar` and `he` this page
         loaded NO theme stylesheet at all -- `storefront-powertranz/ar` computed a body background of
         `rgba(0,0,0,0)` against `/en`'s white. Giving the document `dir` (J197) without this would have
         MIRRORED an unstyled page, which looks like a new defect rather than the old one.
    
         THE ANSWER IS THE PRODUCT'S OWN, not a choice between GAP-760's three candidates. All THREE
         theme copies of `front_end/layouts/app.blade.php` -- the ones a shopper really loads, since
         `Theme::set()` -> `prependLocation()` makes the theme's copy win -- link `main-style.css`
         UNCONDITIONALLY and carry `dir` on `<html>`: one stylesheet for both directions, with `dir`
         doing the mirroring. That is what the line below now does.
    
         AND THE REGISTER'S CELL WAS WRONG ABOUT THIS CANDIDATE, which is why it was safe to take: it
         called it "recording the present behaviour rather than fixing it". That is true for `en` and
         FALSE for `ar` -- on `ar` the conditional loaded the missing file and nothing else, so making
         the link unconditional restores a stylesheet that was absent. Measured both ways in
         `tests/Support/bin/measure-payment-document-mode.cjs`. --}}
    <link rel="stylesheet" href="{{ asset('themes/' . $currentTheme .  '/assets/css/main-style.css') }}">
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
    border-radius: 0;
    padding: 10px 12px;
    }
    .payment-info-form .payment-inner .form-control{
        background-color: #ffffff;
        color: #000000;
        border-radius: 0;
        padding: 15px 18px;
    }
</style>
<div class="container">
    <div class="payment-info-form">
        <div class="payment-inner">
            {{ Form::open(['route' => 'plan.pay.with.nmi', 'method' => 'post', 'enctype' => 'multipart/form-data']) }}
            <div class="section-title">
                <h2>{{__('please enter payment info')}}</h2>
            </div>
            <div class="row">
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="nmi_cardholder_name"
                            class="col-form-label">{{ __('Cardholder Name') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input class="form-control"
                            placeholder="{{ __('Enter Cardholder Name') }}"
                            id="nmi_cardholder_name" name="nmi_cardholder_name" type="text"
                            value="" required>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="nmi_card_number"
                            class="col-form-label">{{ __('Credit Card Number') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input class="form-control"
                            placeholder="{{ __('Enter Credit Card Number') }}"
                            id="nmi_card_number" name="nmi_card_number" type="text"
                            value="" required>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="nmi_expiration_date"
                            class="col-form-label">{{ __('Expiration Date') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input class="form-control"
                            placeholder="{{ __('Enter Expiration Date') }}"
                            id="nmi_expiration_date" name="nmi_expiration_date" type="month"
                            value="" required>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group">
                        <label for="nmi_cvv_code"
                            class="col-form-label">{{ __('CVV') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input class="form-control cvv_code"
                            placeholder="{{ __('Enter CVV') }}"
                            id="nmi_cvv_code" name="nmi_cvv_code" type="number" data-mask="1234"
                            value="" required>
                    </div>
                </div>
                <input type="hidden" name="plan_id"
                value="{{ \Illuminate\Support\Facades\Crypt::encrypt($plan->id) }}">
                <input type="hidden" name="total_price" value="{{ $plan->price }}"
                class="form-control final-price">
                <input type="hidden" name="coupon" value="{{ $couponCode }}"
                class="form-control">
                <div class="col-12 d-flex align-items-center all-submit-btn">
                    <input type="submit" value="{{__('Submit')}}" class="btn">
                    <input type="button" value="{{__('Cancel')}}" class="btn" onclick="window.location.href = '{{ route('plan.index') }}';">
                </div>
            </div>
            {!! Form::close() !!}
        </div>
    </div>
</div>

<script src="{{asset('assets/js/plugins/imask.min.js')}}"></script>
<script>
    var regExpMask = IMask(document.querySelector('.cvv_code'),{ mask: '1234'});
</script>
</html>
