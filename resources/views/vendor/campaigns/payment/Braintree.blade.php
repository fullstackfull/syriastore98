{{--
    HOST OVERRIDE of packages/workdo/Campaigns/src/resources/views/payment/Braintree.blade.php. J196 / GAP-660.
    =============================================================================================

    ONE DIFFERENCE FROM THE MODULE'S FILE: the `<meta name="viewport">` content string. Every other
    byte below is the vendored document verbatim, and ViewportAllowsZoomTest's
    `test_each_vendored_payment_override_is_its_module_view_with_only_the_viewport_changed` fails if
    that stops being true -- so an upstream module update is a RED BUILD rather than a silently
    frozen payment page.

    WHAT THE VENDORED TAG SAID:  width=device-width, initial-scale=1, maximum-scale=1, user-scalable=0
    WHAT THIS ONE SAYS:          width=device-width, initial-scale=1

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

<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="author" content="Braintree">
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>{{ __('Braintree') }}</title>
    <meta name="description" content="Braintree">
    <meta name="keywords" content="Braintree">
    <link
        href="https://fonts.googleapis.com/css2?family=Noto+Sans:ital,wght@0,100..900;1,100..900&family=Readex+Pro:wght@160..700&display=swap"
        rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('public/assets/Braintree_payment/css/main-style.css') }}">
    <link rel="stylesheet" href="{{ asset('public/assets/Braintree_payment/css/responsive.css') }}">
    <link rel="icon" href="{{ asset('public/assets/Braintree_payment/images/favicon.png') }}">
    <script src="https://js.braintreegateway.com/web/dropin/1.31.0/js/dropin.min.js"></script>
</head>

<body>

    <div class="payment">
        <div class="payment-form">
            <div class="payment-logo">
                <img src="{{ asset('public/assets/Braintree_payment/images/favicon.png') }}" alt="logo" loading="lazy">
                <h1>{{ Module_Alias_Name('Braintree') }}</h1>
            </div>


            <form id="checkout-form" method="post" action="{{ $action }}">
                @csrf
                <div class="row">
                    <div class="col-12">
                        <div class="form-group user d-flex align-items-center justify-content-between">
                            @if ($user != ' ')
                                <div class="user-name">
                                    <label><small>{{ __('Business') }}</small></label>
                                    <h6 class="h6">{{ $user }}</h6>
                                </div>
                            @endif
                            <div class="amount">
                                <label><small>{{ __('Amount') }}</small></label>
                                <div class="Payment-amount">
                                    <span>{{ $amount }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <input type="hidden" id="nonce" name="payment_method_nonce">
                @if (!empty($orderID))
                    <input type="hidden" value="{{ $orderID }}" name="order_id">
                @endif
            </form>
            <div id="bt-dropin" class="checkout-form-auto"></div>
            <a href="{{ $return_url }}" class="btn cancel-btn">{{ __('Back') }}</a>
        </div>
    </div>


    <script src="{{ asset('public/assets/Braintree_payment/js/custom.js') }}"></script>
    <script>
        let isSubmitting = false;

        braintree.dropin.create({
            authorization: "{{ $clientToken }}",
            container: '#bt-dropin'
        }, function(createErr, instance) {
            if (createErr) {
                console.error(createErr);
                return;
            }

            instance.on('paymentMethodRequestable', function(event) {
                if (isSubmitting) return;

                instance.requestPaymentMethod(function(err, payload) {
                    if (err) {
                        console.error(err);
                        return;
                    }

                    document.querySelector('#nonce').value = payload.nonce;
                    var formData = new FormData(document.querySelector('#checkout-form'));

                    if (!isSubmitting) {
                        isSubmitting = true;

                        fetch(document.querySelector('#checkout-form').action, {
                                method: 'POST',
                                body: formData
                            })
                            .then(response => response.json())
                            .then(data => {
                            console.log(data);
                                window.location.href = data.return_url ??
                                    "{{ $return_url }}";
                            })
                            .catch(error => {
                                console.error('Error:', error);
                                isSubmitting = false; // Allow resubmission if an error occurs
                            });
                    }
                });
            });
        });
    </script>
</body>

</html>
