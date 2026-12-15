{{-- J197 / GAP-662 -- `lang` WAS HARDCODED `en` AND THERE WAS NO `dir`, so an Arabic page
     announced itself as English to every screen reader and to every `:lang()` rule, and laid its
     text out left to right. Both now come from `App\Support\Html\DocumentDirection`, which is the
     single place this repository answers the question (it already held seven different spellings).
     The doctype was already here, so this document was already in standards mode and its box
     sizing does not move. See `tests/Unit/Ui/PaymentDocumentModeTest`. --}}
<!DOCTYPE html>
<html lang="{{ \App\Support\Html\DocumentDirection::lang(null) }}" dir="{{ \App\Support\Html\DocumentDirection::dir(null) }}">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="author" content="authorizenet">
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>{{ __('Authorizenet Invoice Payment') }}</title>
    <meta name="description" content="authorizenet">
    <meta name="keywords" content="authorizenet">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@100;200;300;400;500;600;700;800;900&display=swap"
        rel="stylesheet">
    <link rel="icon" href="{{ asset('public/authorizenet/assets/images/favicon.png') }}">
    <link rel="stylesheet" href="{{ asset('public/authorizenet/assets/css/style.css') }}">
    <link rel="stylesheet" href="{{ asset('public/authorizenet/assets/css/main-style.css') }}">
    <link rel="stylesheet" href="{{ asset('public/authorizenet/assets/css/responsive.css') }}">
    <link rel="stylesheet" href="{{ asset('public/authorizenet/assets/css/daterangepicker.css') }}">
    <style>
        /* GAP-664 (b). SC 1.4.11, NON-TEXT CONTRAST -- AND THE ONLY STYLESHEET ON THIS PAGE
           THAT ACTUALLY LOADS IS THIS ONE.

           Measured in Chromium: the composite expiry field had NO border on any side and none
           within three ancestors, so nothing at all marked where the field was. The cause is not
           this rule on its own -- the wrapper is a `.expiration form-control` and the external
           sheet is what gives `.form-control` its border -- but all four of this page's
           stylesheet links double the `public/` segment, so every one of them answers 404 and
           Chromium computes `border: none / 0px` for the wrapper. `document.styleSheets` still
           LISTS a failed sheet (with zero rules), which is why a stylesheet count is not a load
           check.

           SO THE BOUNDARY IS DECLARED HERE, in the one block that cannot 404. That is correct in
           both worlds: while the links 404 this is the only border the field has, and if the
           doubled paths are ever swept it still wins on source order at equal specificity. The
           path sweep itself is NOT done here -- it is 7 occurrences in this file alone, declared
           with its count in Tests\Unit\Ui\PublicAssetPathDoublingTest, and restyling a payment
           page from unstyled to styled is a different change with a different blast radius.

           NOTHING THE FORM POSTS CHANGES. */
        .expiration {
            border: 1px solid #767676;
            border-radius: 4px;
        }

        /* The WRAPPER carries the boundary, so the two inner inputs must not draw a second one
           inside it. */
        .expiration input {
            border: 0;
        }
    </style>
</head>
<body class="theme-1">
    @php
        $other_info = is_string($req_data['billing_info']) ? (array) json_decode($req_data['billing_info']) : $req_data['billing_info'];
    @endphp
    <section class="payment-sec">
        <div class="container">
            <div class="card">
                <div class="card-body w-100">
                    <div class="payment-logo text-center pb-3">
                        <img src="public/authorizenet/assets/images/payment-logo.jpg" alt="payment-logo" loading="lazy">
                    </div>
                    <form class="payment-form" method="post" action="{{ route('order.get.authorizenet.status',$slug) }}" id="authorizenetForm">
                        @csrf
                        <input type="hidden" name="data"  value="{{$data}}">

                        <div class="row">
                            <div class="col-12">
                                <div class="form-group mb-3">
                                    <label for="authorizenet_owner_name" class="d-block mb-1">{{ __('Owner Name') }} <span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" id="authorizenet_owner_name" type="text" placeholder="Name" value="{{ $other_info['firstname'] }}" disabled>
                                </div>
                            </div>
                            <div class="col-12">
                                <div class="form-group mb-3">
                                    <label for="authorizenet_amount" class="d-block mb-1">{{ __('Amount') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <div class="input-group">
                                        <span class="input-group-prepend"><span
                                                class="input-group-text">{{ $admin_payment_setting['CURRENCY_NAME'] ? $admin_payment_setting['CURRENCY_NAME'] : 'USD' }}</span></span>
                                                <input class="form-control" id="authorizenet_amount" type="number" placeholder="Amount" value="{{ $get_amount }}" disabled>
                                    </div>
                                </div>
                            </div>
                            <div class="col-12">
                                <div class="form-group mb-3">
                                    <label for="authorizenet_card_number" class="d-block mb-1">{{ __('Card Number') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" pattern="\d{16}"  type="text" placeholder="Enter Card Number" id="authorizenet_card_number" name="cardNumber" required>
                                    <small class="form-text text-muted">{{ __('Please enter a 16-digit card number.') }}</small>
                                </div>
                            </div>
                            <div class="col-sm-4">
                                <div class="form-group ">
                                    <label for="authorizenet_cvv" class="d-block mb-1">{{ __('CVV') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                    <input class="form-control" type="text" placeholder="Enter CVV" id="authorizenet_cvv" name="cvv" maxlength="3" size="3" required>
                                </div>
                            </div>
                            <div class="col-sm-4 form-group" >
                                <label for="authorizenet_month" class="d-block mb-1">{{ __('Expiration') }}<span class="ss-label__required" aria-hidden="true">*</span></label>
                                <div class=" expiration form-control">
                                    <input type="text" class="" id="authorizenet_month" name="month" placeholder="MM" maxlength="2" size="2" aria-label="{{ __('Expiration') }} {{ __('Month') }}" />
                                    <span>/</span>
                                    <input type="text" class="" id="authorizenet_year" name="year" placeholder="YYYY" maxlength="4" size="4" aria-label="{{ __('Expiration') }} {{ __('Year') }}" />
                                </div>
                            </div>
                            <div class="col-12 w-50 m-auto">
                                <button class="btn btn-primary text-uppercase w-100">{{ __('pay') }}</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </section>


    <script src="{{ asset('public/authorizenet/assets/js/jquery.min.js') }}"></script>
    <script src="{{ asset('public/authorizenet/assets/js/custom.js') }}"></script>
    <script
        src="https://cdnjs.cloudflare.com/ajax/libs/jquery-datetimepicker/2.5.4/build/jquery.datetimepicker.full.min.js"></script>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                // Find the form and the card number input
                var form = document.getElementById('authorizenetForm'); // Replace 'yourFormId' with the actual ID of your form
                var cardNumberInput = form.querySelector('input[name="cardNumber"]');

                // Add an event listener to the form for the 'submit' event
                form.addEventListener('submit', function (event) {
                    // Perform your custom validation
                    if (!validateCardNumber(cardNumberInput.value)) {
                        // Prevent the form submission if validation fails
                        event.preventDefault();
                        alert('Please enter a valid 16-digit card number.');
                    }
                });

                // Custom validation function for card number
                function validateCardNumber(cardNumber) {
                    var cardNumberRegex = /^\d{16}$/;
                    return cardNumberRegex.test(cardNumber);
                }
            });
        </script>
</body>
</html>
